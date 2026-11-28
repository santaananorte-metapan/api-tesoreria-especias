<?php

namespace App\Models;

use App\Notifications\RestablecerContrasena;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

// Persona que entra al sistema. Lo que puede hacer lo dan su rol y sus permisos (guard "api");
// quien usa el sistema (permiso sistema.usar) trabaja en todos los distritos.
class Administrador extends Authenticatable
{
    use HasApiTokens, HasRoles, Notifiable;

    protected $table = 'administradores';

    protected $guard_name = 'api';

    protected $fillable = ['nombre', 'usuario', 'email', 'password', 'estado', 'ultimo_acceso'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'estado' => 'boolean',
            'ultimo_acceso' => 'datetime',
        ];
    }

    public function distritos(): BelongsToMany
    {
        return $this->belongsToMany(Distrito::class, 'administrador_distrito');
    }

    // correo de recuperación de contraseña con el enlace a la SPA
    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new RestablecerContrasena($token));
    }

    public function esAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    // ids de los distritos que puede ver; null = todos
    public function distritosPermitidos(): ?array
    {
        if ($this->can('sistema.usar')) return null;
        return $this->distritos()->pluck('distritos.id')->all();
    }

    public function veDistrito(int $distritoId): bool
    {
        $ids = $this->distritosPermitidos();
        return $ids === null || in_array($distritoId, $ids, true);
    }

    // puede registrar en el distrito: activo, con el permiso de la acción y con el distrito asignado
    public function puedeEditarDistrito(int $distritoId, string $permiso): bool
    {
        return $this->estado !== false && $this->can($permiso) && $this->veDistrito($distritoId);
    }
}
