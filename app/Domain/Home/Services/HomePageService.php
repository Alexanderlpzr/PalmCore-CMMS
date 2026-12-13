<?php

namespace App\Domain\Home\Services;

use App\Domain\Alerts\Enums\AlertCategory;
use App\Domain\Home\Enums\AnnouncementCategory;
use App\Domain\Maintenance\Services\StaleMeterReadingService;
use App\Models\Alert;
use App\Models\Announcement;
use App\Models\CarouselSlide;
use App\Models\EquipmentDowntimeEvent;
use App\Models\EquipmentIssueReport;
use App\Models\MaintenanceBudget;
use App\Models\MaintenanceBudgetExpense;
use App\Models\MaintenanceSchedule;
use App\Models\WorkOrder;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Aggregates every data source the tenant "Inicio" portal renders.
 *
 * The page (App\Filament\Pages\Inicio) stays thin: it asks this service for
 * already-shaped, view-ready arrays. Each section is cached per tenant for a
 * short TTL so the landing page never hammers the database, and new sections
 * can be added here without touching the page or the Blade view wiring.
 */
class HomePageService
{
    /** Cache lifetime for every section, in seconds. */
    private const CACHE_TTL = 300;

    public function __construct(private readonly string $tenantId) {}

    /**
     * Full-width institutional carousel slides.
     *
     * @return array<int, array{id: string, title: ?string, subtitle: ?string, description: ?string, image_url: ?string, button_label: ?string, button_url: ?string}>
     */
    public function carouselSlides(): array
    {
        return $this->remember('carousel', function (): array {
            return CarouselSlide::query()
                ->visible()
                ->orderBy('sort_order')
                ->orderByDesc('created_at')
                ->limit(8)
                ->get()
                ->map(fn (CarouselSlide $slide): array => [
                    'id' => $slide->id,
                    'title' => $slide->title,
                    'subtitle' => $slide->subtitle,
                    'description' => $slide->description,
                    'image_url' => $slide->imageUrl(),
                    'button_label' => $slide->button_label,
                    'button_url' => $slide->button_url,
                ])
                ->all();
        });
    }

    /**
     * Pinned / important announcements rendered as highlighted cards.
     *
     * @return array<int, array<string, mixed>>
     */
    public function importantNotices(): array
    {
        return $this->remember('notices', function (): array {
            return Announcement::query()
                ->published()
                ->where('is_pinned', true)
                ->orderBy('sort_order')
                ->orderByDesc('published_at')
                ->limit(4)
                ->get()
                ->map(fn (Announcement $a): array => $this->mapAnnouncement($a))
                ->all();
        });
    }

    /**
     * News & communications feed (everything that is not pinned).
     *
     * @return array<int, array<string, mixed>>
     */
    public function newsAndCommunications(): array
    {
        return $this->remember('news', function (): array {
            return Announcement::query()
                ->published()
                ->where('is_pinned', false)
                ->whereIn('category', [
                    AnnouncementCategory::News->value,
                    AnnouncementCategory::Communication->value,
                ])
                ->orderByDesc('published_at')
                ->limit(6)
                ->get()
                ->map(fn (Announcement $a): array => $this->mapAnnouncement($a))
                ->all();
        });
    }

