<?php

namespace App\Console\Commands;

use App\Models\Empleado;
use App\Models\Persona;
use App\Models\Rol;
use App\Models\TipoDocumento;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class CrearAdministrador extends Command
{
    protected $signature = 'milibrows:crear-admin {correo} {numero_documento} {nombre} {apellido_paterno} {apellido_materno?} {--tipo-documento=DNI}';

    protected $description = 'Crear una cuenta administrativa inicial sin contraseñas en el código';

    public function handle(): int
    {
        $tipo = TipoDocumento::where('codigo', mb_strtoupper((string) $this->option('tipo-documento')))
            ->where('activo', true)
            ->first();
        if (! $tipo) {
            $this->error('Tipo de documento inválido o inactivo.');

            return self::FAILURE;
        }

        $clave = $this->secret('Contraseña inicial (10 caracteres, mayúsculas, minúsculas y números)');
        $v = Validator::make([
            'correo' => $this->argument('correo'),
            'numero_documento' => $this->argument('numero_documento'),
            'nombre' => $this->argument('nombre'),
            'apellido_paterno' => $this->argument('apellido_paterno'),
            'apellido_materno' => $this->argument('apellido_materno'),
            'clave' => $clave,
        ], [
            'correo' => 'required|email|max:255|unique:usuarios,correo',
            'numero_documento' => [
                'required',
                'string',
                'max:20',
                Rule::unique('personas', 'numero_documento')->where('id_tipo_documento', $tipo->id),
            ],
            'nombre' => 'required|string|max:100',
            'apellido_paterno' => 'required|string|max:100',
            'apellido_materno' => 'nullable|string|max:100',
            'clave' => ['required', Password::min(10)->mixedCase()->numbers()],
        ]);
        if ($v->fails()) {
            $this->error('Datos inválidos; revise correo, documento, nombres y requisitos de contraseña.');

            return self::FAILURE;
        }
        DB::transaction(function () use ($clave, $tipo) {
            $p = Persona::create([
                'id_tipo_documento' => $tipo->id,
                'numero_documento' => trim((string) $this->argument('numero_documento')),
                'nombre' => $this->argument('nombre'),
                'apellido_paterno' => $this->argument('apellido_paterno'),
                'apellido_materno' => $this->argument('apellido_materno'),
                'correo_contacto' => mb_strtolower($this->argument('correo')),
            ]);
            $u = User::create([
                'id_persona' => $p->id,
                'correo' => mb_strtolower($this->argument('correo')),
                'contrasena' => $clave,
            ]);
            $u->roles()->attach(Rol::where('codigo', 'administracion')->value('id'));
            Empleado::create(['id_usuario' => $u->id, 'admite_reservas' => false]);
        });
        $this->info('Cuenta creada. Inicie sesión y configure MFA para acceder al panel.');

        return self::SUCCESS;
    }
}
