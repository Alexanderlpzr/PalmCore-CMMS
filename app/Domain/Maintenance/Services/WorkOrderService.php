<?php

namespace App\Domain\Maintenance\Services;

use App\Domain\Assets\Enums\EquipmentStatus;
use App\Domain\Maintenance\Enums\IssueReportStatus;
use App\Domain\Maintenance\Enums\MaintenanceRequestStatus;
use App\Domain\Maintenance\Enums\TechnicianRole;
use App\Domain\Maintenance\Enums\TimeLogActivityType;
use App\Domain\Maintenance\Enums\WorkOrderPriority;
use App\Domain\Maintenance\Enums\WorkOrderSignatureType;
use App\Domain\Maintenance\Enums\WorkOrderStatus;
use App\Domain\Maintenance\Enums\WorkOrderType;
use App\Domain\Notifications\WorkOrderAssignedNotification;
use App\Domain\Notifications\WorkOrderStatusChangedNotification;
use App\Domain\Shared\Enums\ActivityType;
use App\Events\WorkOrderCreated;
use App\Events\WorkOrderStatusChanged;
use App\Exceptions\BusinessRuleException;
use App\Models\Contractor;
use App\Models\Equipment;
use App\Models\EquipmentIssueReport;
use App\Models\MaintenancePlan;
use App\Models\MaintenanceRequest;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderContractor;
use App\Models\WorkOrderSignature;
use App\Models\WorkOrderTechnician;
use App\Models\WorkOrderTimeLog;
use App\Services\ActivityLocationService;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WorkOrderService
{
    public function __construct(
        private readonly WorkOrderInventoryService $workOrderInventoryService,
        private readonly ActivityLocationService $locationService,
        private readonly WorkOrderTaskService $taskService,
        private readonly WorkPermitService $permitService,
    ) {}

    // ── Numbering ─────────────────────────────────────────────────────────────

    /**
     * Generate OT-{YEAR}-{EQUIPMENT_CODE}-{SEQUENTIAL}.
     * SEQUENTIAL is 6-digit, global per tenant per year.
     * Uses lockForUpdate() to prevent race conditions.
     */
    /**
     * Secuencial simple por organización: OT-0001, OT-0002, OT-0003…
     *
     * Antes el número traía año y código de equipo (OT-2026-A02STR.02.01-000006),
     * ilegible al dictarlo o buscarlo. Las OT viejas conservan su número: el
     * filtro descarta todo lo que no sea «OT-» seguido solo de dígitos, así que
     * el formato heredado no entra en el MAX ni desordena la cuenta.
     */
    public function generateWorkOrderNumber(string $tenantId): string
    {
        $last = WorkOrder::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereRaw("work_order_number ~ '^OT-[0-9]+$'")
            ->lockForUpdate()
            // Se ordena por el entero, no por el texto: con más de 9999 OT el
            // número crece a 5 dígitos y «OT-10000» ordena antes que «OT-9999».
            ->orderByRaw('CAST(SUBSTRING(work_order_number FROM 4) AS INTEGER) DESC')
            ->value('work_order_number');

        $sequence = $last !== null
            ? ((int) substr($last, 3)) + 1
            : 1;

        return sprintf('OT-%04d', $sequence);
    }

    // ── Create ────────────────────────────────────────────────────────────────

    /**
     * Create a new WorkOrder.
     * Emergency type skips draft/planned and starts directly in_progress.
     * Syncs equipment status and creates a downtime event when applicable.
     */
    public function create(array $data, User $createdBy): WorkOrder
    {
        $workOrder = DB::transaction(function () use ($data, $createdBy): WorkOrder {
            $raw = $data['work_order_type'];
            $type = $raw instanceof WorkOrderType ? $raw : WorkOrderType::from($raw);

            // Una emergencia arranca sola… salvo que exija permiso de alto riesgo.
            // La urgencia no autoriza a nadie a entrar a un digestor sin permiso:
            // la OT se crea igual, pero espera en borrador a que lo firmen.
            $needsPermit = ($data['required_permit_types'] ?? []) !== [];

            $status = $type->startsInProgress() && ! $needsPermit
                ? WorkOrderStatus::InProgress
                : WorkOrderStatus::Draft;

            $startsNow = $status === WorkOrderStatus::InProgress;

            $equipment = Equipment::withoutGlobalScopes()->findOrFail($data['equipment_id']);

            $number = $this->generateWorkOrderNumber($data['tenant_id']);

            $workOrder = WorkOrder::create([
                ...$data,
                'work_order_number' => $number,
                'status' => $status->value,
                'plant_id' => $data['plant_id'] ?? $equipment->plant_id,
                'area_id' => $data['area_id'] ?? $equipment->area_id,
                'created_by' => $createdBy->id,
                'started_at' => $startsNow ? now() : null,
                'actual_start_at' => $startsNow ? plant_clock() : null,
            ]);

            // Born from a plan: the plan's tasks and checklist are copied in and
            // frozen now, so later edits to the template never rewrite this OT.
            if (! empty($data['maintenance_plan_id'])) {
                $plan = MaintenancePlan::withoutGlobalScopes()->find($data['maintenance_plan_id']);

                if ($plan !== null) {
                    $this->taskService->copyFromPlan($workOrder, $plan);
                }
            }

            // Emergency WOs start InProgress directly — trigger the same syncs a
            // transition would. Each self-guards: equipment status only moves when
            // the equipment was stopped, while the failure event is recorded for
            // any failure-type WO even if the machine kept running.
            if ($startsNow) {
                $this->syncEquipmentStatus($workOrder, WorkOrderStatus::InProgress);
                $this->syncTimeLogOnTransition($workOrder, WorkOrderStatus::InProgress, $createdBy);
            }

            return $workOrder;
        });

        event(new WorkOrderCreated($workOrder));

        return $workOrder;
    }

    /**
     * Crea una OT directamente desde un reporte de novedad y las liga, para la
     * trazabilidad reporte → OT → solución. El reporte queda «OT creada» y, al
     * completarse la OT, pasa solo a «Resuelto» (ver resolveLinkedIssueReport).
     */
    public function createFromIssueReport(
        EquipmentIssueReport $report,
        array $data,
        User $createdBy,
    ): WorkOrder {
        return DB::transaction(function () use ($report, $data, $createdBy): WorkOrder {
            $workOrder = $this->create([
                ...$data,
                'tenant_id' => $report->tenant_id,
                'issue_report_id' => $report->id,
                'equipment_id' => $report->equipment_id,
                'description' => $data['description'] ?? $report->description,
            ], $createdBy);

            $report->markConvertedToWo();

            return $workOrder;
        });
    }

    /**
     * Convert an approved MaintenanceRequest into a WorkOrder (draft).
     * Updates MR status to Converted.
     */
    public function createFromMaintenanceRequest(
        MaintenanceRequest $mr,
        array $data,
        User $createdBy,
    ): WorkOrder {
        return DB::transaction(function () use ($mr, $data, $createdBy): WorkOrder {
            $workOrder = $this->create([
                ...$data,
                'tenant_id' => $mr->tenant_id,
                'maintenance_request_id' => $mr->id,
                'equipment_id' => $mr->equipment_id,
                'work_order_type' => isset($data['work_order_type'])
                    ? ($data['work_order_type'] instanceof WorkOrderType ? $data['work_order_type']->value : $data['work_order_type'])
                    : $mr->request_type->value,
                'priority' => $data['priority'] ?? $mr->priority->value,
                'title' => $data['title'] ?? $mr->title,
                'description' => $data['description'] ?? $mr->description,
            ], $createdBy);

            $mr->update([
                'status' => MaintenanceRequestStatus::Converted->value,
                'work_order_id' => $workOrder->id,
            ]);

            // Auto-assign preliminary technician if one was set on the request
            if ($mr->preliminary_technician_id) {
                $technician = User::find($mr->preliminary_technician_id);
                if ($technician) {
                    $this->assignTechnician($workOrder, $technician, TechnicianRole::Technician);
                }
            }

            return $workOrder;
        });
    }

    // ── Transitions ───────────────────────────────────────────────────────────

    public function transition(
        WorkOrder $workOrder,
        WorkOrderStatus $toStatus,
        User $actor,
        array $extra = [],
        ?array $gps = null,
    ): WorkOrder {
        if (! $workOrder->status->canTransitionTo($toStatus)) {
            throw new \RuntimeException(
                "Cannot transition from [{$workOrder->status->value}] to [{$toStatus->value}]."
            );
        }

        if ($toStatus === WorkOrderStatus::Planned && $workOrder->technicians()->doesntExist()) {
            throw new \RuntimeException(
                'No es posible planificar la orden de trabajo porque no tiene técnicos asignados.'
            );
        }

        // Nadie entra a un espacio confinado sin permiso. Esta es la única puerta
        // hacia la ejecución, así que el bloqueo va aquí y no en la UI.
        if ($toStatus === WorkOrderStatus::InProgress) {
            $this->permitService->assertPermitsInPlace($workOrder->load('permits'));
        }

        // A preventive closed with unanswered measurements is a preventive that
        // was never really done. Block it here, at the only door out.
        if ($toStatus === WorkOrderStatus::Completed) {
            $this->taskService->assertReadyToComplete($workOrder);
        }

        $fromStatus = $workOrder->status;

        // Cierre directo (Abierta → Cerrada) sin pasar por «Completada»: es también
        // la finalización del trabajo, así que arrastra los efectos que antes
        // ocurrían al completar (equipo en servicio, consumo de repuestos, reporte
        // resuelto) y sella las marcas de finalización si aún no existían.
        $isDirectClose = $toStatus === WorkOrderStatus::Closed
            && ! in_array($fromStatus, [WorkOrderStatus::Completed, WorkOrderStatus::Verified], strict: true);

        $workOrder = DB::transaction(function () use ($workOrder, $fromStatus, $toStatus, $actor, $extra, $isDirectClose): WorkOrder {
            $timestamps = $this->transitionTimestamps($toStatus, $actor);

            if ($isDirectClose && $workOrder->completed_at === null) {
                $timestamps += [
                    'completed_at' => now(),
                    'actual_end_at' => plant_clock(),
                    'completed_by' => $actor->id,
                ];
            }

            $workOrder->update(array_merge(['status' => $toStatus->value], $timestamps, $extra));

            $this->syncEquipmentStatus($workOrder, $toStatus);
            $this->syncInventoryOnTransition($workOrder, $fromStatus, $toStatus, $actor);
            $this->syncTimeLogOnTransition($workOrder, $toStatus, $actor);
            $this->resolveLinkedIssueReport($workOrder, $toStatus);

            // Se acabó el trabajo: se retiran los candados. Un permiso que queda
            // abierto es un equipo que sigue bloqueado y nadie sabe por qué.
            if (in_array($toStatus, [WorkOrderStatus::Completed, WorkOrderStatus::Cancelled, WorkOrderStatus::Closed], strict: true)) {
                $this->permitService->closeOpenPermits($workOrder, $actor);
            }

            return $workOrder->refresh();
        });

        $this->notifyTechniciansOfStatusChange($workOrder, $toStatus);

        if (in_array($toStatus, [WorkOrderStatus::Completed, WorkOrderStatus::Closed], strict: true)) {
            event(new WorkOrderStatusChanged($workOrder, $toStatus));
        }

        if ($gps !== null) {
            $this->locationService->record($workOrder->tenant_id, $actor, ActivityType::StatusChange, $workOrder->id, $gps);
        }

        return $workOrder;
    }

    public function changePriority(WorkOrder $workOrder, WorkOrderPriority $priority): WorkOrder
    {
        $workOrder->update(['priority' => $priority->value]);

        return $workOrder->refresh();
    }

    private function notifyTechniciansOfStatusChange(WorkOrder $workOrder, WorkOrderStatus $toStatus): void
    {
        $notifiableStatuses = [WorkOrderStatus::Planned, WorkOrderStatus::InProgress, WorkOrderStatus::Completed];

        if (! in_array($toStatus, $notifiableStatuses, strict: true)) {
            return;
        }

        $workOrder->technicians()
            ->withoutGlobalScopes()
            ->with('user')
            ->get()
            ->each(function ($technician) use ($workOrder, $toStatus): void {
                $technician->user?->notify(
                    new WorkOrderStatusChangedNotification($workOrder, $toStatus)
                );
            });
    }

    // ── Technicians ───────────────────────────────────────────────────────────

    public function assignTechnician(
        WorkOrder $workOrder,
        User $user,
        TechnicianRole|string $role,
        ?float $plannedHours = null,
        ?float $hourlyRate = null,
    ): WorkOrderTechnician {
        $role = $role instanceof TechnicianRole ? $role->value : $role;
        $technician = $workOrder->technicians()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'tenant_id' => $workOrder->tenant_id,
                'role' => $role,
                'planned_hours' => $plannedHours,
                'hourly_rate' => $hourlyRate,
            ]
        );

        if ($technician->wasRecentlyCreated) {
            $user->notify(new WorkOrderAssignedNotification($workOrder));
        }

        return $technician;
    }

    // ── Contratistas ──────────────────────────────────────────────────────────

    /**
     * Poner a un tercero a ejecutar esta OT.
     *
     * The cost is frozen on the assignment, not read from the contractor's rate
     * card: what Disam charged for a June job cannot change because somebody edits
     * a rate in September. Same snapshot rule as the técnico's hourly_rate.
     *
     * @throws BusinessRuleException
     */
    public function assignContractor(
        WorkOrder $workOrder,
        Contractor $contractor,
        ?float $agreedCost = null,
        ?string $scope = null,
        ?string $invoiceNumber = null,
    ): WorkOrderContractor {
        if ($contractor->tenant_id !== $workOrder->tenant_id) {
            throw new BusinessRuleException('El contratista indicado no existe en esta organización.');
        }

        $assignment = WorkOrderContractor::updateOrCreate(
            [
                'work_order_id' => $workOrder->id,
                'contractor_id' => $contractor->id,
            ],
            [
                'tenant_id' => $workOrder->tenant_id,
                'scope' => $scope,
                'agreed_cost' => $agreedCost,
                'currency_code' => $contractor->currency_code ?? 'COP',
                'invoice_number' => $invoiceNumber,
            ],
        );

        $this->recalculateCosts($workOrder);

        return $assignment->refresh();
    }

    public function removeContractor(WorkOrder $workOrder, Contractor $contractor): void
    {
        $assignment = $workOrder->contractors()->where('contractor_id', $contractor->id)->first();

        if ($assignment === null) {
            return;
        }

        $wasPriced = $assignment->agreed_cost !== null;

        $assignment->delete();

        // El costo externo que venía de esta asignación se va con ella. Sin esto,
        // quitar al contratista dejaría su factura pegada a la OT para siempre.
        if ($wasPriced && $workOrder->contractors()->whereNotNull('agreed_cost')->doesntExist()) {
            $workOrder->update(['actual_cost_external' => null]);
        }

        $this->recalculateCosts($workOrder->refresh());
    }

    // ── Time Logs ─────────────────────────────────────────────────────────────

    /**
     * @param  TimeLogActivityType|string|null  $activityType  qué estaba haciendo el
     *                                                         técnico: sin esto, el MTTR mezcla la llave con la espera del repuesto.
     */
    public function logTime(
        WorkOrder $workOrder,
        User $user,
        CarbonInterface $startedAt,
        ?CarbonInterface $endedAt = null,
        ?string $description = null,
        ?array $gps = null,
        TimeLogActivityType|string|null $activityType = null,
    ): WorkOrderTimeLog {
        $hours = null;

        if ($endedAt !== null) {
            $hours = round($startedAt->diffInMinutes($endedAt) / 60, 2);
        }

        $log = $workOrder->timeLogs()->create([
            'tenant_id' => $workOrder->tenant_id,
            'user_id' => $user->id,
            'started_at' => $startedAt,
            'ended_at' => $endedAt,
            'hours' => $hours,
            'activity_type' => $activityType instanceof TimeLogActivityType
                ? $activityType->value
                : $activityType,
            'description' => $description,
        ]);

        $this->recalculateActualHours($workOrder);

        if ($gps !== null) {
            $this->locationService->record($workOrder->tenant_id, $user, ActivityType::TimeLog, $log->id, $gps);
        }

        return $log;
    }

    // ── Costs ─────────────────────────────────────────────────────────────────

    public function recalculateActualHours(WorkOrder $workOrder): void
    {
        $totalHours = $workOrder->timeLogs()->get()
            ->sum(fn (WorkOrderTimeLog $log): float => $log->computedHours());

        $workOrder->update(['actual_labor_hours' => $totalHours > 0 ? $totalHours : null]);
    }

    public function recalculateCosts(WorkOrder $workOrder): void
    {
        $laborCost = 0.0;

        foreach ($workOrder->technicians()->whereNotNull('hourly_rate')->get() as $tech) {
            $laborCost += $tech->actualHours() * (float) $tech->hourly_rate;
        }

        $partsCost = (float) $workOrder->parts()->whereNotNull('total_cost')->sum('total_cost');
        $externalCost = $this->externalCost($workOrder);
        $total = $laborCost + $partsCost + $externalCost;

        $workOrder->update([
            'actual_cost_labor' => $laborCost > 0 ? $laborCost : null,
            'actual_cost_parts' => $partsCost > 0 ? $partsCost : null,
            'actual_cost_external' => $externalCost > 0 ? $externalCost : $workOrder->actual_cost_external,
            'actual_cost_total' => $total > 0 ? $total : null,
        ]);
    }

    /**
     * Lo que costaron los terceros.
     *
     * Derived from the contractor assignments when there is at least one priced
     * assignment. Without any, the manually typed `actual_cost_external` stands —
     * a plant that has not started using contractors in Fronda must not see the
     * figure it typed by hand silently zeroed.
     */
    private function externalCost(WorkOrder $workOrder): float
    {
        $contracted = (float) $workOrder->contractors()->whereNotNull('agreed_cost')->sum('agreed_cost');

        return $contracted > 0
            ? $contracted
            : (float) ($workOrder->actual_cost_external ?? 0);
    }

    /**
     * Override manual del costo de la OT, desglosado en tres rubros — mano de
     * obra, repuestos y consumibles — para que el gasto de presupuesto quede
     * detallado en vez de un solo número sin explicar. El total se calcula solo,
     * sumando los tres.
     *
     * @param  array{actual_cost_labor?: ?float, actual_cost_parts?: ?float, actual_cost_consumables?: ?float}  $data
     */
    public function updateCosts(WorkOrder $workOrder, array $data): void
    {
        $labor = self::normalizeCost($data['actual_cost_labor'] ?? null);
        $parts = self::normalizeCost($data['actual_cost_parts'] ?? null);
        $consumables = self::normalizeCost($data['actual_cost_consumables'] ?? null);
        $external = (float) ($workOrder->actual_cost_external ?? 0);

        $total = ($labor ?? 0) + ($parts ?? 0) + ($consumables ?? 0) + $external;

        $workOrder->update([
            'actual_cost_labor' => $labor,
            'actual_cost_parts' => $parts,
            'actual_cost_consumables' => $consumables,
            'actual_cost_total' => $total > 0 ? round($total, 2) : null,
        ]);
    }

    /** Null cuando viene vacío o en cero: no hay costo que mostrar, no un $0 real. */
    public static function normalizeCost(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (float) $value;

        return $value > 0 ? $value : null;
    }

    // ── Signatures ────────────────────────────────────────────────────────────

    public function addSignature(
        WorkOrder $workOrder,
        User $user,
        WorkOrderSignatureType $type,
        ?string $notes = null,
        ?array $gps = null,
        UploadedFile|string|null $image = null,
    ): WorkOrderSignature {
        $attributes = [
            'tenant_id' => $workOrder->tenant_id,
            'user_id' => $user->id,
            'signed_at' => now(),
            'notes' => $notes,
        ];

        if ($image instanceof UploadedFile) {
            $attributes['image_path'] = Storage::disk(private_files_disk())->putFile(
                "work-orders/{$workOrder->id}/signatures",
                $image
            );
        } elseif (is_string($image) && $image !== '') {
            $path = $this->storeSignatureDataUrl($workOrder, $image);

            if ($path !== null) {
                $attributes['image_path'] = $path;
            }
        }

        $signature = $workOrder->signatures()->updateOrCreate(
            ['signature_type' => $type->value],
            $attributes
        );

        if ($gps !== null) {
            $this->locationService->record($workOrder->tenant_id, $user, ActivityType::Signature, $signature->id, $gps);
        }

        return $signature;
    }

    /**
     * Decode a data URL (e.g. `data:image/png;base64,...`) produced by the
     * on-screen signature pad and store it as the signature's image.
     */
    private function storeSignatureDataUrl(WorkOrder $workOrder, string $dataUrl): ?string
    {
        if (! preg_match('/^data:image\/(\w+);base64,(.+)$/', $dataUrl, $matches)) {
            return null;
        }

        $binary = base64_decode($matches[2], strict: true);

        if ($binary === false) {
            return null;
        }

        $path = "work-orders/{$workOrder->id}/signatures/".Str::uuid()->toString().'.'.$matches[1];

        Storage::disk(private_files_disk())->put($path, $binary);

        return $path;
    }

    /**
     * La OT que nació de un reporte de novedad se completó: el reporte queda
     * «Resuelto». Cierra el ciclo reporte → OT → solución sin que nadie tenga que
     * hacerlo a mano. La solución se lee de la OT (lo que se hizo).
     */
    private function resolveLinkedIssueReport(WorkOrder $workOrder, WorkOrderStatus $toStatus): void
    {
        if (! in_array($toStatus, [WorkOrderStatus::Completed, WorkOrderStatus::Closed], strict: true)
            || $workOrder->issue_report_id === null) {
            return;
        }

        $report = $workOrder->issueReport;

        if ($report !== null && $report->status !== IssueReportStatus::Resolved) {
            $report->markResolved();
        }
    }

    // ── Equipment Status Sync ─────────────────────────────────────────────────

    /**
     * Auto-transition equipment.status based on WO lifecycle.
     * Only acts when equipment_stopped=true on the WO.
     *
     * The equipment returns to service when the work is *completed* (or the WO
     * is cancelled), not when it is administratively closed — the machine is
     * physically running again the moment the técnico finishes, so the
     * availability clock must stop there and not wait for supervisor sign-off.
     */
    private function syncEquipmentStatus(WorkOrder $workOrder, WorkOrderStatus $toStatus): void
    {
        if (! $workOrder->equipment_stopped) {
            return;
        }

        $equipment = $workOrder->equipment;

        if ($toStatus === WorkOrderStatus::InProgress) {
            $equipment->update(['status' => EquipmentStatus::UnderMaintenance->value]);

            return;
        }

        if (in_array($toStatus, [WorkOrderStatus::Completed, WorkOrderStatus::Closed, WorkOrderStatus::Cancelled], strict: true)) {
            // Completed/Verified/Closed WOs no longer hold the equipment down —
            // their work is finished. Only WOs whose work is still pending
            // (draft/planned/in-progress/on-hold) keep it under maintenance.
            $hasOtherActiveWOs = WorkOrder::withoutGlobalScopes()
                ->where('equipment_id', $equipment->id)
                ->where('id', '!=', $workOrder->id)
                ->where('equipment_stopped', true)
                ->whereNotIn('status', [
                    WorkOrderStatus::Completed->value,
                    WorkOrderStatus::Verified->value,
                    WorkOrderStatus::Closed->value,
                    WorkOrderStatus::Cancelled->value,
                ])
                ->exists();

            if (! $hasOtherActiveWOs) {
                $equipment->update(['status' => EquipmentStatus::Active->value]);
            }
        }
    }

    /**
     * Opens/closes a time log entry for the acting técnico as the OT moves
     * through Iniciar/Pausar/Reanudar/Completar, so "horas reales" fills in
     * automatically instead of requiring a separate manual time entry.
     */
    private function syncTimeLogOnTransition(WorkOrder $workOrder, WorkOrderStatus $toStatus, User $actor): void
    {
        if ($toStatus === WorkOrderStatus::InProgress) {
            $hasOpenLog = $workOrder->timeLogs()
                ->where('user_id', $actor->id)
                ->whereNull('ended_at')
                ->exists();

            if (! $hasOpenLog) {
                $workOrder->timeLogs()->create([
                    'tenant_id' => $workOrder->tenant_id,
                    'user_id' => $actor->id,
                    'started_at' => plant_clock(),
                    // Pulsar «Iniciar» es ponerse a trabajar. Si en realidad está
                    // esperando un repuesto, lo dice con un log de espera, y para
                    // eso el técnico tiene el botón.
                    'activity_type' => TimeLogActivityType::Repair->value,
                ]);
            }

            return;
        }

        if (in_array($toStatus, [WorkOrderStatus::OnHold, WorkOrderStatus::Completed, WorkOrderStatus::Cancelled], strict: true)) {
            $openLog = $workOrder->timeLogs()
                ->where('user_id', $actor->id)
                ->whereNull('ended_at')
                ->latest('started_at')
                ->first();

            if ($openLog !== null) {
                $endedAt = plant_clock();

                $openLog->update([
                    'ended_at' => $endedAt,
                    'hours' => round(max(0, $openLog->started_at->diffInMinutes($endedAt)) / 60, 2),
                ]);
            }

            $this->recalculateActualHours($workOrder);
        }
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function transitionTimestamps(WorkOrderStatus $toStatus, User $actor): array
    {
        return match ($toStatus) {
            WorkOrderStatus::InProgress => [
                'started_at' => now(),
                'actual_start_at' => plant_clock(),
            ],
            WorkOrderStatus::Completed => [
                'completed_at' => now(),
                'actual_end_at' => plant_clock(),
                'completed_by' => $actor->id,
            ],
            WorkOrderStatus::Verified => [
                'verified_at' => now(),
                'verified_by' => $actor->id,
            ],
            WorkOrderStatus::Closed => [
                'closed_at' => now(),
            ],
            default => [],
        };
    }

    // ── Inventory Sync ────────────────────────────────────────────────────────

    private function syncInventoryOnTransition(
        WorkOrder $workOrder,
        WorkOrderStatus $fromStatus,
        WorkOrderStatus $toStatus,
        User $actor,
    ): void {
        // Donde el almacén despacha, los repuestos salen cuando él los entrega (cola de
        // despachos): cerrar o reabrir la OT no los descuenta ni los devuelve solo.
        $warehouseDispatches = $workOrder->tenant?->dispatchesPartsFromWarehouse() ?? false;

        if ($warehouseDispatches && in_array($toStatus, [WorkOrderStatus::Completed, WorkOrderStatus::Closed, WorkOrderStatus::InProgress], true)) {
            return;
        }

        match (true) {
            $toStatus === WorkOrderStatus::Planned => $this->workOrderInventoryService->reservePartsForWorkOrder($workOrder, $actor),

            $toStatus === WorkOrderStatus::Completed => $this->workOrderInventoryService->consumePartsForWorkOrder($workOrder, $actor),

            // Cierre directo (Abierta → Cerrada) sin pasar por «Completada»: los
            // repuestos se consumen aquí, igual que lo harían al completar.
            $toStatus === WorkOrderStatus::Closed
                && ! in_array($fromStatus, [WorkOrderStatus::Completed, WorkOrderStatus::Verified], strict: true) => $this->workOrderInventoryService->consumePartsForWorkOrder($workOrder, $actor),

            $toStatus === WorkOrderStatus::Cancelled => $this->workOrderInventoryService->releasePartsForWorkOrder($workOrder, $actor),

            // Supervisor rejection: Completed → InProgress — undo consumption and re-reserve
            $toStatus === WorkOrderStatus::InProgress && $fromStatus === WorkOrderStatus::Completed => $this->workOrderInventoryService->undoConsumptionForWorkOrder($workOrder, $actor),

            default => null,
        };
    }
}
