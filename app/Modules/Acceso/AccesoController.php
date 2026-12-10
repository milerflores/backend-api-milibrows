<?php

namespace App\Modules\Acceso;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Persona;
use App\Models\Rol;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Support\Documento;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

use function Illuminate\Support\defer;

class AccesoController extends Controller
{
    public function tiposDocumento()
    {
        return ['datos' => TipoDocumento::where('activo', true)->orderBy('id')->get()];
    }

    public function registro(Request $r)
    {
        $d = $r->validate([
            'id_tipo_documento' => 'required|integer|exists:tipos_documento,id',
            'numero_documento' => 'required|string|max:20',
            'nombre' => 'required|string|max:100',
            'apellido_paterno' => 'required|string|max:100',
            'apellido_materno' => 'nullable|string|max:100',
            'correo' => 'required|email|max:255|unique:usuarios,correo',
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^(?=(?:.*\d){7,})[0-9+\-\s()]{7,30}$/'],
            'contrasena' => ['required', 'confirmed:contrasena_confirmacion', PasswordRule::min(10)->mixedCase()->numbers()],
        ]);
        $tipo = Documento::resolverTipo((int) $d['id_tipo_documento']);
        $numero = Documento::validarFormato($tipo, $d['numero_documento']);

        $u = DB::transaction(function () use ($d, $tipo, $numero) {
            $p = Persona::where('id_tipo_documento', $tipo->id)
                ->where('numero_documento', $numero)
                ->lockForUpdate()
                ->first();
            abort_if($p && ($p->usuario || ! $p->cliente), 409, 'El documento ya está vinculado a otra cuenta.');
            $p ??= Persona::create([
                'id_tipo_documento' => $tipo->id,
                'numero_documento' => $numero,
                'nombre' => $d['nombre'],
                'apellido_paterno' => $d['apellido_paterno'],
                'apellido_materno' => $d['apellido_materno'] ?? null,
                'telefono' => $d['telefono'] ?? null,
                'correo_contacto' => mb_strtolower($d['correo']),
            ]);
            Cliente::firstOrCreate(['id_persona' => $p->id]);
            $u = User::create([
                'correo' => mb_strtolower($d['correo']),
                'contrasena' => $d['contrasena'],
                'id_persona' => $p->id,
            ]);
            $u->roles()->attach(Rol::where('codigo', 'cliente')->value('id'));

            return $u->load(['persona.tipoDocumento', 'persona.cliente', 'roles', 'empleado', 'autenticacionDosFactores']);
        }, 3);

        // Se envía al terminar la respuesta para no hacer esperar al cliente por el servidor SMTP.
        defer(fn () => $this->enviarVerificacion($u));

        return response()->json(['datos' => $u->perfil()], 201);
    }

    public function verificarCorreo(Request $r, int $id, string $hash)
    {
        $u = User::find($id);
        $valido = $r->hasValidRelativeSignature()
            && $u
            && hash_equals(sha1($u->getEmailForVerification()), $hash);

        if (! $valido) {
            return response()->view('verificacion-correo', [
                'exito' => false,
                'titulo' => 'Enlace inválido o vencido',
                'mensaje' => 'Inicia sesión en el portal de reservas y solicita un nuevo enlace de verificación.',
            ]);
        }
        if (! $u->hasVerifiedEmail()) {
            $u->markEmailAsVerified();
        }

        return response()->view('verificacion-correo', [
            'exito' => true,
            'titulo' => '¡Correo verificado!',
            'mensaje' => 'Tu cuenta está lista. Ya puedes reservar tus citas desde el portal o la app.',
        ]);
    }

    public function reenviarVerificacion(Request $r)
    {
        $u = $r->user();
        abort_unless($u->es('cliente'), 403);
        if ($u->hasVerifiedEmail()) {
            return ['mensaje' => 'Tu correo ya está verificado.'];
        }
        $clave = 'verificacion-correo:'.$u->id;
        // Un enlace por minuto como máximo.
        abort_if(RateLimiter::tooManyAttempts($clave, 1), 429);
        RateLimiter::hit($clave, 60);
        defer(fn () => $this->enviarVerificacion($u));

        return ['mensaje' => 'Te enviamos un nuevo enlace a '.$u->correo.'. Revisa tu bandeja de entrada y la carpeta de spam.'];
    }

