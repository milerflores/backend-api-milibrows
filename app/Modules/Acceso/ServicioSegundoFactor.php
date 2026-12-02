<?php

namespace App\Modules\Acceso;

use App\Models\AutenticacionDosFactores;
use App\Models\CodigoRespaldo;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class ServicioSegundoFactor
{
    public function __construct(private Google2FA $totp) {}

    public function activar(User $usuario): AutenticacionDosFactores
    {
        $secreto = $this->totp->generateSecretKey();

        return AutenticacionDosFactores::updateOrCreate(
            ['id_usuario' => $usuario->id],
            [
                'secreto' => Crypt::encryptString($secreto),
                'fecha_confirmacion' => null,
                'fecha_generacion_codigos' => null,
            ]
        );
    }

    public function qrSvg(User $usuario): string
    {
        $mfa = $usuario->autenticacionDosFactores;
        abort_unless($mfa, 409, 'Primero active el segundo factor.');
        abort_if($mfa->fecha_confirmacion !== null, 409, 'El segundo factor ya está confirmado.');

        $secreto = Crypt::decryptString($mfa->secreto);
        $url = $this->totp->getQRCodeUrl(
            (string) config('app.name', 'MiliBrows Studio'),
            $usuario->correo,
            $secreto
        );

        $writer = new Writer(new ImageRenderer(new RendererStyle(192, 0), new SvgImageBackEnd));

        return trim($writer->writeString($url));
    }

    public function confirmar(User $usuario, string $codigo): array
    {
        $mfa = AutenticacionDosFactores::lockForUpdate()->find($usuario->id);
        abort_unless($mfa, 409, 'Primero active el segundo factor.');
        abort_if($mfa->fecha_confirmacion !== null, 409, 'El segundo factor ya está confirmado.');

        $secreto = Crypt::decryptString($mfa->secreto);
        abort_unless($this->verificarTotp($usuario->id, $secreto, $codigo), 422, 'El código de verificación es inválido.');

        $ahora = now();
        $mfa->update([
            'fecha_confirmacion' => $ahora,
        ]);

        return $this->generarCodigosRespaldo($usuario, $mfa);
    }

    public function regenerarCodigos(User $usuario): array
    {
        $mfa = AutenticacionDosFactores::lockForUpdate()->find($usuario->id);
        abort_unless($mfa && $mfa->fecha_confirmacion !== null, 409, 'Configure el segundo factor primero.');

        return $this->generarCodigosRespaldo($usuario, $mfa);
    }

    private function generarCodigosRespaldo(User $usuario, AutenticacionDosFactores $mfa): array
    {
        $mfa->update(['fecha_generacion_codigos' => now()]);
        CodigoRespaldo::where('id_usuario', $usuario->id)->delete();
        $codigos = [];
        for ($i = 0; $i < 8; $i++) {
            $plano = Str::upper(Str::random(5)).'-'.Str::upper(Str::random(5));
            $codigos[] = $plano;
            CodigoRespaldo::create([
                'id_usuario' => $usuario->id,
                'codigo_hash' => Hash::make($plano),
                'fecha_uso' => null,
            ]);
        }

        return $codigos;
    }

    public function verificar(User $usuario, ?string $codigo, ?string $codigoRecuperacion): void
    {
        $mfa = AutenticacionDosFactores::lockForUpdate()->find($usuario->id);
        abort_unless($mfa && $mfa->fecha_confirmacion !== null, 409, 'Configure el segundo factor primero.');

        if ($codigoRecuperacion !== null && trim($codigoRecuperacion) !== '') {
            $plano = trim($codigoRecuperacion);
            $disponibles = CodigoRespaldo::where('id_usuario', $usuario->id)
                ->whereNull('fecha_uso')
                ->lockForUpdate()
                ->get();

            $encontrado = $disponibles->first(fn (CodigoRespaldo $c) => Hash::check($plano, $c->codigo_hash));
            abort_unless($encontrado, 422, 'Código de recuperación inválido o ya utilizado.');
            $encontrado->update(['fecha_uso' => now()]);

            return;
        }

        $secreto = Crypt::decryptString($mfa->secreto);
        abort_unless($codigo !== null && $this->verificarTotp($usuario->id, $secreto, $codigo), 422, 'Código inválido o ya utilizado.');
    }

    private function verificarTotp(int $idUsuario, string $secreto, string $codigo): bool
    {
        $clave = "milibrows:mfa:used:{$idUsuario}:{$codigo}";
        if (Cache::has($clave)) {
            return false;
        }
        $valido = (bool) $this->totp->verifyKey($secreto, $codigo);
        if ($valido) {
            Cache::put($clave, true, now()->addSeconds(90));
        }

        return $valido;
    }
}
