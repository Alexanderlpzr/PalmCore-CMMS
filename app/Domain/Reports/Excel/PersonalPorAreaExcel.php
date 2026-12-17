<?php

namespace App\Domain\Reports\Excel;

use App\Domain\HumanResources\Enums\PayrollParameter;
use App\Domain\HumanResources\Services\PayrollParameterService;
use App\Domain\HumanResources\Support\EmployeeProfileOptions as Options;
use App\Models\Employee;
use App\Models\EmployeeBonus;
use App\Models\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\Style;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * El personal activo agrupado por área específica, con lo que cuesta cada uno al mes: salario,
 * auxilio de transporte y bonos. Lo pidió Fronda el 2026-12-16 y solo lo descarga el
 * superadministrador: junta salarios de toda la empresa en un archivo.
 *
 * Una sola hoja, un bloque por área —en el orden de la ficha— con su subtotal, y al final el
 * total de la empresa. Quien no tiene área específica va en «Sin área» y no se pierde.
 *
 * El auxilio dice lo que la nómina haría hoy: la excepción de la ficha si la hay; si no, el
 * tope de salarios mínimos vigente. Los bonos son las bonificaciones de la ficha vigentes hoy,
 * con su valor mensual completo; las que se pagan por días laborados pueden salir menores en
 * la nómina.
 */
class PersonalPorAreaExcel
{
    public const HEADERS = [
        'Código',
        'Nombre',
        'Cédula',
        'Cargo',
        'Área',
        'Salario',
        'Fecha de ingreso',
        'Tipo de contrato',
        'Auxilio de transporte',
        'Tiene bonos',
        'Valor total de bonos',
    ];

    public const WITHOUT_AREA = 'Sin área';

    /** Columnas de pesos, base 1. */
    private const MONEY_COLUMNS = [6 => FrondaWorkbook::MONEY, 11 => FrondaWorkbook::MONEY];

    public function __construct(private readonly PayrollParameterService $parameters) {}

    public function download(Tenant $tenant, CarbonInterface $today): StreamedResponse
    {
        return $this->build($tenant, $today)->download($this->filename($today));
    }

    public function build(Tenant $tenant, CarbonInterface $today): FrondaWorkbook
    {
        $groups = $this->groups($tenant, $today);
        $count = $groups->sum(fn (Collection $rows): int => $rows->count());
        $width = count(self::HEADERS);

        $book = FrondaWorkbook::create($tenant)
            ->sheet('Personal por área')
            ->widths([1 => 9, 2 => 30, 3 => 14, 4 => 26, 5 => 16, 6 => 14, 7 => 12, 8 => 20, 9 => 12, 10 => 9, 11 => 18])
            ->banner(
                'Personal por área',
                ($count === 1 ? '1 trabajador activo' : "{$count} trabajadores activos").' al '.$today->locale('es')->translatedFormat('j \d\e F \d\e Y')
                    .' · Bonos vigentes hoy, por su valor mensual',
                $tenant->name,
                $width,
            );

        foreach ($groups as $area => $rows) {
            $book->merged(
                [$area.' · '.($rows->count() === 1 ? '1 trabajador' : $rows->count().' trabajadores'), ...array_fill(0, $width - 1, '')],
                1,
                $width,
                fn (): Style => $book->style(bold: true, fill: FrondaWorkbook::PETROL, color: 'FFFFFF', size: 11, border: false),
                20,
            )
                ->table(self::HEADERS, $rows, self::MONEY_COLUMNS);

            $this->totalsRow($book, "Subtotal {$area}", $rows);
            $book->blank();
        }

        if ($count > 0) {
            $this->totalsRow($book, 'Total de la empresa', $groups->flatten(1));
        } else {
            $book->row(['No hay trabajadores activos.']);
        }

        return $book->footer();
    }