    /**
     * "Atención requerida" — the cards that answer "¿qué debo resolver hoy?".
     * Each is a single COUNT query, scoped to the tenant, with a destination
     * route and a Design-System tone (no new colors). Cached per tenant.
     *
     * Tones map to urgency using only the 5 DS roles:
     *   danger (red) · warning (amber) · info (blue) · brand (emerald).
     *
     * @return array<int, array{key: string, count: int, label: string, hint: string, icon: string, route: string, tone: string}>
     */
    public function attentionRequired(string $tenantSlug): array
    {
        return $this->remember('attention', function () use ($tenantSlug): array {
            // Las de los hallazgos de SST y Ambiental tienen su propio menú (2026-11-19).
            $criticalAlerts = Alert::query()
                ->where('severity', 'critical')
                ->where('status', 'open')
                ->where('category', '!=', AlertCategory::Safety->value)
                ->count();

            // Paros en curso (sin hora de fin): lo más urgente de vigilar.
            $equiposParados = EquipmentDowntimeEvent::query()->ongoing()->count();

            $pendingIssueReports = EquipmentIssueReport::query()->open()->count();

            // OT abiertas = por cerrar. Ya no hay «vencidas»: el flujo es crear y
            // cerrar, sin fechas de plazo.
            $openWorkOrders = WorkOrder::query()
                ->whereNotIn('status', ['closed', 'cancelled'])
                ->count();

            // MaintenanceSchedule does NOT extend BaseModel (no TenantScope),
            // so it must be scoped to the tenant explicitly.
            $upcomingPreventives = MaintenanceSchedule::query()
                ->where('tenant_id', $this->tenantId)
                ->whereNotNull('next_due_at')
                ->whereBetween('next_due_at', [plant_clock(), plant_clock()->addDays(7)])
                ->count();

            // Equipos con horómetro sin lectura reciente (config stale_reading_days).
            $staleMeters = count(app(StaleMeterReadingService::class)->detect($this->tenantId));

            $budgetPercent = $this->budgetUsedPercent();

            $items = [
                [
                    'key' => 'critical_alerts',
                    'count' => $criticalAlerts,
                    'label' => 'Alertas críticas',
                    'hint' => 'Requieren atención inmediata',
                    'icon' => 'heroicon-o-bell-alert',
                    'route' => "/admin/{$tenantSlug}/alerts",
                    'tone' => 'danger',
                ],
                [
                    'key' => 'equipos_parados',
                    'count' => $equiposParados,
                    'label' => 'Equipos parados',
                    'hint' => 'Paros en curso, sin hora de fin',
                    'icon' => 'heroicon-o-exclamation-circle',
                    'route' => "/admin/{$tenantSlug}/downtime/downtime-events",
                    'tone' => 'warning',
                ],
                [
                    'key' => 'pending_issue_reports',
                    'count' => $pendingIssueReports,
                    'label' => 'Reportes de novedad pendientes',
                    'hint' => 'Reportes de falla sin atender',
                    'icon' => 'heroicon-o-exclamation-triangle',
                    'route' => "/admin/{$tenantSlug}/maintenance/issue-report/issue-reports",
                    'tone' => 'danger',
                ],
                [
                    'key' => 'open_work_orders',
                    'count' => $openWorkOrders,
                    'label' => 'OT abiertas',
                    'hint' => 'Órdenes de trabajo por cerrar',
                    'icon' => 'heroicon-o-clipboard-document-list',
                    'route' => "/admin/{$tenantSlug}/maintenance/work-order/work-orders",
                    'tone' => 'warning',
                ],
                [
                    'key' => 'upcoming_preventives',
                    'count' => $upcomingPreventives,
                    'label' => 'Preventivos próximos',
                    'hint' => 'Programados en los próximos 7 días',
                    'icon' => 'heroicon-o-calendar-days',
                    'route' => "/admin/{$tenantSlug}/maintenance/maintenance-plan/maintenance-plans",
                    'tone' => 'brand',
                ],
                [
                    'key' => 'stale_meters',
                    'count' => $staleMeters,
                    'label' => 'Horómetros sin lectura',
                    'hint' => 'Equipos que necesitan captura de horómetro',
                    'icon' => 'heroicon-o-clock',
                    'route' => "/admin/{$tenantSlug}/meter-readings",
                    'tone' => 'info',
                ],
                [
                    'key' => 'budget_used',
                    'count' => $budgetPercent ?? 0,
                    'suffix' => $budgetPercent !== null ? ' %' : '',
                    'label' => 'Presupuesto ejecutado',
                    'hint' => $budgetPercent !== null
                        ? 'Del presupuesto de mantenimiento del mes'
                        : 'Sin presupuesto definido este mes',
                    'icon' => 'heroicon-o-banknotes',
                    'route' => "/admin/{$tenantSlug}/presupuesto",
                    'tone' => match (true) {
                        $budgetPercent === null => 'neutral',
                        $budgetPercent >= 100 => 'danger',
                        $budgetPercent >= 85 => 'warning',
                        default => 'brand',
                    },
                ],
            ];

            return $this->withPreviews($items, $tenantSlug);
        });
    }