    private function enviarVerificacion(User $u): void
    {
        try {
            $u->sendEmailVerificationNotification();
        } catch (\Throwable $error) {
            // Un fallo del servidor de correo no debe impedir el registro; el cliente puede reenviarlo.
            report($error);
        }
    }

    private function credenciales(Request $r): User
    {
        $d = $r->validate(['correo' => 'required|email', 'contrasena' => 'required|string']);
        $u = User::with(['persona.tipoDocumento', 'persona.cliente', 'roles', 'empleado', 'autenticacionDosFactores'])
            ->where('correo', mb_strtolower($d['correo']))
            ->first();
        if (! $u || ! Hash::check($d['contrasena'], $u->contrasena) || ! $u->activo || ($u->empleado && ! $u->empleado->activo)) {
            throw ValidationException::withMessages(['correo' => ['Credenciales inválidas o cuenta inactiva.']]);
        }

        return $u;
    }

    public function iniciar(Request $r)
    {
        $u = $this->credenciales($r);
        Auth::guard('web')->login($u);
        $r->session()->regenerate();
        $r->session()->forget('mfa_usuario');

        return [
            'datos' => $u->perfil(),
            'requiere_segundo_factor' => $u->es('administracion') || $u->tieneSegundoFactorConfirmado(),
        ];
    }

    public function cerrar(Request $r)
    {
        Auth::guard('web')->logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->noContent();
    }

    public function token(Request $r)
    {
        $r->validate(['nombre_dispositivo' => 'required|string|max:100']);
        $u = $this->credenciales($r);
        abort_unless($u->es('cliente') && ! $u->empleado && $u->roles->count() === 1, 403, 'Solo clientes pueden usar tokens móviles.');

        return response()->json(['datos' => [
            'token' => $u->createToken($r->nombre_dispositivo, ['cliente:movil'], now()->addDays(config('milibrows.token_dias')))->plainTextToken,
            'tipo' => 'Bearer',
            'perfil' => $u->perfil(),
        ]], 201);
    }

    public function revocar(Request $r)
    {
        $token = $r->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 422, 'Se requiere un token móvil.');
        $token->delete();

