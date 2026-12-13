<?php

namespace App\Filament\Platform\Pages;

use App\Domain\Platform\Enums\DiskCategory;
use App\Domain\Platform\Enums\UsagePeriod;
use App\Domain\Platform\Services\ServerMeasurementService;
use App\Domain\Platform\Services\ServerUsageReport;
use App\Domain\Platform\Services\SystemHealthService;
use App\Models\ServerSample;
use App\Models\StorageUsage;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserActivity;
use App\Support\ServerUnits;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Livewire\Attributes\Url;

/**
 * El servidor: cuánto disco, memoria y procesador usa, y en qué.
 *
 * Hasta ahora solo se sabía entrando por SSH, y la respuesta sorprende: casi todo el disco
 * es la caché de publicar versiones nuevas, no el trabajo de la gente. Aquí se ve qué es
 * cada cosa, de qué empresa y de quién.
 *
 * Todo sale de mediciones ya guardadas (MeasureServerUsageJob): abrir la página no pone a
 * trabajar al servidor que se quiere cuidar.
 */
class ServerPage extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?string $navigationLabel = 'Servidor';

    protected static ?string $title = 'Servidor';

    protected static string|\UnitEnum|null $navigationGroup = 'Sistema';

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'servidor';

    protected string $view = 'filament.platform.server';

    #[Url(as: 'periodo')]
    public string $period = UsagePeriod::Week->value;

    public function getSubheading(): ?string
    {
        $latest = ServerSample::latestSample();

        return $latest === null
            ? null
            : 'Última medición: '.$latest->measured_at->locale('es')->diffForHumans().'. Se toma una cada quince minutos.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('measure')
                ->label('Medir ahora')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('gray')
                ->action(function (ServerMeasurementService $measurement): void {
                    $measurement->measure();

                    Notification::make()->title('Medición actualizada')->success()->send();
                }),
        ];
    }

    public function updatedPeriod(): void
    {
        $this->resetPage();
    }

    public function usagePeriod(): UsagePeriod
    {
        return UsagePeriod::tryFrom($this->period) ?? UsagePeriod::Week;
    }

    public function getViewData(): array
    {
        $sample = ServerSample::latestSample();

        if ($sample === null) {
            return ['sample' => null];
        }

        $report = app(ServerUsageReport::class);
        $period = $this->usagePeriod();
        $cpu = $report->cpu($period);

        return [
            'sample' => $sample,
            'periods' => UsagePeriod::cases(),
            'current' => $period,
            'diskPercent' => $sample->disk_total ? $sample->disk_used / $sample->disk_total * 100 : null,
            'memoryPercent' => $sample->memory_total ? $sample->memory_used / $sample->memory_total * 100 : null,
            'warningPercent' => SystemHealthService::DISK_WARNING_PERCENT,
            'criticalPercent' => SystemHealthService::DISK_CRITICAL_PERCENT,
            'forecast' => $this->forecastText($report->forecast()),
            'cpu' => $cpu,
            'userFiles' => $sample->disk_breakdown[DiskCategory::UserFiles->value] ?? 0,
            'database' => $sample->disk_breakdown[DiskCategory::Database->value] ?? 0,
            // Sin el programa que mide desde afuera falta parte del reparto, y hay que decirlo.
            'hostReported' => $sample->services !== [],
            'diskRows' => array_map(fn (array $row): array => [
                'label' => $row['category']->label(),
                'description' => $row['category']->description(),
                'value' => ServerUnits::bytes($row['bytes']),
                'percent' => $row['percent'],
            ], $report->disk($sample)),
            'cpuRows' => array_map(
                fn (array $row): array => ['value' => ServerUnits::seconds($row['seconds'])] + $row,
                $cpu['rows'],
            ),
            'memoryRows' => array_map(
                fn (array $row): array => ['value' => ServerUnits::bytes($row['bytes'])] + $row,
                $report->memory($sample),
            ),
            'fileRows' => array_map(fn (array $row): array => [
                'label' => $row['kind'],
                'description' => $row['files'] === 1 ? '1 archivo' : number_format($row['files'], 0, ',', '.').' archivos',
                'value' => ServerUnits::bytes($row['bytes']),
                'percent' => $row['percent'],
            ], $report->fileKinds()),
            'companies' => $report->companies($period),
        ];
    }

    /** @param  array{days: ?int, growth_per_day: int}|null  $forecast */
    private function forecastText(?array $forecast): string
    {
        return match (true) {
            $forecast === null => 'Con una semana de mediciones se podrá decir cuándo se llenaría.',
            $forecast['days'] === null => 'Lo que se guarda no está creciendo: a este paso no se llena.',
            $forecast['days'] > 730 => 'Lo que se guarda crece despacio: a este paso tardaría más de dos años en llenarse.',
            default => 'Lo que se guarda crece '.ServerUnits::bytes($forecast['growth_per_day']).' al día: a este paso se llenaría en '
                .($forecast['days'] > 60 ? ((int) round($forecast['days'] / 30)).' meses.' : $forecast['days'].' días.'),
        };
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading('Por persona')
            ->description('Lo que cada quien ha subido y lo que le pidió al servidor en el período. No se registra qué hizo ni qué pantallas abrió.')
            ->query(fn (): Builder => $this->peopleQuery())
            ->columns([
                TextColumn::make('name')
                    ->label('Persona')
                    ->description(fn (User $record): string => $record->email)
                    ->searchable(['name', 'email'])
                    ->sortable(),
                TextColumn::make('tenants.name')
                    ->label('Empresa')
                    ->placeholder('Plataforma')
                    ->limitList(1),
                TextColumn::make('cpu_ms')
                    ->label('Procesador')
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(query: $this->sortWithMissingLast('cpu_ms'))
                    ->formatStateUsing(fn (int $state): string => ServerUnits::seconds($state / 1000)),
                TextColumn::make('requests')
                    ->label('Solicitudes')
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(query: $this->sortWithMissingLast('requests'))
                    ->numeric(decimalPlaces: 0, decimalSeparator: ',', thousandsSeparator: '.'),
                TextColumn::make('storage_bytes')
                    ->label('Archivos subidos')
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(query: $this->sortWithMissingLast('storage_bytes'))
                    ->formatStateUsing(fn (int $state): string => ServerUnits::bytes($state)),
                TextColumn::make('last_activity_at')
                    ->label('Último uso')
                    ->placeholder('—')
                    ->alignEnd()
                    ->sortable(query: $this->sortWithMissingLast('last_activity_at'))
                    ->formatStateUsing(fn (string $state): string => CarbonImmutable::parse($state, 'UTC')
                        ->setTimezone(UsagePeriod::TIMEZONE)
                        ->format('d/m/Y H:i')),
            ])
            ->filters([
                SelectFilter::make('tenant')
                    ->label('Empresa')
                    ->options(fn (): array => Tenant::withTrashed()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, string $tenantId): Builder => $query->whereHas(
                            'tenants',
                            fn (Builder $query): Builder => $query->whereKey($tenantId),
                        ),
                    )),
            ])
            ->defaultSort(fn (Builder $query): Builder => $query->orderByRaw('cpu_ms desc nulls last, storage_bytes desc nulls last'))
            ->defaultPaginationPageOption(10)
            ->emptyStateHeading('Nadie ha usado la plataforma en este período')
            ->emptyStateDescription('El uso por persona se cuenta desde que existe esta página.');
    }

    /** Al ordenar por una cifra que puede faltar, quien no la tiene va siempre de último. */
    private function sortWithMissingLast(string $column): Closure
    {
        // La dirección llega del navegador y aquí se escribe a mano en la consulta.
        return fn (Builder $query, string $direction): Builder => $query->orderByRaw(
            $column.(strtolower($direction) === 'asc' ? ' asc' : ' desc').' nulls last',
        );
    }

    /**
     * Solo quien tiene algo que mostrar: subió archivos o usó la plataforma en el período.
     *
     * @return Builder<User>
     */
    private function peopleQuery(): Builder
    {
        $since = $this->usagePeriod()->start()->toDateString();
        $activity = fn (string $aggregate): QueryBuilder => UserActivity::query()->toBase()
            ->whereColumn('user_activities.user_id', 'users.id')
            ->where('date', '>=', $since)
            ->selectRaw($aggregate);

        return User::query()
            ->select('users.*')
            ->selectSub($activity('sum(cpu_ms)::bigint'), 'cpu_ms')
            ->selectSub($activity('sum(requests)::bigint'), 'requests')
            ->selectSub($activity('max(last_at)'), 'last_activity_at')
            ->selectSub(
                StorageUsage::query()->toBase()
                    ->whereColumn('storage_usages.user_id', 'users.id')
                    ->selectRaw('sum(bytes)::bigint'),
                'storage_bytes',
            )
            ->where(fn (Builder $query): Builder => $query
                ->whereIn('users.id', UserActivity::query()->where('date', '>=', $since)->select('user_id'))
                ->orWhereIn('users.id', StorageUsage::query()->whereNotNull('user_id')->select('user_id')))
            ->with('tenants:id,name');
    }
}
