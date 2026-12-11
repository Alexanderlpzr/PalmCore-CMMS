<?php

namespace App\Models;

use App\Infrastructure\Tenancy\CurrentTenant;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token', 'is_super_admin'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasAvatar, HasTenants, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, HasUuids, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable, PasskeyAuthenticatable, SoftDeletes, TwoFactorAuthenticatable;

    public function newUniqueId(): string
    {
        return (string) Str::uuid7();
    }

    // ─── Filament: FilamentUser ───────────────────────────────────────────────

    // Only checks identity — never Spatie permissions, because Filament calls
    // this before ResolveTenant middleware has run (no team context yet).
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_active && ! $this->trashed();
    }

    // ─── Filament: HasTenants ────────────────────────────────────────────────

    public function canAccessTenant(Model $tenant): bool
    {
        if ($this->is_super_admin) {
            return true;
        }

        return $this->tenants()->where('tenants.id', $tenant->getKey())->exists();
    }

    public function getTenants(Panel $panel): Collection
    {
        if ($this->is_super_admin) {
            return Tenant::all();
        }

        return $this->tenants;
    }

    // ─── Filament: HasAvatar ─────────────────────────────────────────────────

    public function getFilamentAvatarUrl(): ?string
    {
        return file_signed_url(persistent_disk(), $this->profile?->avatar_path);
    }

    /**
     * La foto vive en `user_profiles`, no en `users`. El campo de foto de los
     * formularios de usuario lee `avatar_path` del registro al validar, para compararlo
     * con el archivo anterior; sin este acceso, con `preventAccessingMissingAttributes`
     * —activo fuera de producción— guardar la ficha de cualquier usuario reventaba.
     *
     * Solo lectura: quien guarda la foto escribe en el perfil, nunca en `users`.
     */
    protected function avatarPath(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->profile?->avatar_path);
    }

    // ─── Relationships ───────────────────────────────────────────────────────

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_users')
            ->using(TenantUser::class)
            ->withPivot('is_primary_tenant', 'is_owner', 'joined_at', 'invited_by')
            ->withTimestamps();
    }

    public function profile(): HasOne
    {
        return $this->hasOne(UserProfile::class)->withDefault();
    }

    /** Sus ingresos, salidas e intentos fallidos. */
    public function loginLogs(): HasMany
    {
        return $this->hasMany(LoginLog::class);
    }

    /** Las veces que un superadministrador entró como esta persona. */
    public function impersonationsReceived(): HasMany
    {
        return $this->hasMany(ImpersonationLog::class, 'impersonated_user_id');
    }

    /**
     * Lo que se le cambió a la cuenta desde la plataforma. Solo eso: `User` no lleva el
     * trait Auditable, que guardaría el hash de la contraseña y cada inicio de sesión.
     */
    public function accountChanges(): HasMany
    {
        return $this->hasMany(AuditLog::class, 'auditable_id')->where('auditable_type', self::class);
    }

    // ─── Scopes ──────────────────────────────────────────────────────────────

    /**
     * Users eligible for operational assignment (technician/executor pickers).
     *
     * The role filter was dropped when the matrix collapsed to a single tenant
     * role: anyone in the tenant can receive work. Tenant isolation is explicit
     * here because it used to ride on the roles relation, which Spatie scopes by
     * team_id — filtering without it would leak users from other tenants.
     */
    public function scopeOperationalStaff(Builder $query): Builder
    {
        $query->where('is_super_admin', false);

        // Same contract as TenantScope: constrain when there is a tenant in
        // context, no-op otherwise. Every caller is a panel page behind
        // ResolveTenant, so in a real request the constraint always applies.
        if (CurrentTenant::isSet()) {
            $query->whereHas('tenants', fn (Builder $q) => $q->where('tenants.id', CurrentTenant::id()));
        }

        return $query;
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn (string $word): string => Str::substr($word, 0, 1))
            ->implode('');
    }

    // ─── Casts ───────────────────────────────────────────────────────────────

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'is_active' => 'boolean',
            'is_super_admin' => 'boolean',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'password_changed_at' => 'datetime',
        ];
    }
}