        return response()->noContent();
    }

    public function solicitar(Request $r)
    {
        $r->validate(['correo' => 'required|email']);
        try {
            Password::sendResetLink(['correo' => mb_strtolower($r->correo), 'activo' => true]);
        } catch (\Throwable $error) {
            // Un fallo del servidor de correo no debe revelar si la cuenta existe; queda en el log.
            report($error);
        }

        return ['mensaje' => 'Si el correo está registrado y activo, recibirá un enlace temporal.'];
    }

    public function restablecer(Request $r)
    {
        $d = $r->validate([
            'correo' => 'required|email',
            'token' => 'required|string',
            'contrasena' => ['required', 'confirmed:contrasena_confirmacion', PasswordRule::min(10)->mixedCase()->numbers()],
        ]);
        $correo = mb_strtolower($d['correo']);
        $usuario = User::where('correo', $correo)->where('activo', true)->first();

        $status = DB::transaction(function () use ($d, $r, $correo, $usuario) {
            if ($usuario) {
                DB::table('codigos_restablecimiento')->where('id_usuario', $usuario->id)->lockForUpdate()->first();
            }

            return Password::reset([
                'correo' => $correo,
                'token' => $d['token'],
                'password' => $d['contrasena'],
                'password_confirmation' => $r->contrasena_confirmacion,
                'activo' => true,
            ], function (User $u, string $password) {
                DB::transaction(function () use ($u, $password) {
                    $actual = User::lockForUpdate()->findOrFail($u->id);
                    abort_unless($actual->activo && $actual->correo === $u->correo, 422, 'La cuenta cambió; solicite un enlace nuevo.');
                    $actual->forceFill(['contrasena' => $password])->save();
                    DB::table('sessions')->where('user_id', $actual->id)->delete();
                    $actual->tokens()->delete();
                });
                event(new PasswordReset($u));
            });
        }, 3);

        if ($status !== Password::PasswordReset) {
            if ($usuario) {
                $repo = Password::broker()->getRepository();
                if ($repo instanceof RepositorioRestablecimiento) {
                    $repo->registrarIntentoFallido($usuario->id);
                }
            }
            throw ValidationException::withMessages(['token' => ['El enlace es inválido o ha expirado.']]);
        }

        return ['mensaje' => 'Contraseña restablecida. Inicie sesión nuevamente.'];
    }

    public function activar(Request $r, ServicioSegundoFactor $mfa)
    {
        $r->validate(['contrasena' => 'required|string']);
        abort_unless(Hash::check($r->contrasena, $r->user()->contrasena), 422, 'Contraseña inválida.');
        DB::transaction(function () use ($r, $mfa) {
            $u = User::with('autenticacionDosFactores')->lockForUpdate()->findOrFail($r->user()->id);
            abort_if($u->tieneSegundoFactorConfirmado(), 409, 'El segundo factor ya está configurado.');
            $mfa->activar($u);
        });

        return ['mensaje' => 'Escanee el QR y confirme un código TOTP.'];
    }

    public function qr(Request $r, ServicioSegundoFactor $mfa)
    {
        $u = $r->user()->load('autenticacionDosFactores');

        return response()->json(['datos' => ['svg' => $mfa->qrSvg($u)]], 200, ['Cache-Control' => 'no-store']);
    }

    public function confirmar(Request $r, ServicioSegundoFactor $mfa)
    {
        $r->validate(['codigo' => 'required|string|digits:6']);
        $codes = DB::transaction(function () use ($r, $mfa) {
            $u = User::lockForUpdate()->findOrFail($r->user()->id);

            return $mfa->confirmar($u, $r->codigo);
        });
        $r->session()->regenerate();
        $r->session()->put('mfa_usuario', $r->user()->id);

        return response()->json(['datos' => ['codigos_recuperacion' => $codes]], 200, ['Cache-Control' => 'no-store']);
    }

    public function verificar(Request $r, ServicioSegundoFactor $mfa)
    {
        $r->validate([
            'codigo' => 'required_without:codigo_recuperacion|nullable|digits:6',
            'codigo_recuperacion' => 'required_without:codigo|nullable|string|max:100',
        ]);
        DB::transaction(function () use ($r, $mfa) {
            $u = User::lockForUpdate()->findOrFail($r->user()->id);
            $mfa->verificar($u, $r->codigo, $r->codigo_recuperacion);
        });
        $r->session()->regenerate();
        $r->session()->put('mfa_usuario', $r->user()->id);

        return ['mensaje' => 'Segundo factor verificado.'];
    }

    public function regenerarCodigos(Request $r, ServicioSegundoFactor $mfa)
    {
        $r->validate(['contrasena' => 'required|string']);
        abort_unless(Hash::check($r->contrasena, $r->user()->contrasena), 422, 'Contraseña inválida.');
        $codes = DB::transaction(function () use ($r, $mfa) {
            $u = User::lockForUpdate()->findOrFail($r->user()->id);

            return $mfa->regenerarCodigos($u);
        });

        return response()->json(['datos' => ['codigos_recuperacion' => $codes]], 200, ['Cache-Control' => 'no-store']);
    }

    public function cambiarContrasena(Request $r)
    {
        $d = $r->validate([
            'contrasena_actual' => 'required|string',
            'contrasena' => ['required', 'confirmed:contrasena_confirmacion', PasswordRule::min(10)->mixedCase()->numbers()],
        ]);
        $usuario = $r->user();
        if (! Hash::check($d['contrasena_actual'], $usuario->contrasena)) {
            throw ValidationException::withMessages(['contrasena_actual' => ['La contraseña actual es incorrecta.']]);
        }
        if (Hash::check($d['contrasena'], $usuario->contrasena)) {
            throw ValidationException::withMessages(['contrasena' => ['La nueva contraseña debe ser distinta a la actual.']]);
        }

        $tokenActualId = $usuario->currentAccessToken() instanceof PersonalAccessToken
            ? $usuario->currentAccessToken()->id
            : null;
        $sesionActualId = $r->hasSession() ? $r->session()->getId() : null;

        DB::transaction(function () use ($usuario, $d, $tokenActualId, $sesionActualId) {
            $actual = User::lockForUpdate()->findOrFail($usuario->id);
            $actual->forceFill(['contrasena' => $d['contrasena']])->save();

            $sessions = DB::table('sessions')->where('user_id', $actual->id);
            if ($sesionActualId !== null) {
                $sessions->where('id', '!=', $sesionActualId);
            }
            $sessions->delete();

            $tokens = $actual->tokens();
            if ($tokenActualId !== null) {
                $tokens->where('id', '!=', $tokenActualId);
            }
            $tokens->delete();
        }, 3);

        if ($r->hasSession()) {
            $r->session()->regenerate();
        }

        return ['mensaje' => 'Contraseña actualizada correctamente.'];
    }
}
