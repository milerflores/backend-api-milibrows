<?php

namespace App\Support;

use App\Models\TipoDocumento;
use Illuminate\Validation\ValidationException;

final class Documento
{
    public static function validarFormato(TipoDocumento $tipo, string $numero, string $campo = 'numero_documento'): string
    {
        $limpio = trim($numero);
        $codigo = mb_strtoupper($tipo->codigo);

        $valido = match ($codigo) {
            'DNI' => preg_match('/^\d{8}$/', $limpio) === 1,
            'CE' => preg_match('/^[A-Za-z0-9]{6,20}$/', $limpio) === 1,
            'PAS' => preg_match('/^[A-Za-z0-9-]{6,20}$/', $limpio) === 1,
            default => preg_match('/^[A-Za-z0-9-]{4,20}$/', $limpio) === 1,
        };

        if (! $valido) {
            $mensaje = match ($codigo) {
                'DNI' => 'El DNI debe tener exactamente 8 dígitos numéricos.',
                'CE' => 'El Carné de Extranjería debe tener entre 6 y 20 caracteres alfanuméricos.',
                'PAS' => 'El Pasaporte debe tener entre 6 y 20 caracteres alfanuméricos.',
                default => 'Formato de número de documento inválido.',
            };

            throw ValidationException::withMessages([$campo => [$mensaje]]);
        }

        return $codigo === 'DNI' ? $limpio : mb_strtoupper($limpio);
    }

    public static function resolverTipo(?int $idTipo): TipoDocumento
    {
        $tipo = $idTipo
            ? TipoDocumento::where('id', $idTipo)->where('activo', true)->first()
            : TipoDocumento::where('codigo', 'DNI')->where('activo', true)->first();

        if (! $tipo) {
            throw ValidationException::withMessages(['id_tipo_documento' => ['Seleccione un tipo de documento válido y activo.']]);
        }

        return $tipo;
    }
}
