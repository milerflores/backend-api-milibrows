<?php

namespace App\Modules\Clientes;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Cobro;
use App\Models\Persona;
use App\Models\ServicioCita;
use App\Modules\Fidelizacion\FidelizacionService;
use App\Support\Api;
use App\Support\Documento;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ClientesController extends Controller
{
    public function perfil(Request $r)
    {
        return ['datos' => $r->user()->load(['persona.tipoDocumento', 'persona.cliente', 'roles', 'empleado', 'autenticacionDosFactores'])->perfil()];
    }

    public function actualizarPerfil(Request $r)
    {
        $d = $r->validate([
            'nombre' => 'sometimes|required|string|max:100',
            'apellido_paterno' => 'sometimes|required|string|max:100',
            'apellido_materno' => 'sometimes|nullable|string|max:100',
            'telefono' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^(?=(?:.*\d){7,})[0-9+\-\s()]{7,30}$/'],
            'correo_contacto' => 'sometimes|nullable|email|max:255',
        ]);
        $p = $r->user()->persona;
        if ($d) {
            $p->update($d);
        }

        return ['datos' => $r->user()->fresh(['persona.tipoDocumento', 'persona.cliente', 'roles', 'empleado', 'autenticacionDosFactores'])->perfil()];
    }

    public function listar(Request $r)
    {
        $r->validate([
            'buscar' => 'sometimes|string|max:100',
        ]);
        $q = Cliente::with(['persona.tipoDocumento', 'persona.usuario:id,id_persona,correo,activo'])
            ->when($r->filled('buscar'), function ($q) use ($r) {
                $termino = trim((string) $r->buscar);
                $q->whereHas('persona', fn ($q) => $q
                    ->where('numero_documento', $termino)
                    ->orWhereRaw("CONCAT_WS(' ', nombre, apellido_paterno, apellido_materno) LIKE ?", ['%'.$termino.'%']));
            })
            ->orderBy('id');

        return Api::pagina($q);
    }

    public function crear(Request $r)
    {
        $d = $r->validate([
            'id_tipo_documento' => 'required|integer|exists:tipos_documento,id',
            'numero_documento' => 'required|string|max:20',
            'nombre' => 'required|string|max:100',
            'apellido_paterno' => 'required|string|max:100',
            'apellido_materno' => 'nullable|string|max:100',
            'telefono' => ['nullable', 'string', 'max:30', 'regex:/^(?=(?:.*\d){7,})[0-9+\-\s()]{7,30}$/'],
            'correo_contacto' => 'nullable|email|max:255',
        ]);
        $tipo = Documento::resolverTipo((int) $d['id_tipo_documento']);
        $numero = Documento::validarFormato($tipo, $d['numero_documento']);
        $r->validate([
            'numero_documento' => [Rule::unique('personas', 'numero_documento')->where('id_tipo_documento', $tipo->id)],
        ]);

        $c = DB::transaction(function () use ($d, $tipo, $numero) {
            $p = Persona::create([
                'id_tipo_documento' => $tipo->id,
                'numero_documento' => $numero,
                'nombre' => $d['nombre'],
                'apellido_paterno' => $d['apellido_paterno'],
                'apellido_materno' => $d['apellido_materno'] ?? null,
                'telefono' => $d['telefono'] ?? null,
                'correo_contacto' => $d['correo_contacto'] ?? null,
            ]);

            return Cliente::create(['id_persona' => $p->id]);
        });

        return response()->json(['datos' => $c->load('persona.tipoDocumento')], 201);
    }

    public function detalle(int $id)
    {
        return ['datos' => Cliente::with(['persona.tipoDocumento', 'persona.usuario:id,id_persona,correo,activo'])->findOrFail($id)];
    }

    public function actualizar(Request $r, int $id)
    {
        $c = Cliente::with('persona')->findOrFail($id);
        $d = $r->validate([
            'id_tipo_documento' => 'sometimes|required|integer|exists:tipos_documento,id',
            'numero_documento' => 'sometimes|required|string|max:20',
            'nombre' => 'sometimes|required|string|max:100',
            'apellido_paterno' => 'sometimes|required|string|max:100',
            'apellido_materno' => 'sometimes|nullable|string|max:100',
            'telefono' => ['sometimes', 'nullable', 'string', 'max:30', 'regex:/^(?=(?:.*\d){7,})[0-9+\-\s()]{7,30}$/'],
            'correo_contacto' => 'sometimes|nullable|email|max:255',
        ]);

        if (isset($d['id_tipo_documento']) || isset($d['numero_documento'])) {
            $tipo = Documento::resolverTipo((int) ($d['id_tipo_documento'] ?? $c->persona->id_tipo_documento));
            $numero = Documento::validarFormato($tipo, (string) ($d['numero_documento'] ?? $c->persona->numero_documento));
            $existe = Persona::where('id_tipo_documento', $tipo->id)
                ->where('numero_documento', $numero)
                ->where('id', '!=', $c->id_persona)
                ->exists();
            abort_if($existe, 422, 'Ya existe otra persona con ese tipo y número de documento.');
            $d['id_tipo_documento'] = $tipo->id;
            $d['numero_documento'] = $numero;
        }

        if ($d) {
            $c->persona->update($d);
        }

        return ['datos' => $c->fresh(['persona.tipoDocumento', 'persona.usuario:id,id_persona,correo,activo'])];
    }

    public function eliminar(int $id)
    {
        DB::transaction(function () use ($id) {
            $c = Cliente::lockForUpdate()->findOrFail($id);
            $tieneHistorial = DB::table('citas')->where('id_cliente', $c->id)->exists()
                || DB::table('movimientos_puntos')->where('id_cliente', $c->id)->exists();
            if ($tieneHistorial) {
                abort(409, 'No se puede eliminar esta cliente porque tiene citas o movimientos de puntos registrados.');
            }
            if (DB::table('usuarios')->where('id_persona', $c->id_persona)->exists()) {
                abort(409, 'No se puede eliminar esta cliente porque tiene una cuenta de acceso vinculada.');
            }
            $personaId = $c->id_persona;
            $c->delete();
            Persona::where('id', $personaId)->delete();
        }, 3);

        return response()->noContent();
    }

    public function historial(Request $r, ?int $id = null)
    {
        $id ??= $r->user()->idCliente();
        abort_unless($id, 403);
        Cliente::findOrFail($id);
        $q = ServicioCita::where('estado_servicio', 'realizado')
            ->whereHas('cita', fn ($q) => $q->where('id_cliente', $id))
            ->with([
                'cita:id,id_cliente,id_nivel,fecha,estado',
                'servicio:id,nombre',
                'empleado.usuario.persona',
                'descuentoManual.motivo',
                'nota',
            ])
            ->orderByDesc('id');

        return Api::pagina($q);
    }

    public function pagos(Request $r)
    {
        $id = $r->user()->idCliente();
        abort_unless($id, 403);
        $q = Cobro::whereHas('cita', fn ($q) => $q->where('id_cliente', $id))
            ->with(['metodo', 'anulacion', 'cita:id,fecha,estado'])
            ->orderByDesc('id');

        return Api::pagina($q);
    }

    public function fidelizacion(Request $r, FidelizacionService $f, ?int $id = null)
    {
        $id ??= $r->user()->idCliente();
        abort_unless($id, 403);
        Cliente::findOrFail($id);

        return ['datos' => $f->resumen($id)];
    }
}
