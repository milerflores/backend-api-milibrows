<?php

namespace Tests\Feature;

use App\Models\AutenticacionDosFactores;
use App\Models\Cliente;
use App\Models\CodigoRespaldo;
use App\Models\Persona;
use App\Models\Rol;
use App\Models\TipoDocumento;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use PragmaRX\Google2FA\Google2FA;
use Tests\Soporte;
use Tests\TestCase;

class AccesoTest extends TestCase
{
    use RefreshDatabase, Soporte;

    public function test_registro_vincula_ficha_por_tipo_documento_y_token_solo_cliente(): void
    {
        $this->getJson('/api/v1/tipos-documento')->assertOk()->assertJsonCount(3, 'datos');

        $dniId = $this->idTipoDni();
        $p = Persona::create([
            'id_tipo_documento' => $dniId,
            'numero_documento' => '12345678',
            'nombre' => 'Ana',
            'apellido_paterno' => 'García',
        ]);
        $c = Cliente::create(['id_persona' => $p->id]);

        $this->postJson('/api/v1/acceso/registro', [
            'id_tipo_documento' => $dniId,
            'numero_documento' => '12345678',
            'nombre' => 'Ana',
            'apellido_paterno' => 'García',
            'correo' => 'ana@example.test',
            'contrasena' => 'Segura12345',
            'contrasena_confirmacion' => 'Segura12345',
        ])->assertCreated()->assertJsonPath('datos.id_cliente', $c->id);

        // Registro extranjero con Carné de Extranjería.
        $ceId = TipoDocumento::where('codigo', 'CE')->sole()->id;
        $this->postJson('/api/v1/acceso/registro', [
            'id_tipo_documento' => $ceId,
            'numero_documento' => 'CE0012345',
            'nombre' => 'Sofía',
            'apellido_paterno' => 'Lozano',
            'correo' => 'sofia@example.test',
            'contrasena' => 'Segura12345',
            'contrasena_confirmacion' => 'Segura12345',
        ])->assertCreated()->assertJsonPath('datos.persona.numero_documento', 'CE0012345');

        $this->postJson('/api/v1/acceso/token-movil', [
            'correo' => 'ana@example.test',
            'contrasena' => 'Segura12345',
            'nombre_dispositivo' => 'Android',
        ])->assertCreated();

        $u = User::where('correo', 'ana@example.test')->sole();
        $u->roles()->sync([Rol::where('codigo', 'administracion')->value('id')]);
        $this->postJson('/api/v1/acceso/token-movil', [
            'correo' => 'ana@example.test',
            'contrasena' => 'Segura12345',
            'nombre_dispositivo' => 'Android',
        ])->assertForbidden();
    }

    public function test_activacion_confirmacion_y_codigos_respaldo_propios_son_de_un_solo_uso(): void
    {
        $u = User::factory()->create();
        $u->roles()->attach(Rol::where('codigo', 'administracion')->value('id'));

        $this->actingAs($u)->postJson('/api/v1/acceso/segundo-factor/activar', ['contrasena' => 'password'])->assertOk();
        $this->getJson('/api/v1/acceso/segundo-factor/qr')->assertOk()->assertJsonStructure(['datos' => ['svg']]);

        $mfa = AutenticacionDosFactores::findOrFail($u->id);
        $this->assertNull($mfa->fecha_confirmacion);
        $code = (new Google2FA)->getCurrentOtp(Crypt::decryptString($mfa->secreto));

        $codes = $this->postJson('/api/v1/acceso/segundo-factor/confirmar', ['codigo' => $code])
            ->assertOk()
            ->json('datos.codigos_recuperacion');
        $this->assertCount(8, $codes);
        $this->assertSame(8, CodigoRespaldo::where('id_usuario', $u->id)->whereNull('fecha_uso')->count());
        $this->assertNotNull($mfa->fresh()->fecha_confirmacion);
        $this->assertNotNull($mfa->fresh()->fecha_generacion_codigos);

        $this->postJson('/api/v1/acceso/segundo-factor/verificar', ['codigo_recuperacion' => $codes[0]])->assertOk();
        $this->assertSame(1, CodigoRespaldo::where('id_usuario', $u->id)->whereNotNull('fecha_uso')->count());
        $this->postJson('/api/v1/acceso/segundo-factor/verificar', ['codigo_recuperacion' => $codes[0]])->assertUnprocessable();
    }

