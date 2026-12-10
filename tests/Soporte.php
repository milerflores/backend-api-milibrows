<?php

namespace Tests;

use App\Models\AutenticacionDosFactores;
use App\Models\Cliente;
use App\Models\Empleado;
use App\Models\HorarioEmpleado;
use App\Models\Persona;
use App\Models\Rol;
use App\Models\Servicio;
use App\Models\TipoDocumento;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;

trait Soporte
{
    protected function idTipoDni(): int
    {
        return (int) (TipoDocumento::where('codigo', 'DNI')->value('id')
            ?? TipoDocumento::firstOrCreate(['codigo' => 'DNI'], ['nombre' => 'Documento Nacional de Identidad', 'activo' => true])->id);
    }

    protected function activarMfaConfirmado(User $u): void
    {
        AutenticacionDosFactores::updateOrCreate(
            ['id_usuario' => $u->id],
            [
                'secreto' => Crypt::encryptString('JBSWY3DPEHPK3PXP'),
                'fecha_confirmacion' => now(),
                'fecha_generacion_codigos' => now(),
            ]
        );
        $u->unsetRelation('autenticacionDosFactores');
    }

    protected function usuario(string $rol = 'cliente'): User
    {
        $p = Persona::create([
            'id_tipo_documento' => $this->idTipoDni(),
            'numero_documento' => (string) fake()->unique()->numerify('########'),
            'nombre' => fake()->firstName(),
            'apellido_paterno' => fake()->lastName(),
            'apellido_materno' => fake()->lastName(),
            'correo_contacto' => fake()->unique()->safeEmail(),
        ]);
        $u = User::factory()->create(['id_persona' => $p->id]);
        $u->roles()->attach(Rol::where('codigo', $rol)->value('id'));
        if ($rol === 'cliente') {
            Cliente::create(['id_persona' => $p->id]);
        } else {
            Empleado::create(['id_usuario' => $u->id, 'admite_reservas' => $rol === 'estilista']);
        }

        return $u->fresh(['persona.tipoDocumento', 'persona.cliente', 'empleado', 'roles', 'autenticacionDosFactores']);
    }

    protected function escenario(): array
    {
        // El escenario base usa una cita de 3 servicios, como las registradas antes del límite actual.
        config(['milibrows.max_servicios_cita' => 3]);
        $cliente = $this->usuario();
        $estilista = $this->usuario('estilista');
        $e = $estilista->empleado;
        foreach (range(1, 6) as $dia) {
            HorarioEmpleado::create(['id_empleado' => $e->id, 'dia_semana' => $dia, 'hora_inicio' => '10:00', 'hora_fin' => '22:00']);
        }
        $servicios = collect();
        foreach (range(1, 3) as $i) {
            $servicios->push(Servicio::create(['nombre' => 'Servicio '.$i.' '.fake()->unique()->lexify('????'), 'precio' => '30.00', 'duracion_minutos' => 30]));
        }
        $e->servicios()->attach($servicios->pluck('id')->all());
        $inicio = CarbonImmutable::now()->next('Monday')->setTime(12, 0);
        $lineas = [];
        $cursor = $inicio;
        foreach ($servicios as $s) {
            $lineas[] = [
                'id_servicio' => $s->id,
                'id_empleado' => $e->id,
                'hora_inicio' => $cursor->format('H:i'),
            ];
            $cursor = $cursor->addMinutes($s->duracion_minutos);
        }

        return [
            $cliente,
            $estilista,
            $servicios,
            [
                'fecha' => $inicio->format('Y-m-d'),
                'servicios' => $lineas,
            ],
        ];
    }
}
