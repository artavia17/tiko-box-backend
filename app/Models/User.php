<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'first_name',
    'last_name',
    'second_last_name',
    'identification_type',
    'identification',
    'phone',
    'locker_code',
    'name',
    'email',
    'avatar_path',
    'password',
    'role',
    'collects_payments',
])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'collects_payments' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Nombre completo tal y como debe aparecer en el casillero.
     */
    public function fullName(): string
    {
        return trim(implode(' ', array_filter([
            $this->first_name,
            $this->last_name,
            $this->second_last_name,
        ])));
    }

    /** Personal del almacén y administradores. */
    public function isStaff(): bool
    {
        return in_array($this->role, ['empleado', 'admin'], true);
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    /**
     * ¿La sesión actual es un administrador mirando con los ojos de este
     * cliente?
     *
     * Se lee la lista cruda de habilidades y no `tokenCan`, porque el token
     * de un cliente normal lleva el comodín `*` y `tokenCan` le diría que sí
     * a cualquier habilidad, suplantación incluida.
     */
    public function isImpersonated(): bool
    {
        $token = $this->currentAccessToken();

        return $token !== null
            && in_array('impersonated', (array) ($token->abilities ?? []), true);
    }

    /** @return HasMany<ShippingAddress, $this> */
    public function shippingAddresses(): HasMany
    {
        return $this->hasMany(ShippingAddress::class);
    }

    /** @return HasMany<AuthorizedPerson, $this> */
    public function authorizedPersons(): HasMany
    {
        return $this->hasMany(AuthorizedPerson::class);
    }

    /** @return HasMany<Prealert, $this> */
    public function prealerts(): HasMany
    {
        return $this->hasMany(Prealert::class);
    }

    /**
     * Cliente es quien tiene casillero, sin importar sus permisos: el dueño
     * del negocio también compra y recibe paquetes.
     *
     * @param  Builder<User>  $query
     */
    public function scopeCustomers($query): void
    {
        $query->whereNotNull('locker_code');
    }

    /** Quienes gobiernan el panel: a ellos van los avisos internos. */
    public function scopeAdmins($query): void
    {
        $query->where('role', 'admin');
    }

    /** ¿Tiene casillero para recibir paquetes? */
    public function isCustomer(): bool
    {
        return $this->locker_code !== null;
    }

    /** @return HasMany<Package, $this> */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }

    /** @return HasOne<ShippingAddress, $this> */
    public function defaultShippingAddress(): HasOne
    {
        return $this->hasOne(ShippingAddress::class)->where('is_default', true);
    }
}
