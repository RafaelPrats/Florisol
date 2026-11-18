<?php

namespace yura\Http\Controllers\Postco;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use yura\Http\Controllers\Controller;
use yura\Modelos\CodigoAutorizacion;
use yura\Modelos\ConfiguracionEmpresa;
use yura\Modelos\DetalleApiStoreCajas;
use yura\Modelos\IngresoRecepcion;
use yura\Modelos\InventarioRecepcion;
use yura\Modelos\OrdenCompra;
use yura\Modelos\Planta;
use yura\Modelos\ProveedorDetalleOrdenCompra;
use yura\Modelos\RegistroMovimientos;
use yura\Modelos\SalidasRecepcion;
use yura\Modelos\Segmento;
use yura\Modelos\Submenu;

class InventarioRecepcionController extends Controller
{
    public function inicio(Request $request)
    {
        $finca = getFincaActiva();
        $plantas = Planta::where('estado', 1)
            ->where('id_empresa', $finca)
            ->orderBy('nombre')
            ->get();
        $documentos = DB::table('api_store_cajas as api')
            ->join('detalle_api_store_cajas as detApi', 'detApi.id_api_store_cajas', '=', 'api.id_api_store_cajas')
            ->select('api.*')
            ->distinct()
            ->where('detApi.id_empresa', $finca)
            ->where('detApi.estado', 'P')
            ->get();
        return view('adminlte.gestion.postco.ingreso_inventario.inicio', [
            'url' => $request->getRequestUri(),
            'submenu' => Submenu::Where('url', '=', substr($request->getRequestUri(), 1))->get()[0],
            'plantas' => $plantas,
            'documentos' => $documentos,
        ]);
    }

    public function modal_documentos_api_pendientes()
    {
        return view('adminlte.gestion.postco.ingreso_inventario.forms.documentos_api_pendientes', [
            'documentos' => $this->obtenerDocumentosApiPendientes(),
        ]);
    }

    public function listar_documentos_api_pendientes()
    {
        return view('adminlte.gestion.postco.ingreso_inventario.partials.documentos_api_pendientes', [
            'documentos' => $this->obtenerDocumentosApiPendientes(),
        ]);
    }

    public function eliminar_documento_api_pendiente(Request $request)
    {
        $finca = getFincaActiva();
        $idApi = filter_var($request->id_api_store_cajas, FILTER_VALIDATE_INT);
        if ($idApi === false || $idApi < 1) {
            return response()->json([
                'success' => false,
                'mensaje' => 'El documento seleccionado no es válido.',
            ], 422);
        }

        try {
            DB::beginTransaction();

            $documento = DB::table('api_store_cajas')
                ->where('id_api_store_cajas', $idApi)
                ->lockForUpdate()
                ->first();
            if ($documento == '') {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'mensaje' => 'El documento ya no existe.',
                ], 404);
            }

