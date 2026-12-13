<?php

namespace App\Models;

use App\Domain\HumanResources\Enums\EmployeeDocumentType;
use App\Domain\HumanResources\Enums\EmploymentStatus;
use App\Domain\Shared\Models\BaseModel;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Una persona en la nómina de la empresa.
 *
 * Deliberadamente separado de `User`: el operario de prensa existe para la nómina, no
 * para el CMMS, y ninguno de los 48 de la extractora inicia sesión. `user` queda como
 * enlace opcional para los pocos que sí entran.
 *
 * @property-read string $full_name
 */
#[Fillable([
    'tenant_id',
    'plant_id',
    'user_id',
    'employee_code',
    'company_code',
    'document_type',
    'document_number',
    'document_issue_date',
    'document_issue_place',
    'first_name',
    'last_name',
    'birth_date',
    'sex',
    'has_children',
    'children_count',
    'blood_type',
    'allergies',
    'address',
    'city',
    'residence_zone',
    'phone',
    'email',
    'emergency_contact_name',
    'emergency_contact_relationship',
    'emergency_contact_phone',
    'position',
    'immediate_supervisor',
    'contract_type',
    'area',
    'area_specific',
    'base_salary',
    'salary_type',
    'excluded_from_overtime',
    'transport_allowance_override',
    'hire_date',
    'contract_end_date',
    'termination_date',
    'status',
    'eps',
    'pension_fund',
    'severance_fund',
    'arl',
    'compensation_fund',
    'shirt_size',
    'pants_size',
    'boot_size',
    'jacket_size',
    'arl_risk_class',
    'notes',
])]
class Employee extends BaseModel
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    protected $table = 'hr_employees';

    // ── Relationships ─────────────────────────────────────────────────────────

    public function plant(): BelongsTo
    {
        return $this->belongsTo(Plant::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function qrCode(): HasOne
    {
        return $this->hasOne(EmployeeQrCode::class)->where('is_active', true);
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(EmployeeQrCode::class);
    }

    public function attendanceScans(): HasMany
    {
        return $this->hasMany(AttendanceScan::class);
    }

    public function attendanceDays(): HasMany
    {
        return $this->hasMany(AttendanceDay::class);
    }

    public function novelties(): HasMany
    {
        return $this->hasMany(EmployeeNovelty::class);
    }

    public function bonuses(): HasMany
    {
        return $this->hasMany(EmployeeBonus::class);
    }

    public function deductions(): HasMany
    {
        return $this->hasMany(EmployeeDeduction::class);
    }

    /** La carpeta del trabajador: cédula, contrato, exámenes, afiliaciones. */
    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    // ── Scopes ────────────────────────────────────────────────────────────────

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', EmploymentStatus::Activo);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    public function fullName(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }

    public function getFullNameAttribute(): string
    {
        return $this->fullName();
    }

    /**
     * El consecutivo corto con el que se nombra a la gente en planta, a tres dígitos.
     *
     * Se guarda como texto y no como número porque es un identificador, no una cantidad:
     * el 004 no es «cuatro», y un día puede llevar letra.
     */
    public static function formatCode(int|string|null $code): ?string
    {
        $code = trim((string) $code);

        if ($code === '') {
            return null;
        }

        return ctype_digit($code) ? str_pad($code, 3, '0', STR_PAD_LEFT) : $code;
    }

    /** El siguiente consecutivo libre de la empresa, para proponerlo al crear una ficha. */
    public static function nextCode(string $tenantId): string
    {
        $highest = static::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereRaw("employee_code ~ '^[0-9]+$'")
            ->selectRaw('max(cast(employee_code as integer)) as highest')
            ->value('highest');

        return static::formatCode(((int) $highest) + 1);
    }

    /**
     * Los documentos obligatorios que todavía faltan en la carpeta.
     *
     * Un documento vencido cuenta como presente: la carpeta está completa, y el vencido
     * se señala aparte en la pestaña, donde se ve en rojo.
     *
     * @return list<EmployeeDocumentType>
     */
    public function missingRequiredDocuments(): array
    {
        $present = $this->documents->pluck('document_type')->unique();

        return array_values(array_filter(
            EmployeeDocumentType::required(),
            fn (EmployeeDocumentType $type): bool => ! $present->contains($type),
        ));
    }

    /** Cuántos de los obligatorios ya están, sobre cuántos son. */
    public function requiredDocumentsProgress(): string
    {
        $total = count(EmployeeDocumentType::required());

        return ($total - count($this->missingRequiredDocuments())).'/'.$total;
    }

    /**
     * ¿Causa horas extras y recargos?
     *
     * Dos motivos lo excluyen y son distintos: el trabajador de dirección, confianza y
     * manejo —el supervisor, el jefe, el director— porque la ley no se las reconoce, y
     * el de salario integral porque ya las lleva incorporadas en su remuneración. En la
     * nómina de agosto de la extractora esto cubre a 14 de 48 personas, y es la
     * diferencia entre un reloj que informa y un reloj que inventa pasivo laboral.
     */
    /** Los tramos del contrato a término fijo que se ofrecen al crearlo, en meses. */
    public const FIXED_TERM_MONTHS = [3, 6, 9, 12];

    /** El último día de un contrato a término fijo que arranca en esa fecha: 3 meses desde el 1/10 terminan el 31/12. */
    public static function fixedTermEnd(CarbonInterface $start, int $months): CarbonInterface
    {
        $start = CarbonImmutable::instance($start);
        $target = $start->addMonthsNoOverflow($months);

        // Si el mes de llegada no tiene ese día (30/11 + 3 meses), el contrato termina el
        // último día de ese mes: el 28 de febrero, no el 27.
        return $start->day > $target->day ? $target : $target->subDay();
    }

    /** ¿El contrato a término fijo vence en los próximos días? Es cuando hay que avisar si no se renueva. */
    public function contractEndsWithin(int $days): bool
    {
        return $this->contract_type === 'fijo'
            && $this->contract_end_date !== null
            && $this->contract_end_date->between(plant_today()->startOfDay(), plant_today()->addDays($days)->endOfDay());
    }

    public function earnsOvertime(): bool
    {
        return ! $this->excluded_from_overtime && $this->salary_type !== 'integral';
    }

    /**
     * ¿Le corresponde auxilio de transporte, con el tope vigente en esa fecha?
     *
     * `transport_allowance_override` gana cuando está definido. Existe porque en el libro
     * actual la excepción se hace borrando la fórmula de la celda, y el resultado es un
     * hueco que nadie sabe si fue una decisión o un descuido: en la nómina de agosto hay
     * exactamente uno, y son 224.185 pesos que el empleado no recibió.
     */
    public function isEligibleForTransportAllowance(float $smlmv, float $maxSmlmv): bool
    {
        if ($this->transport_allowance_override !== null) {
            return $this->transport_allowance_override;
        }

        return (float) $this->base_salary <= $smlmv * $maxSmlmv;
    }

    // ── Casts ─────────────────────────────────────────────────────────────────

    protected function casts(): array
    {
        return [
            'base_salary' => 'decimal:2',
            'excluded_from_overtime' => 'boolean',
            'transport_allowance_override' => 'boolean',
            'document_issue_date' => 'date',
            'birth_date' => 'date',
            'has_children' => 'boolean',
            'children_count' => 'integer',
            'hire_date' => 'date',
            'contract_end_date' => 'date',
            'termination_date' => 'date',
            'status' => EmploymentStatus::class,
        ];
    }
}
