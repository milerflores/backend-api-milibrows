<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const CREATED_AT = 'fecha_creacion';

    public const UPDATED_AT = 'fecha_actualizacion';

    protected $table = 'usuarios';

    protected $fillable = ['correo', 'contrasena', 'id_persona', 'activo'];

    protected $attributes = ['activo' => true];

    protected $hidden = ['contrasena'];

    public function getAuthPasswordName(): string
    {
        return 'contrasena';
    }

    public function getRememberTokenName(): string
    {
        return '';
    }

    public function setRememberToken($value): void {}

    public function getEmailForPasswordReset(): string
    {
        return $this->correo;
    }

    public function routeNotificationForMail(): string
    {
        return $this->getEmailForVerification();
    }

    public function getEmailForVerification(): string
    {
        return $this->correo;
    }

    public function hasVerifiedEmail(): bool
    {
        return $this->fecha_verificacion_correo !== null;
    }

    public function markEmailAsVerified(): bool
    {
        return $this->forceFill(['fecha_verificacion_correo' => $this->freshTimestamp()])->save();
    }

    protected function casts(): array
    {
        return [
            'fecha_verificacion_correo' => 'datetime',
            'contrasena' => 'hashed',
            'activo' => 'boolean',
        ];
    }

    public function persona()
    {
        return $this->belongsTo(Persona::class, 'id_persona');
    }

    public function empleado()
    {
        return $this->hasOne(Empleado::class, 'id_usuario');
    }

    public function roles()
    {
        return $this->belongsToMany(Rol::class, 'roles_usuario', 'id_usuario', 'id_rol');
    }

    public function autenticacionDosFactores()
    {
        return $this->hasOne(AutenticacionDosFactores::class, 'id_usuario');
    }

    public function codigosRespaldo()
    {
        return $this->hasMany(CodigoRespaldo::class, 'id_usuario');
    }

    public function es(string ...$roles): bool
    {
        return $this->roles->pluck('codigo')->intersect($roles)->isNotEmpty();
    }

    public function idCliente(): ?int
    {
        return $this->persona?->cliente?->id;
    }

    public function tieneSegundoFactorConfirmado(): bool
    {
        $mfa = $this->relationLoaded('autenticacionDosFactores')
            ? $this->autenticacionDosFactores
            : $this->autenticacionDosFactores()->first();

        return $mfa?->fecha_confirmacion !== null;
    }

    public function perfil(): array
    {
        $persona = $this->persona;
        if ($persona && ! $persona->relationLoaded('tipoDocumento')) {
            $persona->load('tipoDocumento');
        }

        return [
            'id' => $this->id,
            'correo' => $this->correo,
            'activo' => $this->activo,
            'roles' => $this->roles->pluck('codigo'),
            'persona' => $persona,
            'id_cliente' => $this->idCliente(),
            'id_empleado' => $this->empleado?->id,
            'segundo_factor_configurado' => $this->tieneSegundoFactorConfirmado(),
            'correo_verificado' => $this->hasVerifiedEmail(),
        ];
    }
}