            $detalles = DB::table('detalle_api_store_cajas')
                ->where('id_api_store_cajas', $idApi)
                ->where('id_empresa', $finca)
                ->lockForUpdate()
                ->get();
            if (count($detalles) == 0) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'mensaje' => 'El documento no tiene detalles para eliminar.',
                ], 422);
            }

            $ingresos = DB::table('ingreso_recepcion')
                ->select('id_empresa', 'id_variedad', 'tallos_x_ramo', 'longitud')
                ->where('id_api_store_cajas', $idApi)
                ->where('id_empresa', $finca)
                ->lockForUpdate()
                ->get();
            $movimientos = DB::table('registro_movimientos')
                ->select('id_empresa', 'id_variedad')
                ->where('id_api_store_cajas', $idApi)
                ->where('id_empresa', $finca)
                ->lockForUpdate()
                ->get();

            $clavesConIngreso = [];
            foreach ($ingresos as $ingreso) {
                $clavesConIngreso[$this->claveDetalleApi(
                    $idApi,
                    $ingreso->id_empresa,
                    $ingreso->id_variedad,
                    $ingreso->tallos_x_ramo,
                    $ingreso->longitud
                )] = true;
            }
            $clavesConMovimiento = [];
            foreach ($movimientos as $movimiento) {
                $clavesConMovimiento[$this->claveDetalleApi(
                    $idApi,
                    $movimiento->id_empresa,
                    $movimiento->id_variedad
                )] = true;
            }

            $idsEliminables = [];
            foreach ($detalles as $detalle) {
                if ($detalle->estado != 'P') {
                    continue;
                }
                $claveIngreso = $this->claveDetalleApi(
                    $idApi,
                    $detalle->id_empresa,
                    $detalle->id_variedad,
                    $detalle->tallos_x_ramo,
                    $detalle->longitud
                );
                $claveMovimiento = $this->claveDetalleApi(
                    $idApi,
                    $detalle->id_empresa,
                    $detalle->id_variedad
                );
                if (!isset($clavesConIngreso[$claveIngreso]) && !isset($clavesConMovimiento[$claveMovimiento])) {
                    $idsEliminables[] = $detalle->id_detalle_api_store_cajas;
                }
            }

            if (count($idsEliminables) == 0) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'mensaje' => 'No hay detalles pendientes sin ingresos o movimientos asociados para eliminar.',
                ], 422);
            }

            DB::table('detalle_api_store_cajas')
                ->where('id_api_store_cajas', $idApi)
                ->where('id_empresa', $finca)
                ->whereIn('id_detalle_api_store_cajas', $idsEliminables)
                ->where('estado', 'P')
                ->delete();

            $detallesRestantes = DB::table('detalle_api_store_cajas')
                ->where('id_api_store_cajas', $idApi)
                ->count();
            $encabezadoEliminado = false;
            if ($detallesRestantes == 0) {
                $tieneIngresos = DB::table('ingreso_recepcion')
                    ->where('id_api_store_cajas', $idApi)
                    ->exists();
                $tieneMovimientos = DB::table('registro_movimientos')
                    ->where('id_api_store_cajas', $idApi)
                    ->exists();
                if (!$tieneIngresos && !$tieneMovimientos) {
                    DB::table('api_store_cajas')
                        ->where('id_api_store_cajas', $idApi)
                        ->delete();
                    $encabezadoEliminado = true;
                }
            }

            DB::commit();
            return response()->json([
                'success' => true,
                'mensaje' => count($idsEliminables) . ' detalle(s) pendiente(s) eliminado(s).' .
                    ($encabezadoEliminado
                        ? ' El encabezado del documento también fue eliminado.'
                        : ' El encabezado y los demás detalles se conservaron.'),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'mensaje' => 'No se pudo eliminar el documento: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function eliminar_documentos_api_pendientes(Request $request)
    {
        $idsApi = $request->input('ids_api_store_cajas');
        if (!is_array($idsApi) || count($idsApi) == 0) {
            return response()->json([
                'success' => false,
                'mensaje' => 'Seleccione al menos un documento para eliminar.',
            ], 422);
        }

        $idsValidados = [];
        foreach ($idsApi as $idApi) {
            $idApi = filter_var($idApi, FILTER_VALIDATE_INT);
            if ($idApi === false || $idApi < 1) {
                return response()->json([
                    'success' => false,
                    'mensaje' => 'La selección contiene un documento no válido.',
                ], 422);
            }
            $idsValidados[] = $idApi;
        }
        $idsValidados = array_values(array_unique($idsValidados));

        $eliminados = 0;
        $errores = [];
        foreach ($idsValidados as $idApi) {
            $respuesta = $this->eliminar_documento_api_pendiente(
                new Request(['id_api_store_cajas' => $idApi])
            );
            $resultado = $respuesta->getData(true);
            if ($respuesta->getStatusCode() >= 200 && $respuesta->getStatusCode() < 300 && $resultado['success']) {
                $eliminados++;
            } else {
                $errores[] = '#' . $idApi . ': ' . $resultado['mensaje'];
            }
        }

        return response()->json([
            'success' => $eliminados > 0,
            'mensaje' => $eliminados . ' de ' . count($idsValidados) . ' documento(s) procesado(s).' .
                (count($errores) > 0 ? ' No se pudieron eliminar: ' . implode(' ', $errores) : ''),
        ]);
    }

    private function claveDetalleApi($idApi, $idEmpresa, $idVariedad, $tallosXRamo = null, $longitud = null)
    {
        return serialize([
            (string) $idApi,
            (string) $idEmpresa,
            (string) $idVariedad,
            $tallosXRamo === null ? null : (string) $tallosXRamo,
            $longitud === null ? null : (string) $longitud,
        ]);
    }

    private function obtenerDocumentosApiPendientes()
    {
        $finca = getFincaActiva();
        $documentos = DB::table('api_store_cajas as api')
            ->join('detalle_api_store_cajas as da', 'da.id_api_store_cajas', '=', 'api.id_api_store_cajas')
            ->select(
                'api.id_api_store_cajas',
                'api.documento',
                'api.fecha'
            )
            ->where('da.id_empresa', $finca)
            ->where('da.estado', 'P')
            ->distinct()
            ->orderBy('api.fecha', 'desc')
            ->orderBy('api.documento')
            ->get();

        if (count($documentos) == 0) {
            return $documentos;
        }

        $idsApi = $documentos->pluck('id_api_store_cajas')->all();
        $detalles = DB::table('detalle_api_store_cajas')
            ->select(
                'id_detalle_api_store_cajas',
                'id_api_store_cajas',
                'id_empresa',
                'id_variedad',
                'ramos',
                'tallos_x_ramo',
                'longitud',
                'estado'
            )
            ->whereIn('id_api_store_cajas', $idsApi)
            ->where('id_empresa', $finca)
            ->get();
        $resumenDetallesGlobal = DB::table('detalle_api_store_cajas')
            ->select('id_api_store_cajas', DB::raw('COUNT(*) as total'))
            ->whereIn('id_api_store_cajas', $idsApi)
            ->groupBy('id_api_store_cajas')
            ->get()
            ->keyBy('id_api_store_cajas');
        $idsConIngresosGlobales = DB::table('ingreso_recepcion')
            ->whereIn('id_api_store_cajas', $idsApi)
            ->distinct()
            ->pluck('id_api_store_cajas')
            ->all();
        $idsConMovimientosGlobales = DB::table('registro_movimientos')
            ->whereIn('id_api_store_cajas', $idsApi)
            ->distinct()
            ->pluck('id_api_store_cajas')
            ->all();
        $ingresos = DB::table('ingreso_recepcion')
            ->select('id_api_store_cajas', 'id_empresa', 'id_variedad', 'tallos_x_ramo', 'longitud', 'tallos')
            ->whereIn('id_api_store_cajas', $idsApi)
            ->where('id_empresa', $finca)
            ->get();
        $movimientos = DB::table('registro_movimientos')
            ->select('id_api_store_cajas', 'id_empresa', 'id_variedad')
            ->whereIn('id_api_store_cajas', $idsApi)
            ->where('id_empresa', $finca)
            ->get();

        $clavesConIngreso = [];
        $tallosRecibidosPorApi = [];
        foreach ($ingresos as $ingreso) {
            if (!isset($tallosRecibidosPorApi[$ingreso->id_api_store_cajas])) {
                $tallosRecibidosPorApi[$ingreso->id_api_store_cajas] = 0;
            }
            $tallosRecibidosPorApi[$ingreso->id_api_store_cajas] += $ingreso->tallos;
            $clavesConIngreso[$this->claveDetalleApi(
                $ingreso->id_api_store_cajas,
                $ingreso->id_empresa,
                $ingreso->id_variedad,
                $ingreso->tallos_x_ramo,
                $ingreso->longitud
            )] = true;
        }
        $clavesConMovimiento = [];
        foreach ($movimientos as $movimiento) {
            $clavesConMovimiento[$this->claveDetalleApi(
                $movimiento->id_api_store_cajas,
                $movimiento->id_empresa,
                $movimiento->id_variedad
            )] = true;
        }

        $resumenDetalles = [];
        foreach ($detalles as $detalle) {
            $idApi = $detalle->id_api_store_cajas;
            if (!isset($resumenDetalles[$idApi])) {
                $resumenDetalles[$idApi] = [
                    'total' => 0,
                    'pendientes' => 0,
                    'pendientes_tallos' => 0,
                    'eliminables' => 0,
                ];
            }
            $resumenDetalles[$idApi]['total']++;
            if ($detalle->estado == 'P') {
                $resumenDetalles[$idApi]['pendientes']++;
                $resumenDetalles[$idApi]['pendientes_tallos'] += $detalle->ramos * $detalle->tallos_x_ramo;
                $claveIngreso = $this->claveDetalleApi(
                    $idApi,
                    $detalle->id_empresa,
                    $detalle->id_variedad,
                    $detalle->tallos_x_ramo,
                    $detalle->longitud
                );
                $claveMovimiento = $this->claveDetalleApi(
                    $idApi,
                    $detalle->id_empresa,
                    $detalle->id_variedad
                );
                if (!isset($clavesConIngreso[$claveIngreso]) && !isset($clavesConMovimiento[$claveMovimiento])) {
                    $resumenDetalles[$idApi]['eliminables']++;
                }
            }
        }

        foreach ($documentos as $documento) {
            $resumen = isset($resumenDetalles[$documento->id_api_store_cajas])
                ? $resumenDetalles[$documento->id_api_store_cajas]
                : ['total' => 0, 'pendientes' => 0, 'pendientes_tallos' => 0, 'eliminables' => 0];
            $documento->cantidad_pendiente = $resumen['pendientes_tallos'];
            $documento->cantidad_recibida = isset($tallosRecibidosPorApi[$documento->id_api_store_cajas])
                ? $tallosRecibidosPorApi[$documento->id_api_store_cajas]
                : 0;
            $documento->cantidad_eliminable = $resumen['eliminables'];
            $resumenGlobal = $resumenDetallesGlobal->get($documento->id_api_store_cajas);
            $documento->eliminara_encabezado = $resumenGlobal
                && $resumen['eliminables'] == $resumenGlobal->total
                && !in_array($documento->id_api_store_cajas, $idsConIngresosGlobales)
                && !in_array($documento->id_api_store_cajas, $idsConMovimientosGlobales);
            $documento->puede_eliminar = $resumen['eliminables'] > 0;
        }

        return $documentos;
    }

    public function listar_reporte(Request $request)
    {
        $finca = getFincaActiva();
        $inventarios = DB::table('inventario_recepcion as i')
            ->join('variedad as v', 'v.id_variedad', '=', 'i.id_variedad')
            ->join('planta as p', 'p.id_planta', '=', 'v.id_planta')
            ->select('i.*', 'v.nombre', 'v.id_planta', 'p.nombre as nombre_planta')
            ->where('i.id_empresa', $finca)
            ->where('i.bodega', $request->bodega)
            ->when($request->planta != '', function ($query) use ($request) {
                return $query->where('v.id_planta', $request->planta);
            })
            ->when($request->variedad != '', function ($query) use ($request) {
                return $query->where('i.id_variedad', $request->variedad);
            })
            ->get();

        $pendientes = DB::table('detalle_api_store_cajas as da')
            ->join('api_store_cajas as api', 'api.id_api_store_cajas', '=', 'da.id_api_store_cajas')
            ->join('variedad as v', 'v.id_variedad', '=', 'da.id_variedad')
            ->join('planta as p', 'p.id_planta', '=', 'v.id_planta')
            ->select(
                'da.id_variedad',
                'da.tallos_x_ramo',
                'da.longitud',
                'da.id_empresa',
                'api.fecha',
                'v.nombre',
                'v.id_planta',
                'p.nombre as nombre_planta'
            )
            ->distinct()
            ->where('da.id_empresa', $finca)
            ->where('da.estado', 'P')
            ->when($request->documento != '', function ($query) use ($request) {
                return $query->where('api.id_api_store_cajas', $request->documento);
            })
            ->when($request->planta != '', function ($query) use ($request) {
                return $query->where('v.id_planta', $request->planta);
            })
            ->when($request->variedad != '', function ($query) use ($request) {
                return $query->where('da.id_variedad', $request->variedad);
            })
            ->orderBy('p.nombre')
            ->get();

        $claveInventario = function ($idVariedad, $fecha, $tallosXRamo, $longitud, $idEmpresa) {
            return implode('|', [
                $idEmpresa,
                $idVariedad,
                $fecha,
                $tallosXRamo,
                $longitud,
            ]);
        };
        $pendientesPorClave = [];
        foreach ($pendientes as $pendiente) {
            $clave = $claveInventario(
                $pendiente->id_variedad,
                $pendiente->fecha,
                $pendiente->tallos_x_ramo,
                $pendiente->longitud,
                $pendiente->id_empresa
            );
            $pendientesPorClave[$clave] = $pendiente;
        }

        $variedadesPorPlanta = [];
        foreach ($inventarios as $inventario) {
            $clave = $claveInventario(
                $inventario->id_variedad,
                $inventario->fecha,
                $inventario->tallos_x_ramo,
                $inventario->longitud,
                $inventario->id_empresa
            );
            if ($inventario->disponibles > 0 || isset($pendientesPorClave[$clave])) {
                $inventario->row_key = 'inv_' . $inventario->id_inventario_recepcion;
                $variedadesPorPlanta[$inventario->id_planta][] = $inventario;
                unset($pendientesPorClave[$clave]);
            }
        }

        foreach ($pendientesPorClave as $clave => $pendiente) {
            $variedadesPorPlanta[$pendiente->id_planta][] = (object) [
                'id_inventario_recepcion' => null,
                'id_variedad' => $pendiente->id_variedad,
                'fecha' => $pendiente->fecha,
                'tallos_x_ramo' => $pendiente->tallos_x_ramo,
                'longitud' => $pendiente->longitud,
                'id_empresa' => $pendiente->id_empresa,
                'ramos' => 0,
                'disponibles' => 0,
                'nombre' => $pendiente->nombre,
                'id_planta' => $pendiente->id_planta,
                'nombre_planta' => $pendiente->nombre_planta,
                'row_key' => 'api_' . sha1($clave),
            ];
        }

        $listado = [];
        foreach ($variedadesPorPlanta as $idPlanta => $variedades) {
            usort($variedades, function ($a, $b) {
                return strcmp($a->nombre, $b->nombre);
            });
            $listado[] = [
                'planta' => (object) [
                    'id_planta' => $idPlanta,
                    'nombre' => $variedades[0]->nombre_planta,
                ],
                'variedades' => $variedades,
            ];
        }
        usort($listado, function ($a, $b) {
            return strcmp($a['planta']->nombre, $b['planta']->nombre);
        });

        return view('adminlte.gestion.postco.ingreso_inventario.partials.listado', [
            'finca' => $finca,
            'listado' => $listado,
            'documento' => $request->documento,
        ]);
    }

    public function modal_add(Request $request)
    {
        $finca = getFincaActiva();
        $proveedores = ConfiguracionEmpresa::where('proveedor', 1)
            ->where(function ($query) use ($finca) {
                $query->where('id_empresa', $finca)
                    ->orWhere('id_configuracion_empresa', -1);
            })
            ->orderBy('id_configuracion_empresa')
            ->orderBy('nombre')
            ->get();
        $last_invoices = DB::table('ingreso_recepcion')
            ->select(
                DB::raw('max(factura) as factura'),
                DB::raw('max(packing) as packing')
            )
            ->where('id_empresa', $finca)
            ->get()[0];
        $ordenes_compra = [];
        if ($finca == 2) {
            $ordenes_compra = OrdenCompra::where('estado', '!=', 'F')
                ->get();
        }
        return view('adminlte.gestion.postco.ingreso_inventario.forms.modal_add', [
            'proveedores' => $proveedores,
            'last_invoices' => $last_invoices,
            'finca' => $finca,
            'ordenes_compra' => $ordenes_compra,
        ]);
    }

    public function seleccionar_orden_compra(Request $request)
    {
        $finca = getFincaActiva();
        if ($request->orden_compra != '') {
            $proveedores = DB::table('proveedor_detalle_orden_compra as pdet')
                ->join('configuracion_empresa as p', 'p.id_configuracion_empresa', '=', 'pdet.id_proveedor')
                ->join('detalle_orden_compra as det', 'det.id_detalle_orden_compra', '=', 'pdet.id_detalle_orden_compra')
                ->select(
                    'pdet.id_proveedor as id_configuracion_empresa',
                    'p.nombre'
                )->distinct()
                ->where('det.id_orden_compra', $request->orden_compra)
                ->where('pdet.estado', 'P')
                ->orderBy('p.nombre')
                ->get();
        } else {
            $proveedores = ConfiguracionEmpresa::where('proveedor', 1)
                ->where(function ($query) use ($finca) {
                    $query->where('id_empresa', $finca)
                        ->orWhere('id_configuracion_empresa', -1);
                })
                ->orderBy('id_configuracion_empresa')
                ->orderBy('nombre')
                ->get();
        }
        $options = '';
        foreach ($proveedores as $p) {
            $options .= '<option value="' . $p->id_configuracion_empresa . '">' . $p->nombre . '</option>';
        }
        return [
            'options' => $options
        ];
    }

    public function seleccionar_proveedor(Request $request)
    {
        $finca = getFincaActiva();
        if ($request->id_proveedor > -1) {
            $plantas = DB::table('planta as p')
                ->join('variedad as v', 'v.id_planta', '=', 'p.id_planta')
                ->join('variedad_proveedor as vp', 'vp.id_variedad', '=', 'v.id_variedad')
                ->select('p.*')->distinct()
                ->where('p.id_empresa', $finca)
                ->where('vp.id_proveedor', $request->id_proveedor)
                ->orderBy('p.nombre')
                ->get();
        } else {
            $plantas = DB::table('planta as p')
                ->select('p.*')->distinct()
                ->where('p.id_empresa', $finca)
                ->orderBy('p.nombre')
                ->get();
        }
        $option_plantas = '<option value="">Seleccione</option>';
        foreach ($plantas as $p) {
            $option_plantas .= '<option value="' . $p->id_planta . '">' . $p->nombre . '</option>';
        }
        return [
            'plantas' => $option_plantas
        ];
    }

    public function seleccionar_planta(Request $request)
    {
        $finca = getFincaActiva();
        if ($request->id_proveedor > -1) {
            $variedades = DB::table('variedad as v')
                ->join('variedad_proveedor as vp', 'vp.id_variedad', '=', 'v.id_variedad')
                ->select('v.*')->distinct()
                ->where('v.id_empresa', $finca)
                ->where('v.id_planta', $request->id_planta)
                ->where('vp.id_proveedor', $request->id_proveedor)
                ->orderBy('v.nombre')
                ->get();
        } else {
            $variedades = DB::table('variedad as v')
                ->select('v.*')->distinct()
                ->where('v.id_planta', $request->id_planta)
                ->where('v.id_empresa', $finca)
                ->orderBy('v.nombre')
                ->get();
        }
        $option_variedades = '<option value="">Seleccione</option>';
        foreach ($variedades as $p) {
            $option_variedades .= '<option value="' . $p->id_variedad . '">' . $p->nombre . '</option>';
        }
        return [
            'variedades' => $option_variedades
        ];
    }

    public function store_inventario(Request $request)
    {
        try {
            DB::beginTransaction();
            $finca = getFincaActiva();
            foreach (json_decode($request->data) as $data) {
                $model_inventario = InventarioRecepcion::where('id_variedad', $data->variedad)
                    ->where('fecha', $request->fecha)
                    ->where('tallos_x_ramo', $data->tallos_x_ramo)
                    ->where('longitud', $data->longitud)
                    ->where('id_empresa', $finca)
                    ->where('bodega', $data->bodega)
                    ->first();
                if ($model_inventario == '') {
                    $model_inventario = new InventarioRecepcion();
                    $model_inventario->id_variedad = $data->variedad;
                    $model_inventario->fecha = $request->fecha;
                    $model_inventario->tallos_x_ramo = $data->tallos_x_ramo;
                    $model_inventario->ramos = $data->ramos;
                    $model_inventario->bodega = $data->bodega;
                    $model_inventario->longitud = $data->longitud;
                    $model_inventario->disponibles = $data->ramos * $data->tallos_x_ramo;
                    $model_inventario->id_empresa = $finca;
                    $model_inventario->save();
                    $id_inventario = DB::table('inventario_recepcion')
                        ->select(DB::raw('max(id_inventario_recepcion) as id'))
                        ->get()[0]->id;
                } else {
                    $model_inventario->ramos += $data->ramos;
                    $model_inventario->disponibles += $data->ramos * $data->tallos_x_ramo;
                    $model_inventario->save();
                    $id_inventario = $model_inventario->id_inventario_recepcion;
                }

                $ingreso = new IngresoRecepcion();
                $ingreso->id_variedad = $data->variedad;
                $ingreso->id_proveedor = $request->id_proveedor;
                $ingreso->factura = $request->factura;
                $ingreso->packing = $request->packing;
                $ingreso->fecha_registro = date('Y-m-d H:i:s');
                $ingreso->fecha = $request->fecha;
                $ingreso->tallos_x_ramo = $data->tallos_x_ramo;
                $ingreso->ramos = $data->ramos;
                $ingreso->bodega = $data->bodega;
                $ingreso->longitud = $data->longitud;
                $ingreso->id_empresa = $finca;
                $ingreso->tallos = $data->tallos_x_ramo * $data->ramos;
                $ingreso->id_orden_compra = $request->orden_compra;
                $ingreso->save();

                $registro = new RegistroMovimientos();
                $registro->id_variedad = $data->variedad;
                $registro->id_empresa = $finca;
                $registro->bodega = $data->bodega;
                $registro->fecha = $request->fecha;
                $registro->tipo = 'I';
                $registro->concepto = 'COMPRA';
                $registro->numero = $request->packing;
                $registro->cantidad = $data->tallos_x_ramo * $data->ramos;
                $registro->id_usuario = session('id_usuario');
                $registro->descripcion = 'Compra a traves del formulario de compras, en el menu Ingreso Inventario';
                // campos de relacion
                $registro->id_inventario_recepcion = $id_inventario;
                $registro->id_proveedor = $request->id_proveedor;
                $registro->save();
            }

            if ($request->orden_compra != '') {
                $prov_det = ProveedorDetalleOrdenCompra::join('detalle_orden_compra as det', 'det.id_detalle_orden_compra', '=', 'proveedor_detalle_orden_compra.id_detalle_orden_compra')
                    ->select('proveedor_detalle_orden_compra.*')->distinct()
                    ->where('det.id_orden_compra', $request->orden_compra)
                    ->get();

                $orden_terminada = true;
                foreach ($prov_det as $pd) {
                    if ($pd->id_proveedor == $request->id_proveedor) {
                        $pd->estado = 'F';
                        $pd->save();
                    }
                    if ($pd->estado == 'P') {
                        $orden_terminada = false;
                    }
                }
                if ($orden_terminada) {
                    $orden_compra = OrdenCompra::find($request->orden_compra);
                    if ($orden_compra) {
                        $orden_compra->estado = 'F';    // Finalizada
                        $orden_compra->save();
                    }
                }
            }

            $success = true;
            $msg = 'Se ha <strong>GRABADO</strong> la compra correctamente';

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }

        return [
            'success' => $success,
            'mensaje' => $msg,
        ];
    }

    public function recibir_all_pendientes(Request $request)
    {
        try {
            DB::beginTransaction();

            foreach (json_decode($request->data) as $data) {
                $detApi = DetalleApiStoreCajas::where('id_detalle_api_store_cajas', $data->id_detApi)
                    ->where('id_empresa', getFincaActiva())
                    ->where('estado', 'P')
                    ->lockForUpdate()
                    ->first();
                if ($detApi == '') {
                    throw new \RuntimeException('El detalle API ya no está pendiente o no pertenece a la finca activa.');
                }
                $fechaInventario = DB::table('api_store_cajas')
                    ->where('id_api_store_cajas', $detApi->id_api_store_cajas)
                    ->value('fecha');
                if ($fechaInventario == '') {
                    throw new \RuntimeException('No se encontró la fecha del documento API.');
                }
                $model = new InventarioRecepcion();
                $model->id_variedad = $detApi->id_variedad;
                $model->fecha = $fechaInventario;
                $model->tallos_x_ramo = $detApi->tallos_x_ramo;
                $model->longitud = $detApi->longitud;
                $model->id_empresa = $detApi->id_empresa;
                $data->ramos_ventas = $data->ramos_ventas >= 0 ? $data->ramos_ventas : 0;
                $data->ramos_produccion = $data->ramos_produccion >= 0 ? $data->ramos_produccion : 0;
                if ($data->ramos_ventas > 0) {
                    $model_inventario = InventarioRecepcion::where('id_variedad', $model->id_variedad)
                        ->where('fecha', $model->fecha)
                        ->where('tallos_x_ramo', $model->tallos_x_ramo)
                        ->where('longitud', $model->longitud)
                        ->where('id_empresa', $model->id_empresa)
                        ->where('bodega', 'V')
                        ->first();
                    if ($model_inventario == '') {
                        $model_inventario = new InventarioRecepcion();
                        $model_inventario->id_variedad = $model->id_variedad;
                        $model_inventario->fecha = $model->fecha;
                        $model_inventario->tallos_x_ramo = $model->tallos_x_ramo;
                        $model_inventario->ramos = $data->ramos_ventas;
                        $model_inventario->bodega = 'V';
                        $model_inventario->longitud = $model->longitud;
                        $model_inventario->disponibles = $data->ramos_ventas * $model->tallos_x_ramo;
                        $model_inventario->id_empresa = $model->id_empresa;
                        $model_inventario->save();
                        $id_inventario = DB::table('inventario_recepcion')
                            ->select(DB::raw('max(id_inventario_recepcion) as id'))
                            ->get()[0]->id;
                    } else {
                        $model_inventario->ramos += $data->ramos_ventas;
                        $model_inventario->disponibles += $data->ramos_ventas * $model->tallos_x_ramo;
                        $model_inventario->save();
                        $id_inventario = $model_inventario->id_inventario_recepcion;
                    }

                    $ingreso = new IngresoRecepcion();
                    $ingreso->id_variedad = $model_inventario->id_variedad;
                    $ingreso->id_api_store_cajas = $detApi->id_api_store_cajas;
                    $ingreso->fecha_registro = date('Y-m-d H:i:s');
                    $ingreso->fecha = $request->fecha;
                    $ingreso->tallos_x_ramo = $model_inventario->tallos_x_ramo;
                    $ingreso->ramos = $data->ramos_ventas;
                    $ingreso->bodega = 'V';
                    $ingreso->longitud = $model_inventario->longitud;
                    $ingreso->id_empresa = $model_inventario->id_empresa;
                    $ingreso->tallos = $model_inventario->tallos_x_ramo * $data->ramos_ventas;
                    $ingreso->save();

                    $registro = new RegistroMovimientos();
                    $registro->id_variedad = $model_inventario->id_variedad;
                    $registro->id_empresa = $model_inventario->id_empresa;
                    $registro->bodega = 'V';
                    $registro->fecha = $request->fecha;
                    $registro->tipo = 'I';
                    $registro->concepto = 'INTERNO';
                    $registro->numero = $detApi->id_api_store_cajas;
                    $registro->cantidad = $model_inventario->tallos_x_ramo * $data->ramos_ventas;
                    $registro->id_usuario = session('id_usuario');
                    $registro->descripcion = 'Ingreso a traves de packings Internos, en el menu Ingreso Inventario';
                    // campos de relacion
                    $registro->id_inventario_recepcion = $id_inventario;
                    $registro->id_api_store_cajas = $detApi->id_api_store_cajas;
                    $registro->save();
                }

                if ($data->ramos_produccion > 0) {
                    $model_inventario = InventarioRecepcion::where('id_variedad', $model->id_variedad)
                        ->where('fecha', $model->fecha)
                        ->where('tallos_x_ramo', $model->tallos_x_ramo)
                        ->where('longitud', $model->longitud)
                        ->where('id_empresa', $model->id_empresa)
                        ->where('bodega', 'P')
                        ->first();
                    if ($model_inventario == '') {
                        $model_inventario = new InventarioRecepcion();
                        $model_inventario->id_variedad = $model->id_variedad;
                        $model_inventario->fecha = $model->fecha;
                        $model_inventario->tallos_x_ramo = $model->tallos_x_ramo;
                        $model_inventario->ramos = $data->ramos_produccion;
                        $model_inventario->bodega = 'P';
                        $model_inventario->longitud = $model->longitud;
                        $model_inventario->disponibles = $data->ramos_produccion * $model->tallos_x_ramo;
                        $model_inventario->id_empresa = $model->id_empresa;
                        $model_inventario->save();
                        $id_inventario = DB::table('inventario_recepcion')
                            ->select(DB::raw('max(id_inventario_recepcion) as id'))
                            ->get()[0]->id;
                    } else {
                        $model_inventario->ramos += $data->ramos_produccion;
                        $model_inventario->disponibles += $data->ramos_produccion * $model->tallos_x_ramo;
                        $model_inventario->save();
                        $id_inventario = $model_inventario->id_inventario_recepcion;
                    }

                    $ingreso = new IngresoRecepcion();
                    $ingreso->id_variedad = $model_inventario->id_variedad;
                    $ingreso->id_api_store_cajas = $detApi->id_api_store_cajas;
                    $ingreso->fecha_registro = date('Y-m-d H:i:s');
                    $ingreso->fecha = $request->fecha;
                    $ingreso->tallos_x_ramo = $model_inventario->tallos_x_ramo;
                    $ingreso->ramos = $data->ramos_produccion;
                    $ingreso->bodega = 'P';
                    $ingreso->longitud = $model_inventario->longitud;
                    $ingreso->id_empresa = $model_inventario->id_empresa;
                    $ingreso->tallos = $model_inventario->tallos_x_ramo * $data->ramos_produccion;
                    $ingreso->save();

                    $registro = new RegistroMovimientos();
                    $registro->id_variedad = $model_inventario->id_variedad;
                    $registro->id_empresa = $model_inventario->id_empresa;
                    $registro->bodega = 'P';
                    $registro->fecha = $request->fecha;
                    $registro->tipo = 'I';
                    $registro->concepto = 'INTERNO';
                    $registro->numero = $detApi->id_api_store_cajas;
                    $registro->cantidad = $model_inventario->tallos_x_ramo * $data->ramos_produccion;
                    $registro->id_usuario = session('id_usuario');
                    $registro->descripcion = 'Ingreso a traves de packings Internos, en el menu Ingreso Inventario';
                    // campos de relacion
                    $registro->id_inventario_recepcion = $id_inventario;
                    $registro->id_api_store_cajas = $detApi->id_api_store_cajas;
                    $registro->save();
                }

                $detApi->recibido += $data->ramos_ventas + $data->ramos_produccion;
                $detApi->estado = 'R';
                $detApi->save();
            }

            $success = true;
            $msg = 'Se ha <strong>GRABADO</strong> la informacion correctamente';

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }

        return [
            'success' => $success,
            'mensaje' => $msg,
        ];
    }

    public function update_inventario(Request $request)
    {
        dd('DESHABILITADO');
        try {
            DB::beginTransaction();
            $codigo = CodigoAutorizacion::where('nombre', 'modificar_inventario')
                ->first();
            if ($codigo != '' && $codigo->valor == $request->codigo) {
                $model = InventarioRecepcion::find($request->id);
                $model->ramos = $request->ramos_ingresados;
                $model->disponibles = $request->tallos_disponibles;
                $model->save();

                $success = true;
                $msg = 'Se ha <strong>MODIFICADO</strong> el inventario correctamente';

                DB::commit();
            } else {
                DB::rollBack();
                $success = false;
                $msg = '<div class="alert alert-danger text-center">' .
                    '<h3>El codigo de autorizacion es incorrecto</h3>' .
                    '</div>';
            }
        } catch (\Exception $e) {
            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }

        return [
            'success' => $success,
            'mensaje' => $msg,
        ];
    }

    public function delete_inventario(Request $request)
    {
        try {
            DB::beginTransaction();
            $model = InventarioRecepcion::find($request->id);
            $model->delete();

            $success = true;
            $msg = 'Se ha <strong>ELIMINADO</strong> el inventario correctamente';

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }

        return [
            'success' => $success,
            'mensaje' => $msg,
        ];
    }

    public function botar_inventario(Request $request)
    {
        dd('DESHABILITADO');
        try {
            DB::beginTransaction();
            $model = InventarioRecepcion::find($request->id);
            if ($model->disponibles < $request->botar) {
                DB::rollBack();
                $success = false;
                $msg = 'No se pueden botar mas tallos de los disponibles';

                return [
                    'success' => $success,
                    'mensaje' => $msg,
                ];
            } else {
                $model->disponibles -= $request->botar;
                $model->save();

                $salidas = new SalidasRecepcion();
                $salidas->id_inventario_recepcion = $model->id_inventario_recepcion;
                $salidas->id_variedad = $model->id_variedad;
                $salidas->cantidad = 0;
                $salidas->basura = $request->botar;
                $salidas->fecha = $request->fecha;
                $salidas->save();

                $success = true;
                $msg = 'Se ha <strong>ELIMINADO</strong> el inventario correctamente';
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }

        return [
            'success' => $success,
            'mensaje' => $msg,
        ];
    }

    public function mover_inventario(Request $request)
    {
        $model = InventarioRecepcion::find($request->id);
        return view('adminlte.gestion.postco.ingreso_inventario.forms.mover_inventario', [
            'model' => $model
        ]);
    }

    public function store_movimiento(Request $request)
    {
        try {
            DB::beginTransaction();
            $invOriginal = InventarioRecepcion::find($request->id_inventario);
            if ($invOriginal->disponibles >= $request->mover_tallos) {
                // salida
                $invOriginal->disponibles -= $request->mover_tallos;
                $invOriginal->save();

                $last_orden = DB::table('salidas_recepcion as s')
                    ->join('inventario_recepcion as i', 'i.id_inventario_recepcion', '=', 's.id_inventario_recepcion')
                    ->select(DB::raw('max(s.orden_movimiento) as orden'))
                    ->where('i.id_empresa', $invOriginal->id_empresa)
                    ->get()[0]->orden;
                $next_orden = $last_orden + 1;

                $salidas = new SalidasRecepcion();
                $salidas->id_inventario_recepcion = $invOriginal->id_inventario_recepcion;
                $salidas->id_variedad = $invOriginal->id_variedad;
                $salidas->cambio_bodega = $request->mover_bodega;
                $salidas->cantidad = $request->mover_tallos;
                $salidas->basura = 0;
                $salidas->fecha = $request->mover_fecha;
                $salidas->orden_movimiento = $next_orden;
                $salidas->save();

                $registro = new RegistroMovimientos();
                $registro->id_variedad = $invOriginal->id_variedad;
                $registro->id_empresa = $invOriginal->id_empresa;
                $registro->bodega = $invOriginal->bodega;
                $registro->fecha = $request->mover_fecha;
                $registro->tipo = 'S';
                $registro->concepto = 'MOVIMIENTO';
                $registro->numero = $next_orden;
                $registro->cantidad = $request->mover_tallos;
                $registro->id_usuario = session('id_usuario');
                $registro->descripcion = 'Salida a traves del formulario de movimiento entre bodegas, en el menu Ingreso Inventario: De ' . $invOriginal->bodega . ' a ' . $request->mover_bodega;
                // campos de relacion
                $registro->id_inventario_recepcion = $invOriginal->id_inventario_recepcion;
                $registro->save();

                // ingreso
                $model_inventario = InventarioRecepcion::where('id_variedad', $invOriginal->id_variedad)
                    ->where('fecha', $invOriginal->fecha)
                    ->where('tallos_x_ramo', $invOriginal->tallos_x_ramo)
                    ->where('longitud', $invOriginal->longitud)
                    ->where('id_empresa', $invOriginal->id_empresa)
                    ->where('bodega', $request->mover_bodega)
                    ->first();
                if ($model_inventario == '') {
                    $model_inventario = new InventarioRecepcion();
                    $model_inventario->id_variedad = $invOriginal->id_variedad;
                    $model_inventario->fecha = $invOriginal->fecha;
                    $model_inventario->tallos_x_ramo = $invOriginal->tallos_x_ramo;
                    $model_inventario->ramos = 1;
                    $model_inventario->bodega = $request->mover_bodega;
                    $model_inventario->longitud = $invOriginal->longitud;
                    $model_inventario->disponibles = $request->mover_tallos;
                    $model_inventario->id_empresa = $invOriginal->id_empresa;
                    $model_inventario->save();
                    $id_inventario = DB::table('inventario_recepcion')
                        ->select(DB::raw('max(id_inventario_recepcion) as id'))
                        ->get()[0]->id;
                } else {
                    $model_inventario->disponibles += $request->mover_tallos;
                    $model_inventario->save();
                    $id_inventario = $model_inventario->id_inventario_recepcion;
                }

                $ingreso = new IngresoRecepcion();
                $ingreso->id_variedad = $invOriginal->id_variedad;
                $ingreso->fecha_registro = date('Y-m-d H:i:s');
                $ingreso->fecha = $request->mover_fecha;
                $ingreso->tallos_x_ramo = $invOriginal->tallos_x_ramo;
                $ingreso->ramos = 1;
                $ingreso->bodega = $request->mover_bodega;
                $ingreso->longitud = $invOriginal->longitud;
                $ingreso->id_empresa = $invOriginal->id_empresa;
                $ingreso->tallos = $request->mover_tallos;
                $ingreso->cambio_bodega = $invOriginal->bodega;
                $ingreso->orden_movimiento = $next_orden;
                $ingreso->save();

                $registro = new RegistroMovimientos();
                $registro->id_variedad = $model_inventario->id_variedad;
                $registro->id_empresa = $model_inventario->id_empresa;
                $registro->bodega = $model_inventario->bodega;
                $registro->fecha = $request->mover_fecha;
                $registro->tipo = 'I';
                $registro->concepto = 'MOVIMIENTO';
                $registro->numero = $next_orden;
                $registro->cantidad = $request->mover_tallos;
                $registro->id_usuario = session('id_usuario');
                $registro->descripcion = 'Salida a traves del formulario de movimiento entre bodegas, en el menu Ingreso Inventario: De ' . $invOriginal->bodega . ' a ' . $request->mover_bodega;
                // campos de relacion
                $registro->id_inventario_recepcion = $id_inventario;
                $registro->save();

                $success = true;
                $msg = 'Se ha <strong>GRABADO</strong> la informacion correctamente';

                DB::commit();
            } else {
                DB::rollBack();
                $success = false;
                $msg = '<div class="alert alert-danger text-center">' .
                    '<h3>No hay flor disponible para mover del inventario original</h3>' .
                    '</div>';
            }
        } catch (\Exception $e) {
            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }

        return [
            'success' => $success,
            'mensaje' => $msg,
        ];
    }

    public function admin_bodegas(Request $request)
    {
        $segmentos = Segmento::orderBy('nombre')->get();
        return view('adminlte.gestion.postco.ingreso_inventario.forms.admin_bodegas', [
            'segmentos' => $segmentos
        ]);
    }

    public function update_bodega(Request $request)
    {
        try {
            DB::beginTransaction();
            $segmento = Segmento::find($request->id_segmento);
            $segmento->bodega = $request->bodega;
            $segmento->save();

            $success = true;
            $msg = 'Se ha <strong>GRABADO</strong> la informacion correctamente';

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }

        return [
            'success' => $success,
            'mensaje' => $msg,
        ];
    }

    public function get_orden_compra(Request $request)
    {
        $finca = getFincaActiva();
        $listado = DB::table('proveedor_detalle_orden_compra as pdet')
            ->join('detalle_orden_compra as det', 'det.id_detalle_orden_compra', '=', 'pdet.id_detalle_orden_compra')
            ->join('variedad as v', 'v.id_variedad', '=', 'det.id_variedad')
            ->select(
                'det.id_variedad',
                'v.nombre as var_nombre',
                'v.id_planta',
                DB::raw('sum(pdet.cantidad) as cantidad'),
            )
            ->where('det.id_orden_compra', $request->orden_compra)
            ->where('pdet.id_proveedor', $request->id_proveedor)
            ->groupBy(
                'det.id_variedad',
                'v.nombre',
                'v.id_planta'
            )
            ->orderBy('v.nombre')
            ->get();
        $plantas = DB::table('planta as p')
            ->join('variedad as v', 'v.id_planta', '=', 'p.id_planta')
            ->join('variedad_proveedor as vp', 'vp.id_variedad', '=', 'v.id_variedad')
            ->select('p.*')->distinct()
            ->where('p.id_empresa', $finca)
            ->where('vp.id_proveedor', $request->id_proveedor)
            ->orderBy('p.nombre')
            ->get();
        return view('adminlte.gestion.postco.ingreso_inventario.forms.get_orden_compra', [
            'listado' => $listado,
            'plantas' => $plantas,
        ]);
    }
}