    public function test_restablecimiento_por_id_usuario_revoca_tokens_controla_intentos_y_conserva_mfa(): void
    {
        Notification::fake();
        $u = User::factory()->create();
        $this->activarMfaConfirmado($u);
        $u->createToken('prueba');
        $token = Password::createToken($u);

        // 4 intentos fallidos incrementan el contador pero conservan el código.
        for ($i = 1; $i <= 4; $i++) {
            $this->postJson('/api/v1/acceso/restablecer-contrasena', [
                'correo' => $u->correo,
                'token' => 'token-equivocado',
                'contrasena' => 'NuevaSegura123',
                'contrasena_confirmacion' => 'NuevaSegura123',
            ])->assertUnprocessable();
            $this->assertSame($i, (int) DB::table('codigos_restablecimiento')->where('id_usuario', $u->id)->value('intentos'));
        }

        // El 5to intento fallido invalida/elimina el código de restablecimiento.
        $this->postJson('/api/v1/acceso/restablecer-contrasena', [
            'correo' => $u->correo,
            'token' => 'token-equivocado',
            'contrasena' => 'NuevaSegura123',
            'contrasena_confirmacion' => 'NuevaSegura123',
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('codigos_restablecimiento', ['id_usuario' => $u->id]);

        // Nuevo token válido (en una ventana nueva del rate limiter) restablece contraseña, revoca tokens y mantiene 2FA.
        $this->travel(2)->minutes();
        $nuevoToken = Password::createToken($u);
        $data = ['correo' => $u->correo, 'token' => $nuevoToken, 'contrasena' => 'NuevaSegura123', 'contrasena_confirmacion' => 'NuevaSegura123'];
        $this->postJson('/api/v1/acceso/restablecer-contrasena', $data)->assertOk();
        $this->assertTrue(Hash::check('NuevaSegura123', $u->fresh()->contrasena));
        $this->assertTrue($u->fresh()->tieneSegundoFactorConfirmado());
        $this->assertSame(0, $u->tokens()->count());
        $this->postJson('/api/v1/acceso/restablecer-contrasena', $data)->assertUnprocessable();
    }

    public function test_enlace_de_recuperacion_lleva_al_personal_al_panel_y_al_cliente_al_portal(): void
    {
        config(['milibrows.frontend_url' => 'https://portal.test', 'milibrows.panel_url' => 'https://panel.test/']);
        Notification::fake();

        $casos = [
            'cliente' => 'https://portal.test/restablecer-contrasena?',
            'recepcion' => 'https://panel.test/restablecer-contrasena?',
            'estilista' => 'https://panel.test/restablecer-contrasena?',
            'administracion' => 'https://panel.test/restablecer-contrasena?',
        ];
        foreach ($casos as $rol => $esperado) {
            $u = $this->usuario($rol);
            $this->postJson('/api/v1/acceso/solicitar-restablecimiento', ['correo' => $u->correo])->assertOk();
            Notification::assertSentTo($u, ResetPassword::class, function ($aviso) use ($u, $esperado) {
                $this->assertStringStartsWith($esperado, $aviso->toMail($u)->actionUrl);

                return true;
            });
        }
    }

    public function test_enlace_de_recuperacion_conserva_hash_caducidad_y_limite_de_envios(): void
    {
        Notification::fake();
        $u = User::factory()->create();
        $this->postJson('/api/v1/acceso/solicitar-restablecimiento', ['correo' => $u->correo])->assertOk();
        Notification::assertSentTo($u, ResetPassword::class, function ($aviso) use ($u) {
            $registro = DB::table('codigos_restablecimiento')->where('id_usuario', $u->id)->first();
            $this->assertNotNull($registro);
            $this->assertTrue(Hash::check($aviso->token, $registro->codigo_hash));
            $this->assertSame(0, (int) $registro->intentos);
            $this->assertSame($u->correo, $u->routeNotificationFor('mail', $aviso));
            $this->assertStringContainsString(http_build_query(['token' => $aviso->token, 'correo' => $u->correo]), $aviso->toMail($u)->actionUrl);
            $this->assertTrue(Password::tokenExists($u, $aviso->token));

            DB::table('codigos_restablecimiento')->where('id_usuario', $u->id)->update(['fecha_creacion' => now()->subMinutes(61)]);
            $this->assertFalse(Password::tokenExists($u, $aviso->token));
            DB::table('codigos_restablecimiento')->where('id_usuario', $u->id)->update(['fecha_creacion' => now()]);

            return true;
        });
        $this->postJson('/api/v1/acceso/solicitar-restablecimiento', ['correo' => $u->correo])->assertOk();
        Notification::assertSentToTimes($u, ResetPassword::class, 1);
        DB::table('codigos_restablecimiento')->update(['fecha_creacion' => now()->subMinutes(61)]);
        $this->artisan('auth:clear-resets')->assertSuccessful();
        $this->assertDatabaseCount('codigos_restablecimiento', 0);
    }

    public function test_registro_envia_verificacion_y_bloquea_reservas_hasta_verificar_el_correo(): void
    {
        Notification::fake();
        $this->postJson('/api/v1/acceso/registro', [
            'id_tipo_documento' => $this->idTipoDni(),
            'numero_documento' => '44556677',
            'nombre' => 'Rosa',
            'apellido_paterno' => 'Quispe',
            'correo' => 'rosa@example.test',
            'contrasena' => 'Segura12345',
            'contrasena_confirmacion' => 'Segura12345',
        ])->assertCreated()->assertJsonPath('datos.correo_verificado', false);
        $u = User::where('correo', 'rosa@example.test')->sole();
        Notification::assertSentToTimes($u, VerifyEmail::class, 1);

        [, , , $reserva] = $this->escenario();
        $this->actingAs($u)->postJson('/api/v1/citas', $reserva)
            ->assertForbidden()
            ->assertJsonPath('mensaje', 'Verifica tu correo para poder reservar. Revisa tu bandeja de entrada o solicita un nuevo enlace.');

        // Reenvío limitado a un enlace por minuto.
        $this->postJson('/api/v1/acceso/reenviar-verificacion')->assertOk();
        $this->postJson('/api/v1/acceso/reenviar-verificacion')->assertStatus(429);
        Notification::assertSentToTimes($u, VerifyEmail::class, 2);

        // El enlace apunta a la API y caduca; uno alterado no verifica la cuenta.
        $url = call_user_func(VerifyEmail::$createUrlCallback, $u);
        $this->assertStringStartsWith(rtrim(config('app.url'), '/').'/api/v1/acceso/verificar-correo/'.$u->id.'/', $url);
        $this->get($url.'0')->assertOk()->assertSee('Enlace inválido o vencido');
        $this->assertFalse($u->fresh()->hasVerifiedEmail());

        $this->get($url)->assertOk()->assertSee('¡Correo verificado!', false);
        $this->assertTrue($u->fresh()->hasVerifiedEmail());
        // actingAs conserva el modelo en memoria; en producción cada petición lo lee de la base.
        $this->actingAs($u->fresh());
        $this->getJson('/api/v1/mi-perfil')->assertOk()->assertJsonPath('datos.correo_verificado', true);
        $this->postJson('/api/v1/acceso/reenviar-verificacion')->assertOk()->assertJsonPath('mensaje', 'Tu correo ya está verificado.');
        $this->postJson('/api/v1/citas', $reserva)->assertCreated();

        $this->travel(config('milibrows.verificacion_horas') + 1)->hours();
        $this->get($url)->assertOk()->assertSee('Enlace inválido o vencido');
    }
}