    /**
     * Los primeros casos de cada tarjeta de «Atención requerida», para desplegarlos debajo
     * al tocarla sin salir del Inicio (2026-11-19). Cinco por tarjeta; el resto, en su lista.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function withPreviews(array $items, string $tenantSlug): array
    {
        $date = fn (?CarbonInterface $at): string => $at ? $at->locale('es')->diffForHumans() : '';

        $previews = [
            'critical_alerts' => fn (): array => Alert::query()
                ->where('severity', 'critical')->where('status', 'open')
                ->where('category', '!=', AlertCategory::Safety->value)
                ->latest()->limit(5)->get()
                ->map(fn (Alert $alert): array => [
                    'title' => $alert->title,
                    'detail' => $date($alert->created_at),
                    'url' => "/admin/{$tenantSlug}/alerts/{$alert->id}",
                ])->all(),
            'equipos_parados' => fn (): array => EquipmentDowntimeEvent::query()->ongoing()
                ->with('equipment')->orderBy('started_at')->limit(5)->get()
                ->map(fn (EquipmentDowntimeEvent $event): array => [
                    'title' => $event->equipment?->name ?? 'Equipo',
                    'detail' => 'Parado desde '.$date(plant_instant($event->started_at)),
                    'url' => "/admin/{$tenantSlug}/downtime/downtime-events/{$event->id}/edit",
                ])->all(),
            'pending_issue_reports' => fn (): array => EquipmentIssueReport::query()->open()
                ->with('equipment')->latest()->limit(5)->get()
                ->map(fn (EquipmentIssueReport $report): array => [
                    'title' => $report->equipment?->name ?? 'Equipo',
                    'detail' => Str::limit((string) $report->description, 70).' · '.$date($report->created_at),
                    'url' => "/admin/{$tenantSlug}/maintenance/issue-report/issue-reports/{$report->id}",
                ])->all(),
            'open_work_orders' => fn (): array => WorkOrder::query()
                ->whereNotIn('status', ['closed', 'cancelled'])
                ->with('equipment')->latest()->limit(5)->get()
                ->map(fn (WorkOrder $workOrder): array => [
                    'title' => trim($workOrder->work_order_number.' · '.$workOrder->title, ' ·'),
                    'detail' => trim(($workOrder->equipment?->name ?? '').' · '.$date($workOrder->created_at), ' ·'),
                    'url' => "/admin/{$tenantSlug}/maintenance/work-order/work-orders/{$workOrder->id}",
                ])->all(),
            'upcoming_preventives' => fn (): array => MaintenanceSchedule::query()
                ->where('tenant_id', $this->tenantId)
                ->whereNotNull('next_due_at')
                ->whereBetween('next_due_at', [plant_clock(), plant_clock()->addDays(7)])
                ->with(['plan' => fn ($query) => $query->withoutGlobalScopes()])
                ->orderBy('next_due_at')->limit(5)->get()
                ->map(fn (MaintenanceSchedule $schedule): array => [
                    'title' => $schedule->plan?->name ?? 'Preventivo',
                    'detail' => 'Vence '.$date(plant_instant($schedule->next_due_at)),
                    'url' => $schedule->plan ? "/admin/{$tenantSlug}/maintenance/maintenance-plan/maintenance-plans/{$schedule->plan->id}" : null,
                ])->all(),
            'stale_meters' => fn (): array => collect(app(StaleMeterReadingService::class)->detect($this->tenantId))
                ->take(5)
                ->map(fn (array $stale): array => [
                    'title' => $stale['equipment']?->name ?? 'Equipo',
                    'detail' => $stale['days_without_reading'] === null ? 'Nunca se ha leído' : $stale['days_without_reading'].' días sin lectura',
                    'url' => "/admin/{$tenantSlug}/meter-readings",
                ])->values()->all(),
        ];

        return array_map(function (array $item) use ($previews): array {
            $build = $previews[$item['key']] ?? null;

            return $item + ['preview' => $build !== null && (int) $item['count'] > 0 ? $build() : []];
        }, $items);
    }

    /**
     * The current user's own assigned work orders — never cached (per-user,
     * must reflect assignments the instant they happen), unlike every other
     * section here which is cached per tenant. Empty for non-technicians.
     *
     * @return array{count: int, overdue: int, items: array<int, array<string, mixed>>}
     */
    public function myWorkOrders(string $userId, string $tenantSlug): array
    {
        $workOrders = WorkOrder::query()
            ->whereHas('technicians', fn ($q) => $q->where('user_id', $userId))
            ->whereIn('status', ['planned', 'in_progress', 'on_hold'])
            ->with('equipment')
            ->orderByRaw('planned_end_at IS NULL, planned_end_at ASC')
            ->limit(10)
            ->get();

        $overdue = $workOrders->filter(
            fn (WorkOrder $wo): bool => $wo->planned_end_at !== null && $wo->planned_end_at->lt(plant_clock())
        )->count();

        return [
            'count' => $workOrders->count(),
            'overdue' => $overdue,
            'items' => $workOrders->map(fn (WorkOrder $wo): array => [
                'id' => $wo->id,
                'number' => $wo->work_order_number,
                'title' => $wo->title,
                'equipment' => $wo->equipment?->name,
                'priority' => $wo->priority->label(),
                'priority_color' => $wo->priority->color(),
                'status' => $wo->status->label(),
                'is_overdue' => $wo->planned_end_at !== null && $wo->planned_end_at->lt(plant_clock()),
                'route' => "/admin/{$tenantSlug}/maintenance/work-order/work-orders/{$wo->id}",
            ])->all(),
        ];
    }

