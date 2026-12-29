<?php

namespace App\Http\Controllers\SeccionK\Admin;

use App\Http\Controllers\Controller;
use App\Models\SeccionKDeclaracion;
use App\Models\SeccionKEvento;
use App\Models\SeccionKEventoEdicion;
use App\Models\SeccionKMovimiento;
use App\Models\SeccionKParticipacion;
use App\Models\SeccionKPromocion;
use App\Support\SeccionKEsquema;
use App\Support\SeccionKEstadisticas;
use App\Support\SeccionKEventoPrioridad;
use App\Support\SeccionKExport;
use App\Support\SeccionKMovimientoEvento;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class AdminEventoController extends Controller
{
    public function index(Request $request)
    {
        SeccionKEsquema::asegurarDeclaraciones();
        SeccionKEsquema::asegurarEdicionEventos();

        $query = SeccionKEvento::query();

        if ($request->filled('tipo')) {
            if ($request->tipo === 'cuota_mensual') {
                $query->cuotasMensuales();
            } elseif ($request->tipo === 'evento') {
                $query->eventos();
            }
        }

        if (!$request->has('mostrar_inactivos')) {
            $query->where('activo', true);
        }

        $coleccion = SeccionKEventoPrioridad::ordenar(
            $query->with(['declaracion', 'edicion'])->get()
        );
        $porPagina = 20;
        $pagina = max(1, (int) $request->input('page', 1));
        $eventos = new LengthAwarePaginator(
            $coleccion->forPage($pagina, $porPagina)->values(),
            $coleccion->count(),
            $porPagina,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()]
        );
        $resumenPorEvento = SeccionKEstadisticas::resumenPorEventos(collect($eventos->items()));

        return view('seccionk.admin.eventos.index', compact('eventos', 'resumenPorEvento'));
    }

    public function create()
    {
        return view('seccionk.admin.eventos.form');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'nombre' => 'required|string|max:200',
            'descripcion' => 'nullable|string',
            'fecha' => 'required|date',
            'monto' => 'required|numeric|min:0',
            'tipo' => 'required|in:evento,cuota_mensual',
        ]);

        if ($error = $this->validarMesUnico($data)) {
            return back()->withInput()->withErrors($error);
        }

        $data['mes_cuota'] = $data['tipo'] === 'cuota_mensual'
            ? SeccionKEvento::etiquetaDesdeFecha($data['fecha'])
            : null;

        SeccionKEvento::create($data);

        return redirect()->route('seccionk.admin.eventos.index')
            ->with('success', 'Evento creado exitosamente.');
    }

    public function edit(SeccionKEvento $evento)
    {
        SeccionKEsquema::asegurarEdicionEventos();
        $evento->loadMissing('edicion');

        return view('seccionk.admin.eventos.form', compact('evento'));
    }

    public function show(SeccionKEvento $evento)
    {
        return redirect()->route('seccionk.admin.eventos.participantes', $evento);
    }

    public function update(Request $request, SeccionKEvento $evento)
    {
        if ($respuesta = $this->rechazarSiSoloReferencia($evento)) {
            return $respuesta;
        }

        $data = $request->validate([
            'nombre' => 'required|string|max:200',
            'descripcion' => 'nullable|string',
            'fecha' => 'required|date',
            'monto' => 'required|numeric|min:0',
            'tipo' => 'required|in:evento,cuota_mensual',
            'activo' => 'boolean',
        ]);

        if ($error = $this->validarMesUnico($data, $evento)) {
            return back()->withInput()->withErrors($error);
        }

        $data['mes_cuota'] = $data['tipo'] === 'cuota_mensual'
            ? SeccionKEvento::etiquetaDesdeFecha($data['fecha'])
            : null;

        $evento->update($data);

        return redirect()->route('seccionk.admin.eventos.index')
            ->with('success', 'Evento actualizado exitosamente.');
    }

    public function destroy(SeccionKEvento $evento)
    {
        $evento->update(['activo' => false]);

        return redirect()->route('seccionk.admin.eventos.index')
            ->with('success', 'Evento ocultado exitosamente.');
    }

    public function cerrar(Request $request, SeccionKEvento $evento)
    {
        SeccionKEsquema::asegurarDeclaraciones();

        $data = $request->validate([
            'monto_utilizado' => 'required|numeric|min:0',
            'observaciones' => 'nullable|string|max:1000',
        ]);

        SeccionKDeclaracion::registrarCierre(
            $evento,
            (float) $data['monto_utilizado'],
            $data['observaciones'] ?? null
        );

        $destino = $request->input('volver') === 'declaracion'
            ? route('seccionk.admin.declaracion')
            : route('seccionk.admin.eventos.detalle', $evento);

        $tipo = $evento->esCuotaMensual() ? 'cuota' : 'evento';

        return redirect($destino)
            ->with('success', ucfirst($tipo).' cerrado. Se registró el monto utilizado sin cambiar los aportes.');
    }

    public function detalle(SeccionKEvento $evento)
    {
        SeccionKEsquema::asegurarDeclaraciones();
        SeccionKEsquema::asegurarEdicionEventos();
        SeccionKEsquema::asegurarMovimientos();
        $evento->load(['declaracion', 'edicion']);
        $fondo = SeccionKMovimiento::resumenFondo();
        $movimientosEvento = SeccionKMovimientoEvento::movimientosDelEvento($evento->id, $fondo['movimientos']);
        $fondo['movimientos'] = $movimientosEvento;
        $fondo['movimientos_sin_evento'] = SeccionKMovimientoEvento::movimientosSinEvento(
            SeccionKMovimiento::query()->with(['prestamo', 'devoluciones'])->orderByDesc('fecha')->orderByDesc('id')->get()
        );
        $fondo['total_ingresos'] = (float) $movimientosEvento->filter(fn (SeccionKMovimiento $mov) => ! $mov->esEgreso())->sum('monto');
        $fondo['total_egresos'] = (float) $movimientosEvento->filter(fn (SeccionKMovimiento $mov) => $mov->esEgreso())->sum('monto');

        return view('seccionk.admin.eventos.detalle', array_merge(
            SeccionKEstadisticas::detalleEvento($evento),
            $fondo
        ));
    }

    public function exportarPagos(Request $request, SeccionKEvento $evento)
    {
        $detalle = SeccionKEstadisticas::detalleEvento($evento);
        $texto = $this->textoWhatsappPagados($evento, $detalle);

        if ($request->get('formato') === 'descargar') {
            return SeccionKExport::texto($texto, 'seccionk-'.$evento->id.'-pagaron-whatsapp');
        }

        return view('seccionk.admin.exportar-whatsapp', [
            'titulo' => 'Pagaron · '.$evento->nombre,
            'texto' => $texto,
            'volver' => route('seccionk.admin.eventos.detalle', $evento),
            'descargar' => route('seccionk.admin.eventos.detalle.exportar', [$evento, 'formato' => 'descargar']),
        ]);
    }

    private function textoWhatsappPagados(SeccionKEvento $evento, array $detalle): string
    {
        $pagaron = collect($detalle['filas'])->where('pago', true)->values();
        $lineas = [
            '📋 *SECCIÓN K 2001*',
            '⭐ *'.$evento->nombre.'*',
            '📅 '.$evento->fecha->format('d/m/Y').' · Sugerido S/ '.number_format((float) $evento->monto, 2),
            '',
            'Pagaron: '.$pagaron->count().' · Recaudado S/ '.number_format((float) $detalle['recaudado'], 2),
            '',
        ];

        if ($pagaron->isEmpty()) {
            $lineas[] = 'Aún no hay pagos registrados.';

            return implode("\n", $lineas);
        }

        foreach ($pagaron as $fila) {
            $lineas[] = '👤 *'.$fila['promocion']->nombreCompleto().'*';
            $detallePago = 'S/ '.number_format((float) $fila['monto'], 2);
            if ($fila['fecha_pago']) {
                $detallePago .= ' · '.$fila['fecha_pago']->format('d/m/Y');
            }
            if ($fila['transaccion']) {
                $detallePago .= ' · '.$fila['transaccion'];
            }
            $lineas[] = $detallePago;
            if ($fila['observaciones']) {
                $lineas[] = $fila['observaciones'];
            }
            $lineas[] = '';
        }

        return rtrim(implode("\n", $lineas));
    }

    public function participantes(SeccionKEvento $evento)
    {
        SeccionKEsquema::asegurarEdicionEventos();
        $evento->loadMissing('edicion');
        $detalle = SeccionKEstadisticas::detalleEvento($evento);
        $promociones = $detalle['filas']->pluck('promocion');
        $participaciones = SeccionKParticipacion::query()
            ->dePromocionesActivas()
            ->where('evento_id', $evento->id)
            ->get()
            ->keyBy('promocion_id');

        return view('seccionk.admin.eventos.participantes', array_merge($detalle, [
            'promociones' => $promociones,
            'participaciones' => $participaciones,
        ]));
    }

    public function guardarParticipantes(Request $request, SeccionKEvento $evento)
    {
        if ($respuesta = $this->rechazarSiSoloReferencia($evento)) {
            return $respuesta;
        }

        $data = $request->validate([
            'participantes' => 'required|array',
            'participantes.*' => 'array',
            'participantes.*.participo' => 'boolean',
            'participantes.*.pago' => 'boolean',
            'participantes.*.monto_aportado' => 'nullable|numeric|min:0',
            'participantes.*.numero_transaccion' => 'nullable|string|max:100',
            'participantes.*.fecha_pago' => 'nullable|date',
            'participantes.*.observaciones' => 'nullable|string',
            'participantes.*.imagen_sustento' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:8192',
        ]);

        DB::transaction(function () use ($evento, $data, $request) {
            foreach ($data['participantes'] as $promocionId => $participanteData) {
                $imagenSustento = null;

                if ($request->hasFile("participantes.{$promocionId}.imagen_sustento")) {
                    $directorio = public_path('uploads/seccionk');
                    File::ensureDirectoryExists($directorio);
                    $imagen = $request->file("participantes.{$promocionId}.imagen_sustento");
                    $nombre = $promocionId.'_'.$evento->id.'_'.Str::random(8).'.'.$imagen->getClientOriginalExtension();
                    $imagen->move($directorio, $nombre);
                    $imagenSustento = $nombre;
                }

                $existente = SeccionKParticipacion::where('evento_id', $evento->id)
                    ->where('promocion_id', $promocionId)
                    ->first();

                $dataParticipacion = [
                    'evento_id' => $evento->id,
                    'promocion_id' => $promocionId,
                    'participo' => $participanteData['participo'] ?? false,
                    'pago' => $participanteData['pago'] ?? false,
                    'monto_aportado' => $participanteData['monto_aportado'] ?? 0,
                    'numero_transaccion' => $participanteData['numero_transaccion'] ?? null,
                    'fecha_pago' => $participanteData['fecha_pago'] ?? null,
                    'observaciones' => $participanteData['observaciones'] ?? null,
                ];

                if ($imagenSustento) {
                    $dataParticipacion['imagen_sustento'] = $imagenSustento;
                }

                if ($existente) {
                    $existente->update($dataParticipacion);
                } else {
                    SeccionKParticipacion::create($dataParticipacion);
                }
            }
        });

        return redirect()->route('seccionk.admin.eventos.participantes', $evento)
            ->with('success', 'Participantes actualizados exitosamente.');
    }

    private function validarMesUnico(array $data, ?SeccionKEvento $evento = null): ?array
    {
        if (($data['tipo'] ?? '') !== 'cuota_mensual') {
            return null;
        }

        $mes = SeccionKEvento::etiquetaDesdeFecha($data['fecha']);
        $existe = SeccionKEvento::cuotasMensuales()
            ->where('mes_cuota', $mes)
            ->when($evento, fn ($query) => $query->where('id', '!=', $evento->id))
            ->exists();

        if ($existe) {
            return ['fecha' => 'Ya existe la cuota de '.$mes.'. No se puede repetir el mes.'];
        }

        return null;
    }

    public function prioridad(Request $request, SeccionKEvento $evento)
    {
        $request->validate([
            'priorizado' => 'required|boolean',
        ]);

        $priorizado = $request->boolean('priorizado');
        SeccionKEventoPrioridad::marcar($evento, $priorizado);

        $mensaje = $priorizado
            ? 'Evento priorizado. Queda al inicio de la lista.'
            : 'Se quitó la prioridad del evento.';

        return redirect()
            ->route('seccionk.admin.eventos.index', $request->only(['tipo', 'mostrar_inactivos', 'page']))
            ->with('success', $mensaje);
    }

    public function edicion(Request $request, SeccionKEvento $evento)
    {
        SeccionKEsquema::asegurarEdicionEventos();

        $request->validate([
            'abierto' => 'required|boolean',
            'volver' => 'nullable|in:promocion,participantes,detalle,form,eventos',
            'promocion' => 'nullable|integer',
        ]);

        if (! $evento->fechaYaPaso()) {
            return redirect($this->destinoEdicion($request, $evento))
                ->with('error', 'Este evento todavía está vigente y se puede modificar sin activarlo.');
        }

        $abierto = $request->boolean('abierto');
        SeccionKEventoEdicion::marcar($evento, $abierto);

        $mensaje = $abierto
            ? 'Evento activado para modificar. Recuerda volverlo a referencia al terminar.'
            : 'El evento volvió a mostrarse solo como referencia.';

        return redirect($this->destinoEdicion($request, $evento))->with('success', $mensaje);
    }

    private function rechazarSiSoloReferencia(SeccionKEvento $evento)
    {
        SeccionKEsquema::asegurarEdicionEventos();
        $evento->loadMissing('edicion');

        if (! $evento->esSoloReferencia()) {
            return null;
        }

        return back()->with('error', 'Este evento ya pasó. Actívalo para modificarlo.');
    }

    private function destinoEdicion(Request $request, SeccionKEvento $evento): string
    {
        return match ($request->input('volver')) {
            'promocion' => $request->filled('promocion')
                ? route('seccionk.admin.promociones.show', $request->integer('promocion'))
                : route('seccionk.admin.eventos.index'),
            'participantes' => route('seccionk.admin.eventos.participantes', $evento),
            'detalle' => route('seccionk.admin.eventos.detalle', $evento),
            'form' => route('seccionk.admin.eventos.edit', $evento),
            default => route('seccionk.admin.eventos.index'),
        };
    }
}
