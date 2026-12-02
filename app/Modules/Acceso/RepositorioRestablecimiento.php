<?php

namespace App\Modules\Acceso;

use Illuminate\Auth\Passwords\DatabaseTokenRepository;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Carbon;

class RepositorioRestablecimiento extends DatabaseTokenRepository
{
    public const MAX_INTENTOS = 5;

    public function create(CanResetPassword $user)
    {
        $this->deleteExisting($user);
        $token = $this->createNewToken();

        $this->getTable()->insert([
            'id_usuario' => $user->getKey(),
            'codigo_hash' => $this->hasher->make($token),
            'intentos' => 0,
            'fecha_creacion' => new Carbon,
        ]);

        return $token;
    }

    protected function deleteExisting(CanResetPassword $user)
    {
        return $this->getTable()->where('id_usuario', $user->getKey())->delete();
    }

    public function exists(CanResetPassword $user, #[\SensitiveParameter] $token)
    {
        $registro = $this->getTable()->where('id_usuario', $user->getKey())->first();

        return $registro
            && (int) $registro->intentos < self::MAX_INTENTOS
            && ! $this->tokenExpired($registro->fecha_creacion)
            && $this->hasher->check($token, $registro->codigo_hash);
    }

    public function registrarIntentoFallido(int $idUsuario): void
    {
        $registro = $this->getTable()->where('id_usuario', $idUsuario)->first();
        if (! $registro) {
            return;
        }
        $nuevos = (int) $registro->intentos + 1;
        if ($nuevos >= self::MAX_INTENTOS) {
            $this->getTable()->where('id_usuario', $idUsuario)->delete();

            return;
        }
        $this->getTable()->where('id_usuario', $idUsuario)->update(['intentos' => $nuevos]);
    }

    public function recentlyCreatedToken(CanResetPassword $user)
    {
        $registro = $this->getTable()->where('id_usuario', $user->getKey())->first();

        return $registro && $this->tokenRecentlyCreated($registro->fecha_creacion);
    }

    public function deleteExpired()
    {
        $this->getTable()->where('fecha_creacion', '<', Carbon::now()->subSeconds($this->expires))->delete();
    }
}