    /**
     * Porcentaje del presupuesto de mantenimiento del mes ya ejecutado (gasto /
     * presupuesto), sumado sobre las plantas del tenant. Null cuando no hay
     * presupuesto definido para el mes en curso.
     */
    private function budgetUsedPercent(): ?int
    {
        $now = plant_today();

        $budget = (float) MaintenanceBudget::query()
            ->where('year', $now->year)
            ->where('month', $now->month)
            ->sum('amount');

        if ($budget <= 0) {
            return null;
        }

        $spent = (float) MaintenanceBudgetExpense::query()
            ->whereBetween('expense_date', [
                $now->copy()->startOfMonth()->toDateString(),
                $now->copy()->endOfMonth()->toDateString(),
            ])
            ->sum('amount');

        return (int) round($spent / $budget * 100);
    }

    /**
     * Derive the HERO status line from the live attention counts — a calm,
     * human sentence, not a KPI. Returns the message plus a DS tone for the dot.
     *
     * @param  array<int, array<string, mixed>>  $attention
     * @return array{message: string, tone: string}
     */
    public function heroStatus(array $attention): array
    {
        $byKey = collect($attention)->keyBy('key');
        $critical = (int) ($byKey['critical_alerts']['count'] ?? 0);
        $parados = (int) ($byKey['equipos_parados']['count'] ?? 0);
        $reports = (int) ($byKey['pending_issue_reports']['count'] ?? 0);

        if ($critical > 0) {
            return [
                'message' => $critical === 1
                    ? 'Hay 1 alerta crítica que requiere atención inmediata.'
                    : "Hay {$critical} alertas críticas que requieren atención inmediata.",
                'tone' => 'danger',
            ];
        }

        $tasks = $parados + $reports;

        if ($tasks > 0) {
            return [
                'message' => $tasks === 1
                    ? 'Hay 1 tarea que requiere tu atención.'
                    : "Hay {$tasks} tareas que requieren tu atención.",
                'tone' => 'warning',
            ];
        }

        return [
            'message' => 'La operación se encuentra estable. No hay incidentes críticos.',
            'tone' => 'brand',
        ];
    }

