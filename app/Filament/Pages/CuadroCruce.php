<?php

namespace App\Filament\Pages;

use App\Domain\Commercial\Enums\CommercialProduct;
use App\Domain\Commercial\Enums\PlanVersion;
use App\Domain\Commercial\Services\AnnualPlanService;
use App\Domain\Commercial\Services\CommercialPlanReport;
use App\Domain\Commercial\Services\MonthlyManagementReport;
use App\Domain\Commercial\Services\OilTankService;
use App\Filament\Concerns\DownloadsManagementReport;
use App\Models\AnnualPlan;
use App\Models\AnnualPlanChange;
use App\Models\Customer;
use App\Models\FruitSupplier;
use App\Models\SalesDispatch;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Lo que la Directora Administrativa mira: las hojas «Resumen» y «Cuadro Cruce» de su
 * Excel. Por cliente y mes, lo proyectado contra lo despachado, lo facturado y lo pagado;
 * la fruta proyectada contra la recibida; y la cartera.
 *
 * Se compara contra la reproyección —el plan vigente— o contra el original aprobado, para
 * ver qué se esperaba al empezar el año. Todo sale de los despachos y del plan. Lo único
 * que se toca aquí es lo proyectado de aceite mes a mes: la Directora lo ajusta con un clic
 * en la celda, y el ajuste va a la reproyección con su motivo, como si lo hubiera hecho en
 * el Plan anual. El original no se toca nunca desde aquí.
 */
class CuadroCruce extends Page
{
    use DownloadsManagementReport;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPresentationChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Comercial';

    protected static ?string $navigationLabel = 'Cuadro cruce';

    protected static ?string $title = 'Cuadro cruce';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'cuadro-cruce';

    protected string $view = 'filament.pages.cuadro-cruce';

    #[Url(as: 'anio')]
    public ?int $year = null;

