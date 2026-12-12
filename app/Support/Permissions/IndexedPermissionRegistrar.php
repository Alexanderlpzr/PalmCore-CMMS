<?php

namespace App\Support\Permissions;

use Illuminate\Database\Eloquent\Collection;
use Spatie\Permission\Contracts\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * El registro de permisos de Spatie, con un índice por nombre que sirve con llaves UUID.
 *
 * La librería trae su propio índice, pero lo descarta cuando el modelo no tiene un `id`
 * entero, y los nuestros son UUID: cada pregunta de permiso recorría los 155 permisos uno
 * por uno. Medido en producción el 2026-12-11: 0,8 ms por permiso y 3 ms por política —que
 * pregunta varios, incluido uno que no existe, el de la habilidad—. Una sola pantalla del
 * panel pregunta más de cien veces: el menú solo se llevaba 100 ms de cada página.
 *
 * El índice se arma una vez por colección cargada. Cuando un permiso o un rol cambia, la
 * librería suelta la colección y carga otra; el índice se rehace con ella.
 */
class IndexedPermissionRegistrar extends PermissionRegistrar
{
    /** La colección con la que se armó el índice: si cambió, el índice no vale. */
    private ?Collection $indexedPermissions = null;

    /** @var array<string, array<string, Permission>> guard => nombre => permiso */
    private array $permissionsByName = [];

    /**
     * @param  array<string, mixed>  $params
     */
    public function getPermissions(array $params = [], bool $onlyOne = false): Collection
    {
        if (! $onlyOne || ! $this->asksOnlyForName($params)) {
            return parent::getPermissions($params, $onlyOne);
        }

        if (! $this->permissions instanceof Collection) {
            // Carga la colección; buscar el nombre por el índice empieza en la siguiente.
            return parent::getPermissions($params, $onlyOne);
        }

        $permission = $this->permissionsByName()[$params['guard_name']][$params['name']] ?? null;

        return new Collection($permission === null ? [] : [$permission]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function asksOnlyForName(array $params): bool
    {
        return count($params) === 2
            && is_string($params['name'] ?? null)
            && is_string($params['guard_name'] ?? null);
    }

    /**
     * @return array<string, array<string, Permission>>
     */
    private function permissionsByName(): array
    {
        if ($this->indexedPermissions !== $this->permissions) {
            $this->indexedPermissions = $this->permissions;
            $this->permissionsByName = [];

            foreach ($this->permissions as $permission) {
                $this->permissionsByName[$permission->guard_name][$permission->name] ??= $permission;
            }
        }

        return $this->permissionsByName;
    }
}