    /**
     * Large icon tiles for the most common tenant workflows. Static (no DB).
     * Surfaces stay neutral; only the icon chip carries a restrained tone so
     * the grid reads calm and premium rather than multicolor.
     *
     * @return array<int, array{label: string, description: string, icon: string, route: string, tone: string}>
     */
    public function quickActions(string $tenantSlug): array
    {
        return [
            [
                'label' => 'Nueva OT',
                'description' => 'Crea una orden de trabajo y ciérrala para llevar control.',
                'icon' => 'heroicon-o-clipboard-document-list',
                'route' => "/admin/{$tenantSlug}/maintenance/work-order/work-orders/create",
                'tone' => 'brand',
            ],
            [
                'label' => 'Reportar falla',
                'description' => 'Notifica una incidencia en planta.',
                'icon' => 'heroicon-o-exclamation-triangle',
                'route' => "/admin/{$tenantSlug}/maintenance/issue-report/issue-reports",
                'tone' => 'danger',
            ],
            [
                'label' => 'Capturar horómetros',
                'description' => 'Registra las horas de los equipos del día.',
                'icon' => 'heroicon-o-clock',
                'route' => "/admin/{$tenantSlug}/meter-readings",
                'tone' => 'info',
            ],
            [
                'label' => 'Registrar paro',
                'description' => 'Anota un paro de equipo en planta.',
                'icon' => 'heroicon-o-exclamation-circle',
                'route' => "/admin/{$tenantSlug}/downtime/downtime-events/create",
                'tone' => 'warning',
            ],
            [
                'label' => 'Escanear QR',
                'description' => 'Identifica un equipo desde su código.',
                'icon' => 'heroicon-o-qr-code',
                'route' => "/admin/{$tenantSlug}/equipment",
                'tone' => 'neutral',
            ],
            [
                'label' => 'Presupuesto',
                'description' => 'Gastos del mes y cuánto falta del presupuesto.',
                'icon' => 'heroicon-o-banknotes',
                'route' => "/admin/{$tenantSlug}/presupuesto",
                'tone' => 'brand',
            ],
            [
                'label' => 'Tablero de planta',
                'description' => 'MTTR, MTBF, disponibilidad y gráficas.',
                'icon' => 'heroicon-o-chart-bar',
                'route' => "/admin/{$tenantSlug}/dashboard",
                'tone' => 'info',
            ],
        ];
    }