    /**
     * Las filas de cada área, en el orden de la ficha y «Sin área» al final. Dentro de cada
     * área, por cargo y nombre, como la tabla de Personal.
     *
     * @return Collection<string, Collection<int, array<string, mixed>>>
     */
    public function groups(Tenant $tenant, CarbonInterface $today): Collection
    {
        $employees = Employee::query()
            ->forTenant((string) $tenant->getKey())
            ->active()
            ->orderBy('position')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get();

        $bonuses = EmployeeBonus::query()
            ->forTenant((string) $tenant->getKey())
            ->whereIn('employee_id', $employees->modelKeys())
            ->overlapping($today, $today)
            ->get(['employee_id', 'amount'])
            ->groupBy('employee_id')
            ->map(fn (Collection $rows): float => (float) $rows->sum('amount'));

        $smlmv = $this->parameters->valueOrDefault(PayrollParameter::Smlmv, $today, (string) $tenant->getKey());
        $maxSmlmv = $this->parameters->valueOrDefault(PayrollParameter::TransportAllowanceMaxSmlmv, $today, (string) $tenant->getKey());

        $byArea = $employees->groupBy(fn (Employee $employee): string => Options::SPECIFIC_AREAS[$employee->area_specific] ?? self::WITHOUT_AREA);

        return collect([...array_values(Options::SPECIFIC_AREAS), self::WITHOUT_AREA])
            ->filter(fn (string $area): bool => $byArea->has($area))
            ->mapWithKeys(fn (string $area): array => [$area => $byArea[$area]->map(fn (Employee $employee): array => $this->row(
                $employee,
                $area,
                $bonuses[(string) $employee->id] ?? 0.0,
                $this->transportAllowance($employee, $smlmv, $maxSmlmv),
            ))->values()]);
    }

    public function filename(CarbonInterface $today): string
    {
        return 'PERSONAL-POR-AREA-'.$today->format('Y-m-d').'.xlsx';
    }

    /** @return array<string, mixed> */
    private function row(Employee $employee, string $area, float $bonusTotal, string $transportAllowance): array
    {
        return array_combine(self::HEADERS, [
            $employee->employee_code,
            $employee->fullName(),
            $employee->document_number,
            $employee->position,
            $area,
            (float) $employee->base_salary,
            $employee->hire_date?->format('Y-m-d'),
            Options::CONTRACT_TYPES[$employee->contract_type] ?? null,
            $transportAllowance,
            $bonusTotal > 0 ? 'Sí' : 'No',
            $bonusTotal,
        ]);
    }

    /**
     * Sin el salario mínimo o el tope cargados no se puede decidir: decir «No» sería
     * inventarlo. La excepción de la ficha sí decide sola.
     */
    private function transportAllowance(Employee $employee, float $smlmv, float $maxSmlmv): string
    {
        if ($employee->transport_allowance_override === null && ($smlmv <= 0 || $maxSmlmv <= 0)) {
            return 'Sin parámetros';
        }

        return $employee->isEligibleForTransportAllowance($smlmv, $maxSmlmv) ? 'Sí' : 'No';
    }

    /**
     * La fila de subtotal o total: el rótulo ocupa de Código a Área para que no se parta.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function totalsRow(FrondaWorkbook $book, string $label, Collection $rows): void
    {
        $values = $this->totals($label, $rows);

        $book->merged($values, 1, 5, fn (int $column): Style => $book->style(
            bold: true,
            fill: 'D5EBDD',
            align: is_float($values[$column - 1]) ? CellAlignment::RIGHT : CellAlignment::LEFT,
            format: self::MONEY_COLUMNS[$column] ?? null,
        ));
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return list<mixed>
     */
    private function totals(string $label, Collection $rows): array
    {
        $count = $rows->count();

        return [
            $label,
            '', '', '', '',
            (float) $rows->sum('Salario'),
            '', '',
            $rows->where('Auxilio de transporte', 'Sí')->count()." de {$count}",
            $rows->where('Tiene bonos', 'Sí')->count()." de {$count}",
            (float) $rows->sum('Valor total de bonos'),
        ];
    }
}