    /** Contra qué plan se mide: «reproyeccion» (el vigente) u «original». */
    #[Url(as: 'contra')]
    public string $against = 'reproyeccion';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('viewAny', Customer::class) ?? false;
    }

    public function mount(): void
    {
        $this->year ??= (int) plant_now()->format('Y');

        if (! in_array($this->against, [PlanVersion::Original->value, PlanVersion::Reproyeccion->value], true)) {
            $this->against = PlanVersion::Reproyeccion->value;
        }
    }

    protected function getHeaderActions(): array
    {
        return [$this->managementReportActions()];
    }

    /** Si quien mira puede ajustar lo proyectado desde las celdas: solo contra la reproyección. */
    public function canAdjust(): bool
    {
        $plan = $this->plan();

        return $this->against === PlanVersion::Reproyeccion->value
            && $plan !== null
            && $plan->isEditable()
            && (auth()->user()?->can('create', AnnualPlan::class) ?? false);
    }

    /**
     * Ajusta lo proyectado de aceite de un cliente en un mes. Se abre desde la celda con
     * los argumentos customer (id o «por-concretar») y month.
     */
    public function ajustarProyectadoAction(): Action
    {
        return Action::make('ajustarProyectado')
            ->authorize(fn (): bool => $this->canAdjust())
            ->modalWidth('md')
            ->modalHeading(fn (array $arguments): string => 'Proyectado · '.$this->customerName((string) ($arguments['customer'] ?? '')).' · '.(MonthlyManagementReport::MONTHS[(int) ($arguments['month'] ?? 0)] ?? ''))
            ->modalDescription(function (array $arguments): string {
                $cell = $this->cell((string) ($arguments['customer'] ?? ''), (int) ($arguments['month'] ?? 0));
                $tons = fn (?float $value): string => $value === null ? 'sin plan' : number_format($value, 2, ',', '.').' tn';

                return "Despachado: {$tons($cell['dispatched'])} · Original aprobado: {$tons($cell['original'])}";
            })
            ->fillForm(fn (array $arguments): array => [
                'tons' => $this->cell((string) ($arguments['customer'] ?? ''), (int) ($arguments['month'] ?? 0))['projected'],
            ])
            ->schema([
                TextInput::make('tons')
                    ->label('Proyectado (tn)')
                    ->helperText('Vacío o en cero, el mes queda sin plan.')
                    // Como en el Plan anual: «1.234,5», «1234,5» o «1234.5».
                    ->inputMode('decimal')
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        try {
                            if ((AnnualPlanService::number($value) ?? 0) < 0) {
                                $fail('Las toneladas no pueden ser negativas.');
                            }
                        } catch (\DomainException $exception) {
                            $fail($exception->getMessage());
                        }
                    })
                    ->autofocus(),
                Textarea::make('reason')
                    ->label('Motivo (opcional)')
                    ->placeholder('Por ejemplo: el cliente pidió un camión más.')
                    ->rows(2)
                    ->maxLength(500),
            ])
            ->modalSubmitActionLabel('Guardar')
            ->extraModalFooterActions(function (Action $action, array $arguments): array {
                $dispatched = $this->cell((string) ($arguments['customer'] ?? ''), (int) ($arguments['month'] ?? 0))['dispatched'];

                return $dispatched === null ? [] : [
                    $action->makeModalSubmitAction('igualar', arguments: ['igualar' => true])
                        ->label('Igualar a lo despachado ('.number_format($dispatched, 2, ',', '.').' tn)'),
                ];
            })
            ->action(function (array $data, array $arguments): void {
                $customerId = (string) ($arguments['customer'] ?? '');
                $month = (int) ($arguments['month'] ?? 0);

                if ($month < 1 || $month > 12 || $customerId === '') {
                    return;
                }

                $cell = $this->cell($customerId, $month);
                $tons = ($arguments['igualar'] ?? false) ? $cell['dispatched'] : ($data['tons'] ?? null);

                try {
                    app(AnnualPlanService::class)->setSale($this->plan(), $customerId, CommercialProduct::Cpo, $month, $tons, auth()->user(), null, $data['reason'] ?? null);
                } catch (\DomainException $exception) {
                    Notification::make()->title($exception->getMessage())->danger()->send();

                    return;
                }

                $now = $this->cell($customerId, $month)['projected'];
                $tn = fn (?float $value): string => $value === null ? 'sin plan' : number_format($value, 2, ',', '.').' tn';

                Notification::make()
                    ->title($this->customerName($customerId).' · '.MonthlyManagementReport::MONTHS[$month].': '.$tn($cell['projected']).' → '.$tn($now))
                    ->body('Quedó en la reproyección; se ve en Plan anual → Cambios.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Las celdas de aceite cuya reproyección ya no dice lo del original, con el último ajuste
     * de cada una, para marcarlas en el cuadro.
     *
     * @return array<string, array<int, array{original: ?float, note: string}>>
     */
    public function adjustedCells(): array
    {
        $plan = $this->plan();

        if ($this->against !== PlanVersion::Reproyeccion->value || $plan === null || $plan->version !== PlanVersion::Reproyeccion) {
            return [];
        }

        $report = app(CommercialPlanReport::class);
        $original = $report->salesPlan(app(AnnualPlanService::class)->find($this->tenantId(), (int) $this->year, PlanVersion::Original), CommercialProduct::Cpo);
        $current = $report->salesPlan($plan, CommercialProduct::Cpo);
        $zone = filament()->getTenant()->plantTimezone();

        $lastChanges = AnnualPlanChange::query()
            ->with('user:id,name')
            ->where('annual_plan_id', $plan->id)
            ->where('label', 'like', 'Ventas '.CommercialProduct::Cpo->shortLabel().' · %')
            ->latest()
            ->get()
            ->unique(fn (AnnualPlanChange $change): string => $change->label.'|'.$change->month)
            ->keyBy(fn (AnnualPlanChange $change): string => $change->label.'|'.$change->month);

        $cells = [];

        foreach (array_unique([...array_keys($original), ...array_keys($current)]) as $customerId) {
            foreach (range(1, 12) as $month) {
                $before = isset($original[$customerId][$month]) ? round((float) $original[$customerId][$month], 2) : null;
                $now = isset($current[$customerId][$month]) ? round((float) $current[$customerId][$month], 2) : null;

                if ($before === $now) {
                    continue;
                }

                $tn = fn (?float $value): string => $value === null ? 'sin plan' : number_format($value, 0, ',', '.');
                $note = "Original: {$tn($before)} tn";
                $change = $lastChanges->get('Ventas '.CommercialProduct::Cpo->shortLabel().' · '.$this->customerName($customerId).'|'.$month);

                if ($change !== null) {
                    $note .= ' · ajustado el '.$change->created_at->setTimezone($zone)->format('d/m').($change->user ? ' por '.$change->user->name : '').($change->reason ? ': '.$change->reason : '');
                }

                $cells[$customerId][$month] = ['original' => $before, 'note' => $note];
            }
        }

        return $cells;
    }

    /**
     * Lo de un cliente en un mes de aceite: proyectado en el plan que se mira, en el
     * original y despachado. Null donde no hay nada.
     *
     * @return array{projected: ?float, original: ?float, dispatched: ?float}
     */
    private function cell(string $customerId, int $month): array
    {
        $report = app(CommercialPlanReport::class);
        $tenantId = $this->tenantId();
        $year = (int) $this->year;
        $value = fn (array $values): ?float => isset($values[$customerId][$month]) && (float) $values[$customerId][$month] > 0 ? round((float) $values[$customerId][$month], 2) : null;

        return [
            'projected' => $value($report->salesPlan($this->plan(), CommercialProduct::Cpo)),
            'original' => $value($report->salesPlan(app(AnnualPlanService::class)->find($tenantId, $year, PlanVersion::Original), CommercialProduct::Cpo)),
            'dispatched' => $value($report->dispatched($tenantId, $year, CommercialProduct::Cpo)),
        ];
    }

    private function customerName(string $customerId): string
    {
        if ($customerId === AnnualPlanService::UNASSIGNED) {
            return 'Por concretar';
        }

        return Customer::query()->whereKey($customerId)->value('name') ?? '—';
    }

    public function plan(): ?AnnualPlan
    {
        $service = app(AnnualPlanService::class);
        $tenantId = $this->tenantId();

        return $this->against === PlanVersion::Original->value
            ? $service->find($tenantId, (int) $this->year, PlanVersion::Original)
            : $service->current($tenantId, (int) $this->year);
    }

    /**
     * Todo lo que pinta la vista, calculado una vez.
     *
     * @return array<string, mixed>
     */
    public function data(): array
    {
        $report = app(CommercialPlanReport::class);
        $tenantId = $this->tenantId();
        $year = (int) $this->year;
        $plan = $this->plan();

        $products = [];

        foreach (CommercialProduct::cases() as $product) {
            $projected = $report->salesPlan($plan, $product);
            $dispatched = $report->dispatched($tenantId, $year, $product);
            $transit = $report->inTransit($tenantId, $year, $product);
            $billing = $report->billing($tenantId, $year, $product);
            $customerIds = array_unique([...array_keys($projected), ...array_keys($dispatched), ...array_keys($transit), ...array_keys($billing)]);

            $rows = [];

            foreach ($customerIds as $id) {
                $planned = array_sum($projected[$id] ?? []);
                $done = array_sum($dispatched[$id] ?? []);
                $onTheWay = $transit[$id]['tons'] ?? 0.0;
                $bill = $billing[$id] ?? ['invoiced_tons' => 0.0, 'uninvoiced_tons' => 0.0, 'invoiced' => 0.0, 'paid' => 0.0, 'receivable' => 0.0, 'invoices_pending' => 0];

                $rows[$id] = [
                    'projected' => round($planned, 2),
                    'dispatched' => round($done, 2),
                    'in_transit' => $onTheWay,
                    'loads_in_transit' => $transit[$id]['loads'] ?? 0,
                    'pending' => round(max($planned - $done - $onTheWay, 0), 2),
                    'ratio' => $planned > 0 ? $done / $planned : null,
                    'projected_months' => $projected[$id] ?? [],
                    'dispatched_months' => $dispatched[$id] ?? [],
                    ...$bill,
                ];
            }

            $products[$product->value] = [
                'rows' => $rows,
                'projected_months' => $report->monthTotals($projected),
                'dispatched_months' => $report->monthTotals($dispatched),
                'invoiced_by_month' => $report->invoicedByMonth($tenantId, $year, $product),
            ];
        }

        $fruitPlan = $report->fruitPlan($plan);
        $fruitReal = $report->fruitReal($tenantId, $year);

        return [
            'products' => $products,
            'fruit_plan' => $fruitPlan,
            'fruit_real' => $fruitReal,
            'fruit_plan_months' => $report->monthTotals($fruitPlan),
            'fruit_real_months' => $report->monthTotals($fruitReal),
            'last_loaded_on' => SalesDispatch::query()->whereYear('loaded_on', $year)->max('loaded_on'),
            'tanks' => app(OilTankService::class)->latest($tenantId),
            'aging' => $report->aging($tenantId),
            'mix' => $report->marketMix($plan, $tenantId, $year),
        ];
    }

    /** @return array<string, array{name: string, market: string}> */
    public function customers(): array
    {
        return Customer::query()->get(['id', 'name', 'market'])
            ->mapWithKeys(fn (Customer $customer): array => [$customer->id => ['name' => $customer->name, 'market' => $customer->market->label()]])
            ->all();
    }

    /** @return array<string, string> */
    public function suppliers(): array
    {
        return FruitSupplier::query()->orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all();
    }

    /** El estado de la facturación de un cliente, en palabras, como el Excel. */
    public static function billingState(array $row): string
    {
        return match (true) {
            $row['dispatched'] <= 0 && $row['invoiced'] <= 0 => 'Sin despachos',
            $row['uninvoiced_tons'] > 0.5 => 'Con tn sin facturar',
            $row['receivable'] > 1 => 'Pendiente de cobro',
            default => 'Al día',
        };
    }

    private function tenantId(): string
    {
        return (string) filament()->getTenant()->getKey();
    }
}