    /**
     * Chronological cross-domain activity (work orders, issue reports, alerts),
     * merged newest-first for the timeline. Each entry carries the actor, a
     * human action verb, the entity, an icon, a discreet DS tone and the time.
     *
     * @return array<int, array{type: string, icon: string, tone: string, actor: string, action: string, title: string, meta: ?string, iso: string, at_human: string, time_human: string}>
     */
    public function recentActivity(int $limit = 12): array
    {
        return $this->remember('activity', function () use ($limit): array {
            $workOrders = WorkOrder::query()
                ->with(['equipment:id,name', 'createdBy:id,name'])
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(fn (WorkOrder $wo): array => [
                    'type' => 'work_order',
                    'icon' => 'heroicon-o-clipboard-document-list',
                    'tone' => 'brand',
                    'actor' => $wo->createdBy?->name ?? 'Sistema',
                    'action' => 'creó la orden',
                    'title' => trim(($wo->work_order_number ? "{$wo->work_order_number} · " : '').$wo->title),
                    'meta' => $wo->equipment?->name,
                    'at' => $wo->created_at,
                ]);

            $issueReports = EquipmentIssueReport::query()
                ->with(['equipment:id,name'])
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(fn (EquipmentIssueReport $report): array => [
                    'type' => 'issue_report',
                    'icon' => 'heroicon-o-exclamation-triangle',
                    'tone' => 'warning',
                    'actor' => $report->reporter_name ?? 'Sistema',
                    'action' => 'reportó una novedad',
                    'title' => str(strip_tags((string) $report->description))->limit(80)->value() ?: 'Reporte de novedad',
                    'meta' => $report->equipment?->name,
                    'at' => $report->created_at,
                ]);

            $alerts = Alert::query()
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(fn (Alert $alert): array => [
                    'type' => 'alert',
                    'icon' => 'heroicon-o-bell-alert',
                    'tone' => 'warning',
                    'actor' => 'Sistema',
                    'action' => 'generó una alerta',
                    'title' => $alert->title,
                    'meta' => $alert->severity?->label() ?? null,
                    'at' => $alert->created_at,
                ]);

            return $workOrders
                ->concat($issueReports)
                ->concat($alerts)
                ->filter(fn (array $item): bool => $item['at'] instanceof CarbonInterface)
                ->sortByDesc(fn (array $item): CarbonInterface => $item['at'])
                ->take($limit)
                ->map(function (array $item): array {
                    // Flatten Carbon to strings BEFORE it ever enters the cache or
                    // the Livewire public-property graph (CarbonImmutable does not
                    // survive serialize()/hydrate() — it returns as an incomplete
                    // object). The view consumes only these strings.
                    $item['iso'] = $item['at']->toIso8601String();
                    $item['at_human'] = $item['at']->diffForHumans();
                    $item['time_human'] = plant_local($item['at'])->translatedFormat('d M · H:i');
                    unset($item['at']);

                    return $item;
                })
                ->values()
                ->all();
        });
    }

    /**
     * Shape an Announcement into the card payload the view expects.
     *
     * @return array<string, mixed>
     */
    private function mapAnnouncement(Announcement $a): array
    {
        return [
            'id' => $a->id,
            'title' => $a->title,
            'subtitle' => $a->subtitle,
            'summary' => $a->subtitle ?: str(strip_tags((string) $a->body))->limit(160)->value(),
            'category' => $a->category?->value,
            'category_label' => $a->category?->label(),
            'category_color' => $a->category?->color() ?? 'gray',
            'image_url' => $a->imageUrl(),
            // Every news card gets a CTA: the custom label/URL when present,
            // otherwise "Leer más" pointing at the announcement detail page.
            'button_label' => $a->button_label ?: 'Leer más',
            'button_url' => $a->button_url,
            // String only — no Carbon in the cache / Livewire property graph.
            'published_human' => $a->published_at?->translatedFormat('d M Y'),
        ];
    }

    /**
     * Cache a section payload under a tenant-scoped key.
     *
     * @template TValue
     *
     * @param  callable(): TValue  $callback
     * @return TValue
     */
    private function remember(string $section, callable $callback): mixed
    {
        return Cache::remember(
            "home:{$this->tenantId}:{$section}",
            self::CACHE_TTL,
            $callback,
        );
    }

    /**
     * Invalidate every cached section for this tenant. Call after content edits.
     */
    public function flush(): void
    {
        foreach (['carousel', 'notices', 'news', 'activity', 'attention'] as $section) {
            Cache::forget("home:{$this->tenantId}:{$section}");
        }
    }

    /**
     * Collect every section the view needs in one shot.
     *
     * @param  array<string, mixed>  $hero  User/tenant greeting context built by the page.
     */
    public function snapshot(string $tenantSlug, array $hero = [], ?string $userId = null): HomePageData
    {
        $attention = $this->attentionRequired($tenantSlug);
        $hero['status'] = $this->heroStatus($attention);

        return new HomePageData(
            hero: $hero,
            attentionItems: $attention,
            quickActions: $this->quickActions($tenantSlug),
            carouselSlides: $this->carouselSlides(),
            importantNotices: $this->importantNotices(),
            newsAndCommunications: $this->newsAndCommunications(),
            recentActivity: $this->recentActivity(),
            myWorkOrders: $userId ? $this->myWorkOrders($userId, $tenantSlug) : ['count' => 0, 'overdue' => 0, 'items' => []],
        );
    }
}
