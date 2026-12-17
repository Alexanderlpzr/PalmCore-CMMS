<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Domain\Reports\Excel\PersonalExcelExport;
use App\Domain\Reports\Excel\PersonalPorAreaExcel;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Widgets\Lists\EmployeeKpis;
use App\Models\Employee;
use App\Models\Tenant;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListEmployees extends ListRecords
{
    protected static string $resource = EmployeeResource::class;

    /** Lo que dice la tabla en cuatro tarjetas; cada una filtra la lista al tocarla. */
    protected function getHeaderWidgets(): array
    {
        return [EmployeeKpis::class];
    }

    /** El aviso de contratos fijos que vencen en 30 días, a la vista sin filtrar. */
    public function getSubheading(): ?string
    {
        $count = Employee::query()
            ->active()
            ->where('contract_type', 'fijo')
            ->whereBetween('contract_end_date', [plant_today()->toDateString(), plant_today()->addDays(30)->toDateString()])
            ->count();

        return match ($count) {
            0 => null,
            1 => '1 contrato a término fijo vence en los próximos 30 días. Use el filtro «Contrato fijo vence en 30 días».',
            default => "{$count} contratos a término fijo vencen en los próximos 30 días. Use el filtro «Contrato fijo vence en 30 días».",
        };
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->personalPorAreaAction(),
            $this->exportarExcelAction(),
            CreateAction::make(),
        ];
    }

    /**
     * Salario, contrato, auxilio y bonos del personal activo, en bloques por área específica.
     * Solo para el superadministrador: junta los salarios de toda la empresa en un archivo.
     */
    private function personalPorAreaAction(): Action
    {
        return Action::make('personalPorArea')
            ->label('Personal por área')
            ->tooltip('Solo superadministrador: salario, contrato, auxilio de transporte y bonos de cada trabajador activo, agrupados por área')
            ->icon(Heroicon::OutlinedRectangleGroup)
            ->color('gray')
            ->visible(fn (): bool => (bool) auth()->user()?->is_super_admin)
            ->authorize(fn (): bool => (bool) auth()->user()?->is_super_admin)
            ->action(function (PersonalPorAreaExcel $export): ?StreamedResponse {
                $tenant = Filament::getTenant();

                return $tenant instanceof Tenant ? $export->download($tenant, plant_today()) : null;
            });
    }

    /**
     * Toda la información del personal en un libro: la ficha completa con el salario y las
     * horas del mes elegido, y en hojas aparte las novedades, bonificaciones, descuentos y
     * documentos.
     *
     * Por omisión van todas las personas, también las retiradas que la tabla esconde; la otra
     * opción sale de `getFilteredTableQuery()`, con los filtros y la búsqueda puestos.
     */
    private function exportarExcelAction(): Action
    {
        return Action::make('exportarExcel')
            ->label('Descargar toda la información')
            ->tooltip('Un Excel con la ficha, las horas, las novedades, las bonificaciones, los descuentos y los documentos de cada persona')
            ->icon(Heroicon::OutlinedTableCells)
            ->color('gray')
            ->modalHeading('Descargar toda la información del personal')
            ->modalDescription('Un Excel con una hoja de fichas y otras de novedades, bonificaciones, descuentos y documentos.')
            ->modalSubmitActionLabel('Descargar Excel')
            ->schema([
                Radio::make('quienes')
                    ->label('¿De quiénes?')
                    ->options([
                        'todos' => 'Todas las personas, también las retiradas',
                        'tabla' => 'Solo las que muestra la tabla, con sus filtros',
                    ])
                    ->default('todos')
                    ->required(),
                Select::make('mes')
                    ->label('Horas del mes')
                    ->options(self::lastTwelveMonths())
                    ->default(plant_now()->format('Y-m'))
                    ->required()
                    ->native(false),
            ])
            ->action(function (array $data, PersonalExcelExport $export): ?StreamedResponse {
                $query = $data['quienes'] === 'tabla'
                    ? $this->getFilteredTableQuery()
                    // La empresa va dicha aquí, y no solo por el alcance global: el libro lleva salarios.
                    : static::getResource()::getEloquentQuery()->forTenant((string) Filament::getTenant()?->getKey());

                if ($query === null) {
                    return null;
                }

                $user = auth()->user();

                return $export->download(
                    $query,
                    Carbon::createFromFormat('Y-m-d', $data['mes'].'-01'),
                    $user?->can('viewAnySalary', Employee::class) ?? false,
                    array_keys(array_filter(
                        PersonalExcelExport::RECORD_SHEETS,
                        fn (string $model): bool => $user?->can('viewAny', $model) ?? false,
                    )),
                );
            });
    }

    /** @return array<string, string> «2026-09» => «Septiembre de 2026», del actual hacia atrás. */
    private static function lastTwelveMonths(): array
    {
        $months = [];

        for ($i = 0; $i < 12; $i++) {
            $month = plant_today()->startOfMonth()->subMonths($i);
            $months[$month->format('Y-m')] = ucfirst($month->translatedFormat('F \d\e Y'));
        }

        return $months;
    }
}
