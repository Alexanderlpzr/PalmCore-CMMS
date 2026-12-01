<?php

namespace App\Policies;

use App\Domain\HumanResources\Enums\AttendanceDayStatus;
use App\Models\AttendanceDay;
use App\Models\User;
use App\Policies\Concerns\AuthorizesBulkActions;

/**
 * Ver las horas y firmarlas son dos facultades distintas.
 *
 * `attendance.confirm` es la que carga la responsabilidad: quien la tiene está diciendo
 * que esas horas son las que se trabajaron y las que se van a pagar. Portería no la
 * recibe —marca el reloj, no responde por él— y el editar queda cerrado para todos,
 * porque una fila se corrige reconstruyéndola desde las marcas, nunca escribiendo horas
 * a mano que no correspondan a ningún escaneo.
 */
class AttendanceDayPolicy
{
    use AuthorizesBulkActions;

    protected const ?string BULK_PERMISSION = null;

    public function viewAny(User $user): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('attendance.view');
    }

    public function view(User $user, AttendanceDay $day): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('attendance.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AttendanceDay $day): bool
    {
        return false;
    }

    public function delete(User $user, AttendanceDay $day): bool
    {
        return false;
    }

    /** Firmar las horas del día. Solo tiene sentido sobre una propuesta. */
    public function confirm(User $user, AttendanceDay $day): bool
    {
        if ($day->status === AttendanceDayStatus::Confirmada) {
            return false;
        }

        return $user->is_super_admin || $user->hasPermissionTo('attendance.confirm');
    }

    /**
     * Corregir un día sin firmar: la hora de sus marcas, sus horas a mano o anularlo. Es
     * de quien firma las horas; uno confirmado se reabre antes.
     */
    public function correct(User $user, AttendanceDay $day): bool
    {
        if ($day->status === AttendanceDayStatus::Confirmada) {
            return false;
        }

        return $user->is_super_admin || $user->hasPermissionTo('attendance.confirm');
    }

    /**
     * Ajustar las horas de un día ya confirmado o anularlo, por una novedad que llegó
     * tarde. Sigue confirmado y el cambio queda con quién y por qué; lo que ya se pagó en
     * una nómina cerrada lo protege el servicio.
     */
    public function editConfirmed(User $user, AttendanceDay $day): bool
    {
        if ($day->status !== AttendanceDayStatus::Confirmada) {
            return false;
        }

        return $user->is_super_admin || $user->hasPermissionTo('attendance.confirm');
    }

    /**
     * Marcar a qué grupo se cargan las horas del día en el indicador «factor de horas».
     * No cambia lo que se paga, así que vale también sobre un día confirmado.
     */
    public function tag(User $user, AttendanceDay $day): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('attendance.confirm');
    }

    /** Devolver un día firmado a propuesta, para rehacerlo. */
    public function reopen(User $user, AttendanceDay $day): bool
    {
        if ($day->status !== AttendanceDayStatus::Confirmada) {
            return false;
        }

        return $user->is_super_admin || $user->hasPermissionTo('attendance.confirm');
    }

    /** Reconstruir un período desde las marcas del reloj. */
    public function build(User $user): bool
    {
        return $user->is_super_admin || $user->hasPermissionTo('attendance.confirm');
    }
}
