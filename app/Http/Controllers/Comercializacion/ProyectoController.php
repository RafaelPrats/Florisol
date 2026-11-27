<?php

namespace yura\Http\Controllers\Comercializacion;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use yura\Http\Controllers\Controller;
use yura\Jobs\jobGrabarOrdenFija;
use yura\Jobs\jobStoreProyecto;
use yura\Modelos\CajaProyecto;
use yura\Modelos\CajaProyectoMarcacion;
use yura\Modelos\Cliente;
use yura\Modelos\DatosExportacion;
use yura\Modelos\DetalleCajaProyecto;
use yura\Modelos\DetalleOrdenCompra;
use yura\Modelos\DistribucionReceta;
use yura\Modelos\FincaProveedor;
use yura\Modelos\InventarioRecepcion;
use yura\Modelos\OrdenCompra;
use yura\Modelos\OrdenTrabajo;
use yura\Modelos\OtNacional;
use yura\Modelos\ProveedorDetalleOrdenCompra;
use yura\Modelos\Proyecto;
use yura\Modelos\ProyectoConfirmacion;
use yura\Modelos\RegistroMovimientos;
use yura\Modelos\RenovarOrdenFija;
use yura\Modelos\SalidasRecepcion;
use yura\Modelos\Segmento;
use yura\Modelos\Submenu;
use yura\Modelos\Variedad;

class ProyectoController extends Controller
{
    public function inicio(Request $request)
    {
        $finca = getFincaActiva();
        $clientes = Cliente::where('estado', '=', '1')
            ->where('id_empresa', $finca)
            ->get();
        $segmentos = DB::table('detalle_cliente as dc')
            ->join('cliente as c', 'c.id_cliente', '=', 'dc.id_cliente')
            ->select('dc.segmento')->distinct()
            ->where('dc.estado', '1')
            ->where('c.id_empresa', $finca)
            ->get()->pluck('segmento')->toArray();
        return view('adminlte.gestion.comercializacion.proyectos.inicio', [
            'url' => $request->getRequestUri(),
            'submenu' => Submenu::Where('url', '=', substr($request->getRequestUri(), 1))->get()[0],
            'clientes' => $clientes,
            'segmentos' => $segmentos,
        ]);
    }

    public function listar_reporte(Request $request)
    {
        $finca = getFincaActiva();
        $listado = Proyecto::where('estado', 1)
            ->where('fecha', '>=', $request->desde)
            ->where('fecha', '<=', $request->hasta)
            ->where('id_empresa', $finca);
        if ($request->segmento != 'T')
            $listado = $listado->where('segmento', $request->segmento);
        if ($request->cliente != 'T')
            $listado = $listado->where('id_cliente', $request->cliente);
        if ($request->tipo != 'T')
            $listado = $listado->where('tipo', $request->tipo);
        $listado = $listado->orderBy('packing')
            ->orderBy('fecha')
            ->get();
        $ids_proyectos = [];
        foreach ($listado as $proyecto) {
            $ids_proyectos[] = $proyecto->id_proyecto;
        }

        $ramos_despachados_por_proyecto = [];
        if (count($ids_proyectos) > 0) {
            $detalles_despachados = DB::table('detalle_caja_proyecto as dc')
                ->join('caja_proyecto as cp', 'cp.id_caja_proyecto', '=', 'dc.id_caja_proyecto')
                ->leftJoin('salidas_recepcion as sr', function ($join) {
                    $join->on('sr.id_detalle_caja_proyecto', '=', 'dc.id_detalle_caja_proyecto')
                        ->whereNull('sr.id_ot_nacional')
                        ->whereNotNull('sr.orden_flor_solida')
                        ->where('sr.cantidad', '>', 0);
                })
                ->whereIn('cp.id_proyecto', $ids_proyectos)
                ->select(
                    'cp.id_proyecto',
                    'dc.despachados',
                    'dc.tallos_x_ramo',
                    DB::raw('SUM(COALESCE(sr.cantidad, 0)) as tallos_despachados_directos')
                )
                ->groupBy('cp.id_proyecto', 'dc.id_detalle_caja_proyecto', 'dc.despachados', 'dc.tallos_x_ramo')
                ->get();

            foreach ($detalles_despachados as $detalle) {
                if (!isset($ramos_despachados_por_proyecto[$detalle->id_proyecto])) {
                    $ramos_despachados_por_proyecto[$detalle->id_proyecto] = 0;
                }
                $ramos_directos = $detalle->tallos_x_ramo > 0
                    ? $detalle->tallos_despachados_directos / $detalle->tallos_x_ramo
                    : 0;
                $ramos_despachados_por_proyecto[$detalle->id_proyecto] +=
                    (int) $detalle->despachados + $ramos_directos;
            }
        }

        return view('adminlte.gestion.comercializacion.proyectos.partials.listado', [
            'proyectos' => $listado,
            'ramos_despachados_por_proyecto' => $ramos_despachados_por_proyecto,
        ]);
    }

    public function add_proyecto(Request $request)
    {
        $finca = getFincaActiva();
        $empresaActiva = getConfiguracionEmpresa($finca);
        $segmentos = DB::table('detalle_cliente as dc')
            ->join('cliente as c', 'c.id_cliente', '=', 'dc.id_cliente')
            ->select('dc.segmento')->distinct()
            ->where('dc.estado', '1')
            ->where('c.id_empresa', $finca)
            ->get()->pluck('segmento')->toArray();
        $datos_exportacion = DatosExportacion::where('estado', 1)->get();
        return view('adminlte.gestion.comercializacion.proyectos.forms.add_proyecto', [
            'segmentos' => $segmentos,
            'datos_exportacion' => $datos_exportacion,
            'mostrar_grabar_y_despachar' => strtoupper(trim($empresaActiva->nombre)) != 'FLORISOL',
        ]);
    }

    public function cargar_opciones_orden_fija(Request $request)
    {
        return view(
            'adminlte.gestion.comercializacion.proyectos.forms.inputs_opciones_pedido_fijo',
            [
                'opcion' => $request->opcion
            ]
        );
    }

    public function seleccionar_segmento(Request $request)
    {
        $finca = getFincaActiva();
        $clientes = DB::table('detalle_cliente as dc')
            ->join('cliente as c', 'c.id_cliente', '=', 'dc.id_cliente')
            ->select('dc.*')->distinct()
            ->where('c.id_empresa', $finca)
            ->where('dc.estado', 1)
            ->where('dc.segmento', $request->segmento)
            ->orderBy('dc.nombre')
            ->get();
        $options_cliente = '<option value="">Seleccione</option>';
        foreach ($clientes as $con) {
            $options_cliente .= '<option value="' . $con->id_cliente . '">' . $con->nombre . '</option>';
        }
        return [
            'options_cliente' => $options_cliente,
        ];
    }

    public function seleccionar_cliente(Request $request)
    {
        $finca = getFincaActiva();
        $variedades = [];
        if ($request->usar_especificaciones) {
            $variedades = DB::table('especificaciones as e')
                ->join('variedad as v', 'v.id_variedad', '=', 'e.id_variedad')
                ->select('v.nombre', 'v.id_variedad', 'v.tallos_x_ramo_estandar')->distinct()
                ->where('e.id_cliente', $request->cliente)
                ->orderBy('v.nombre')
                ->get();
            if (count($variedades) > 0) {
                $idsEspecificados = $variedades->pluck('id_variedad')->all();
                $variedadesSinEspecificacion = Variedad::where('estado', 1)
                    ->where('id_empresa', $finca)
                    ->whereNotIn('id_variedad', $idsEspecificados)
                    ->whereNotNull('tallos_x_ramo_estandar')
                    ->where('tallos_x_ramo_estandar', '>', 0)
                    ->orderBy('nombre')
                    ->get();
                $variedades = $variedades->merge($variedadesSinEspecificacion)
                    ->sortBy('nombre')
                    ->values();
            }
        }
        if (count($variedades) == 0 || !$request->usar_especificaciones) {
            $variedades = Variedad::where('estado', 1)
                //->where('receta', 1)
                ->where('id_empresa', $finca)
                ->orderBy('nombre')
                ->get();
        }
        $options_variedades = '<option>Seleccione...</option>';
        foreach ($variedades as $var) {
            $options_variedades .= '<option value="' . $var->id_variedad . '">' . $var->nombre . '</option>';
        }

        $consignatarios = DB::table('cliente_consignatario as cc')
            ->join('consignatario as c', 'c.id_consignatario', '=', 'cc.id_consignatario')
            ->select('c.nombre', 'cc.id_consignatario')->distinct()
            ->where('c.estado', 1)
            ->where('cc.id_cliente', $request->cliente)
            ->orderBy('c.nombre')
            ->get();
        $options_consignatario = '';
        foreach ($consignatarios as $con) {
            $options_consignatario .= '<option value="' . $con->id_consignatario . '">' . $con->nombre . '</option>';
        }

        $options_agencia = '';
        $agencias_cliente = DB::table('cliente_agenciacarga as ca')
            ->join('agencia_carga as a', 'a.id_agencia_carga', '=', 'ca.id_agencia_carga')
            ->select('a.nombre', 'ca.id_agencia_carga')->distinct()
            ->where('a.estado', 1)
            ->where('ca.id_cliente', $request->cliente)
            ->orderBy('a.nombre')
            ->get();
        foreach ($agencias_cliente as $age) {
            $options_agencia .= '<option value="' . $age->id_agencia_carga . '">' . $age->nombre . '</option>';
        }
        $agencias = DB::table('agencia_carga as a')
            ->select('a.nombre', 'a.id_agencia_carga')->distinct()
            ->where('a.estado', 1)
            ->whereNotIn('a.id_agencia_carga', $agencias_cliente->pluck('id_agencia_carga')->toArray())
            ->orderBy('a.nombre')
            ->get();
        foreach ($agencias as $age) {
            $options_agencia .= '<option value="' . $age->id_agencia_carga . '">' . $age->nombre . '</option>';
        }
        return [
            'options_consignatario' => $options_consignatario,
            'options_agencia' => $options_agencia,
            'options_variedades' => $options_variedades,
        ];
    }

    public function form_combos_seleccionar_receta(Request $request)
    {
        $usarEspecificaciones = filter_var(
            $request->input('usar_especificaciones', true),
            FILTER_VALIDATE_BOOLEAN
        );
        $especificaciones = $usarEspecificaciones
            ? DB::table('especificaciones')
                ->where('id_cliente', $request->cliente)
                ->where('id_variedad', $request->receta)
                ->get()
            : collect();
        $options_tipo_caja = '';
        $options_ramos_x_caja = '';
        $options_tallos_x_ramo = '';
        $options_longitud = '';
        $options_precio = '';
        $tipo_caja = '';
        foreach ($especificaciones as $pos => $esp) {
            $options_tipo_caja .= '<option value="' . $esp->tipo_caja . '">' . $esp->tipo_caja . '</option>';
            $options_ramos_x_caja .= '<option value="' . $esp->ramos_x_caja . '">' . $esp->ramos_x_caja . '</option>';
            $options_tallos_x_ramo .= '<option value="' . $esp->tallos_x_ramo . '">' . $esp->tallos_x_ramo . '</option>';
            $options_longitud .= '<option value="' . $esp->longitud . '">' . $esp->longitud . '</option>';
            $options_precio .= '<option value="' . $esp->precio . '">' . $esp->precio . '</option>';
            if ($pos == 0)
                $tipo_caja = $esp->tipo_caja;
        }
        $tallos_x_ramo_receta = DB::table('detalle_receta')
            ->select(DB::raw('sum(unidades) as cantidad'))
            ->where('id_variedad', $request->receta)
            ->where('defecto', 1)
            ->get()[0]->cantidad;
        $variedad = Variedad::find($request->receta);
        $tallos_x_ramo_estandar = $variedad && (int) $variedad->tallos_x_ramo_estandar > 0
            ? (int) $variedad->tallos_x_ramo_estandar
            : null;
        $tallos_x_ramo = $tallos_x_ramo_estandar !== null
            ? $tallos_x_ramo_estandar
            : ($tallos_x_ramo_receta > 0 ? $tallos_x_ramo_receta : null);
        $cliente = Cliente::find($request->cliente);
        $inventario = getTotalInventarioByVariedadSegmento($request->receta, $cliente->detalle()->segmento);
        return [
            'especificaciones' => $especificaciones,
            'tipo_caja' => $tipo_caja,
            'options_tipo_caja' => $options_tipo_caja,
            'options_ramos_x_caja' => $options_ramos_x_caja,
            'options_tallos_x_ramo' => $options_tallos_x_ramo,
            'options_longitud' => $options_longitud,
            'options_precio' => $options_precio,
            'tallos_x_ramo' => $tallos_x_ramo,
            'tallos_x_ramo_estandar' => $tallos_x_ramo_estandar,
            'inventario' => $inventario,
        ];
    }

    public function agregar_combos_pedido(Request $request)
    {
        $detalles_combo = [];
        foreach (json_decode($request->data) as $d) {
            $detalles_combo[] = [
                'receta' => Variedad::find($d->receta),
                'longitud' => $d->longitud,
                'ramos_x_caja' => $d->ramos_x_caja,
                'tallos_x_ramos' => $d->tallos_x_ramos,
                'precio' => $d->precio,
            ];
        }
        return view('adminlte.gestion.comercializacion.proyectos.forms._agregar_combos_pedido', [
            'piezas' => $request->piezas,
            'caja' => $request->caja,
            'celdas_marcaciones' => json_decode($request->celdas_marcaciones),
            'detalles_combo' => $detalles_combo,
            'form_cant_detalles' => $request->form_cant_detalles,
        ]);
    }

    public function store_proyecto(Request $request)
    {
        $faltantesDespacho = [];
        try {
            DB::beginTransaction();
            $finca = getFincaActiva();
            $renovacion = '';
            if ($request->tipo == 'SO') {
                $fechas = [];
                if ($request->fecha['opcion_pedido_fijo'] == 1 || $request->fecha['opcion_pedido_fijo'] == 2) {
                    $f = $request->fecha['desde'];
                    while ($f <= $request->fecha['hasta']) {
                        if ($request->fecha['opcion_pedido_fijo'] == 1 && date('N', strtotime($f)) == $request->fecha['dia_semana'])
                            $fechas[] = $f;

                        if ($request->fecha['opcion_pedido_fijo'] == 2 && substr($f, 8, 2) == $request->fecha['dia_mes'])
                            $fechas[] = $f;
                        $f = opDiasFecha('+', 1, $f);
                    }
                    if ($request->fecha['intervalo'] == 2) {
                        foreach ($fechas as $pos => $f) {
                            if ($pos % 2 == 1)
                                unset($fechas[$pos]);
                        }
                    }
                    $renovacion = [
                        'renovar' => $request->fecha['renovar'],
                        'intervalo' => $request->fecha['intervalo'] == 1 ? 7 : 14
                    ];
                } else {
                    $fechas = $request->fecha['fechas'];
                }
                $fecha = $fechas[0];
            } else {
                $fecha = $request->fecha;
            }

            // NUEVO PROYECTO
            $proyecto = new Proyecto();
            $proyecto->id_cliente = $request->cliente;
            if ($request->tipo == 'SO') {
                $numeroOrdenFija = DB::table('proyecto')
                    ->select(DB::raw('max(orden_fija) as cantidad'))
                    ->get()[0]->cantidad;
                $numeroOrdenFija = $numeroOrdenFija != '' ? ($numeroOrdenFija + 1) : 1;
                $proyecto->orden_fija = $numeroOrdenFija;
            }
            $proyecto->id_empresa = $finca;
            $proyecto->fecha = $fecha;
            $proyecto->tipo = $request->tipo;
            $proyecto->segmento = $request->segmento;
            $proyecto->id_consignatario = $request->consignatario;
            $proyecto->id_agencia_carga = $request->agencia;
            $proyecto->save();
            $proyecto->id_proyecto = DB::table('proyecto')
                ->select(DB::raw('max(id_proyecto) as id'))
                ->get()[0]->id;

            foreach (json_decode($request->detalles_pedido) as $det_ped) {
                // NUEVA CAJA PROYECTO
                $caja = new CajaProyecto();
                $caja->id_proyecto = $proyecto->id_proyecto;
                $caja->cantidad = $det_ped->piezas;
                $caja->tipo_caja = $det_ped->caja;
                $caja->save();
                $caja->id_caja_proyecto = DB::table('caja_proyecto')
                    ->select(DB::raw('max(id_caja_proyecto) as id'))
                    ->get()[0]->id;
                foreach ($det_ped->detalles_combo as $det_caj) {
                    // NUEVO DETALLE CAJA PROYECTO
                    $detalle = new DetalleCajaProyecto();
                    $detalle->id_caja_proyecto = $caja->id_caja_proyecto;
                    $detalle->id_variedad = $det_caj->receta;
                    $detalle->ramos_x_caja = $det_caj->ramos_x_caja;
                    $detalle->tallos_x_ramo = $det_caj->tallos_x_ramos;
                    $detalle->precio = $det_caj->precio_ped;
                    $detalle->longitud_ramo = $det_caj->longitud;
                    $detalle->save();
                    $detalle->id_detalle_caja_proyecto = DB::table('detalle_caja_proyecto')
                        ->select(DB::raw('max(id_detalle_caja_proyecto) as id'))
                        ->get()[0]->id;

                    $variedad = $detalle->variedad;
                    if ($request->liquidar && !$variedad->receta) {
                        if ($fecha >= '2026-09-17') {
                            // DESPACHAR SOLIDOS
                            $return = $this->despachar_ramos_solidos($detalle, $variedad, $proyecto);
                            if ($return['success'] == false) {
                                DB::rollBack();

                                return [
                                    'success' => false,
                                    'mensaje' => $return['mensaje'],
                                ];
                            }
                            if ($return['tallos_pendientes'] > 0) {
                                $faltantesDespacho[] = [
                                    'variedad' => $variedad->nombre,
                                    'tallos' => $return['tallos_pendientes'],
                                    'ramos' => $return['ramos_pendientes'],
                                ];
                            }
                        } else {
                            DB::rollBack();
                            $success = false;
                            $msg = '<div class="alert alert-danger text-center">' .
                                '<h4>No esta permitido usar esta funcion para pedidos previos al 15 de Sept 2026</h4>' .
                                '</div>';

                            return [
                                'success' => $success,
                                'mensaje' => $msg,
                            ];
                        }
                    }

                    $getDetallesReceta = Variedad::find($det_caj->receta)->getDetallesReceta();
                    foreach ($getDetallesReceta as $det_receta) {
                        $dist_receta = new DistribucionReceta();
                        $dist_receta->id_detalle_caja_proyecto = $detalle->id_detalle_caja_proyecto;
                        $dist_receta->id_variedad = $det_receta->id_item;
                        $dist_receta->unidades = $det_receta->unidades;
                        $dist_receta->longitud = $detalle->longitud_ramo;
                        $dist_receta->save();
                    }
                }
                foreach ($det_ped->valores_marcaciones as $marcacion) {
                    // NUEVA CAJA PROYECTO MARCACION
                    if ($marcacion->valor_marcacion != '') {
                        $caja_marcacion = new CajaProyectoMarcacion();
                        $caja_marcacion->id_caja_proyecto = $caja->id_caja_proyecto;
                        $caja_marcacion->id_dato_exportacion = $marcacion->id_marcacion;
                        $caja_marcacion->valor = $marcacion->valor_marcacion;
                        $caja_marcacion->save();
                    }
                }
            }

            $msg = 'Se ha <b>GRABADO</b> el pedido correctamente';
            /* CREAR EL RESTO DE LA ORDEN FIJA */
            if ($request->tipo == 'SO') {
                dump('* CREAR EL RESTO DE LA ORDEN FIJA *');
                $msg = 'Se esta <b>CREANDO</b> la orden fija en un segundo plano';
                foreach ($fechas as $pos => $f) {
                    if ($pos > 0) {
                        jobGrabarOrdenFija::dispatch($proyecto->id_proyecto, $f)->onQueue('grabar_orden_fija')->onConnection('database');
                    }
                }

                /* CREAR RENOVACION */
                if ($renovacion['renovar'] == true) {
                    $model_renovar = new RenovarOrdenFija();
                    $model_renovar->orden_fija = $numeroOrdenFija;
                    $model_renovar->renovacion = $renovacion['intervalo'];
                    $model_renovar->save();
                }
            }
            if (count($faltantesDespacho) > 0) {
                $msg .= '<br><br><b>Despacho parcial:</b> el pedido se guardó, pero quedaron cantidades pendientes de inventario:<ul>';
                foreach ($faltantesDespacho as $faltante) {
                    $msg .= '<li>' . e($faltante['variedad']) . ': ' .
                        number_format($faltante['ramos']) . ' ramo(s) (' .
                        number_format($faltante['tallos']) . ' tallos) pendientes.</li>';
                }
                $msg .= '</ul>';
            }
            /*jobStoreProyecto::dispatch(
            $request->all(),
            session('id_usuario'),
            \Request::ip(),
            $finca
        )->onQueue('store_proyecto')->onConnection('database');*/

            $notificaciones = $finca == 2
                ? $this->notificacionesWhatsappPedido($proyecto)
                : [];

            $success = true;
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
            'notificar_fincas' => isset($finca) && $finca == 2,
            'notificaciones' => isset($notificaciones) ? $notificaciones : [],
        ];
    }

    private function notificacionesWhatsappPedido($proyecto)
    {
        $urlBase = url('confirmar_proyecto') . '/';
        $notificaciones = [];
        $fincas = FincaProveedor::where('estado', 1)->orderBy('nombre')->get();

        foreach ($fincas as $finca) {
            $enlaceFinca = $urlBase . '?' . http_build_query([
                'p' => $proyecto->id_proyecto,
                'f' => $finca->id_finca_proveedor,
            ]);
            foreach (explode('|', $finca->telefonos) as $telefono) {
                $telefono = $this->telefonoWhatsapp($telefono);
                if ($telefono == '') {
                    continue;
                }

                $mensaje = 'Nuevo pedido #' . $proyecto->id_proyecto .
                    "\nFecha de entrega: " . $proyecto->fecha .
                    "\n\nRevise y confirme el pedido aquí:\n" . $enlaceFinca;
                $notificaciones[] = [
                    'finca' => $finca->nombre,
                    'telefono' => '+' . $telefono,
                    'url' => 'https://wa.me/' . $telefono . '?text=' . rawurlencode($mensaje),
                ];
            }
        }

        return $notificaciones;
    }

    private function telefonoWhatsapp($telefono)
    {
        $telefono = preg_replace('/\D/', '', trim($telefono));
        if (strlen($telefono) == 10 && substr($telefono, 0, 2) == '09') {
            return '593' . substr($telefono, 1);
        }
        if (strlen($telefono) == 12 && substr($telefono, 0, 4) == '5939') {
            return $telefono;
        }

        return '';
    }

    private function despachar_ramos_solidos($det_caja, $variedad, $proyecto)
    {
        $finca = getFincaActiva();
        $segmento = Segmento::where('nombre', $proyecto->segmento)->first();
        $bodega = $segmento != '' ? $segmento->bodega : '';
        $caja_proyecto = $det_caja->caja_proyecto;
        $ramosSolicitados = (int) $caja_proyecto->cantidad * (int) $det_caja->ramos_x_caja;
        $tallosPorRamo = (int) $det_caja->tallos_x_ramo;
        if ($ramosSolicitados < 0 || $tallosPorRamo <= 0) {
            return [
                'success' => false,
                'mensaje' => 'No se pudo despachar la flor: la cantidad de ramos o tallos por ramo no es válida.',
            ];
        }

        $last_orden = DB::table('salidas_recepcion as s')
            ->join('inventario_recepcion as i', 'i.id_inventario_recepcion', '=', 's.id_inventario_recepcion')
            ->select(DB::raw('max(s.orden_flor_solida) as orden'))
            ->where('i.id_empresa', $finca)
            ->get()[0]->orden;
        $last_orden++;

        $inventarios = InventarioRecepcion::where('disponibles', '>', 0)
            ->where('id_variedad', $variedad->id_variedad)
            ->where('id_empresa', $finca)
            ->where('bodega', $bodega)
            ->orderBy('fecha')
            ->orderBy('id_inventario_recepcion')
            ->lockForUpdate()
            ->get();
        $inventariosElegibles = [];
        $totalInventario = 0;
        foreach ($inventarios as $inventario) {
            $fecha_desde = $inventario->fecha;
            $fecha_hasta = opDiasFecha('+', $variedad->dias_rotacion_recepcion, $inventario->fecha);
            if ($proyecto->fecha >= $fecha_desde && $proyecto->fecha <= $fecha_hasta) {
                $inventariosElegibles[] = $inventario;
                $totalInventario += (int) $inventario->disponibles;
            }
        }

        $tallosSolicitados = $ramosSolicitados * $tallosPorRamo;
        $ramosDespachados = min($ramosSolicitados, (int) floor($totalInventario / $tallosPorRamo));
        $tallosADespachar = $ramosDespachados * $tallosPorRamo;
        $tallosRestantes = $tallosADespachar;

        foreach ($inventariosElegibles as $inventario) {
            if ($tallosRestantes <= 0) {
                break;
            }

            $usados = min((int) $inventario->disponibles, $tallosRestantes);
            if ($usados <= 0) {
                continue;
            }

            $inventario->disponibles -= $usados;
            $inventario->save();

            $salida = new SalidasRecepcion();
            $salida->id_inventario_recepcion = $inventario->id_inventario_recepcion;
            $salida->id_detalle_caja_proyecto = $det_caja->id_detalle_caja_proyecto;
            $salida->id_variedad = $det_caja->id_variedad;
            $salida->fecha = hoy();
            $salida->cantidad = $usados;
            $salida->basura = 0;
            $salida->orden_flor_solida = $last_orden;
            $salida->save();

            $registro = new RegistroMovimientos();
            $registro->id_variedad = $det_caja->id_variedad;
            $registro->id_empresa = $finca;
            $registro->bodega = $bodega;
            $registro->fecha = hoy();
            $registro->tipo = 'S';
            $registro->concepto = 'FLOR_SOLIDA';
            $registro->numero = $last_orden;
            $registro->cantidad = $usados;
            $registro->id_usuario = session('id_usuario');
            $registro->descripcion = 'Despacho a traves del boton GRABAR Y DESPACHAR del formulario de pedidos. ' .
                'Pedido #' . $proyecto->id_proyecto . '; salida de ' . number_format($usados) . ' tallos.' .
                ($tallosADespachar < $tallosSolicitados
                    ? ' Despacho parcial del detalle: se solicitaron ' .
                    number_format($tallosSolicitados) . ' tallos.'
                    : '');
            $registro->id_inventario_recepcion = $inventario->id_inventario_recepcion;
            $registro->id_detalle_caja_proyecto = $det_caja->id_detalle_caja_proyecto;
            $registro->save();

            $tallosRestantes -= $usados;
        }

        $det_caja->armados = (int) $det_caja->armados + $ramosDespachados;
        $det_caja->save();

        return [
            'success' => true,
            'mensaje' => 'OK',
            'tallos_solicitados' => $tallosSolicitados,
            'tallos_despachados' => $tallosADespachar,
            'tallos_pendientes' => $tallosSolicitados - $tallosADespachar,
            'ramos_pendientes' => $ramosSolicitados - $ramosDespachados,
        ];
    }

    public function editar_proyecto(Request $request)
    {
        $finca = getFincaActiva();
        $proyecto = Proyecto::find($request->id);
        $datos_exportacion = DatosExportacion::where('estado', 1)->get();

        /*$query_variedades = DB::table('especificaciones as e')
            ->join('variedad as v', 'v.id_variedad', '=', 'e.id_variedad')
            ->select('v.nombre', 'e.id_variedad')->distinct()
            ->where('e.id_cliente', $proyecto->id_cliente)
            ->orderBy('v.nombre')
            ->get();
        if (count($query_variedades) == 0) {
            $query_variedades = Variedad::where('estado', 1)
                //->where('receta', 1)
                ->where('id_empresa', $finca)
                ->orderBy('nombre')
                ->get();
        }*/

        $query_variedades = Variedad::where('estado', 1)
            //->where('receta', 1)
            ->where('id_empresa', $finca)
            ->orderBy('nombre')
            ->get();
        $options_variedades = '<option>Seleccione...</option>';
        foreach ($query_variedades as $var) {
            $options_variedades .= '<option value="' . $var->id_variedad . '">' . $var->nombre . '</option>';
        }
        return view('adminlte.gestion.comercializacion.proyectos.forms.editar_proyecto', [
            'datos_exportacion' => $datos_exportacion,
            'variedades' => $query_variedades,
            'options_variedades' => $options_variedades,
            'proyecto' => $proyecto,
        ]);
    }

    public function update_proyecto(Request $request)
    {
        try {
            DB::beginTransaction();
            $proyecto = Proyecto::find($request->id);
            $detalles_pedido = json_decode($request->detalles_pedido);
            if (!is_array($detalles_pedido)) {
                DB::rollBack();
                return [
                    'success' => false,
                    'mensaje' => 'No se pudieron validar los detalles del pedido.',
                ];
            }
            $ids_detalles_conservados = [];
            foreach ($detalles_pedido as $det_ped) {
                foreach (isset($det_ped->detalles_combo) ? $det_ped->detalles_combo : [] as $det_caj) {
                    if (!empty($det_caj->id_detalle_caja_proyecto)) {
                        $ids_detalles_conservados[] = $det_caj->id_detalle_caja_proyecto;
                    }
                }
            }
            $detalles_armados = $this->detallesArmadosPorEliminar(
                $proyecto->id_proyecto,
                $ids_detalles_conservados
            );
            if (count($detalles_armados) > 0 && (int) $request->input('confirmar_armados', 0) !== 1) {
                DB::rollBack();
                return [
                    'success' => false,
                    'requiere_confirmacion' => true,
                    'mensaje' => $this->mensajeConfirmarRemocionArmados($proyecto, $detalles_armados, 'modificar'),
                ];
            }
            if (count($detalles_armados) > 0) {
                $this->anotarMovimientosArmados($proyecto, $detalles_armados, 'PEDIDO MODIFICADO');
            }

            //$proyecto->id_cliente = $request->cliente;
            $proyecto->fecha = $request->fecha;
            $proyecto->tipo = $request->tipo;
            $proyecto->segmento = $request->segmento;
            $proyecto->id_consignatario = $request->consignatario;
            $proyecto->id_agencia_carga = $request->agencia;
            $proyecto->save();

            $cajas_actuales = '';
            foreach ($detalles_pedido as $pos_det => $det_ped) {
                if ($det_ped->id_caja_proyecto != '') {
                    // CAJA PROYECTO EXISTENTE
                    $caja = CajaProyecto::find($det_ped->id_caja_proyecto);
                } else {
                    // NUEVA CAJA PROYECTO
                    $caja = new CajaProyecto();
                    $caja->id_proyecto = $proyecto->id_proyecto;
                }
                $caja->cantidad = $det_ped->piezas;
                $caja->tipo_caja = $det_ped->caja;
                $caja->save();
                if ($det_ped->id_caja_proyecto == '') {
                    $caja->id_caja_proyecto = DB::table('caja_proyecto')
                        ->select(DB::raw('max(id_caja_proyecto) as id'))
                        ->get()[0]->id;
                }
                foreach ($det_ped->detalles_combo as $det_caj) {
                    $isCambioReceta = false;
                    if ($det_caj->id_detalle_caja_proyecto != '') {
                        // DETALLE CAJA PROYECTO EXISTENTE
                        $detalle = DetalleCajaProyecto::find($det_caj->id_detalle_caja_proyecto);
                        $isNuevo = false;
                        if ($det_caj->receta != $detalle->id_variedad)
                            $isCambioReceta = true;

                        $variedad = $detalle->variedad;
                        if ($variedad->receta == 0 && $detalle->armados > 0 && $detalle->id_variedad != $det_caj->receta) {
                            // es flor solida con ramos armados y hay cambio de variedad
                            DB::rollBack();
                            $success = false;
                            $msg = '<div class="alert alert-warning text-center">' .
                                '<h4><i class="fa fa-fw fa-exclamation-triangle"></i>Ya existen ramos armados para la flor: <b>' . $variedad->nombre . '</b>, debe devolver dichos ramos antes de cambiar de flor</h4>' .
                                '</div>';

                            return [
                                'success' => $success,
                                'mensaje' => $msg,
                            ];
                        }
                    } else {
                        // NUEVO DETALLE CAJA PROYECTO
                        $detalle = new DetalleCajaProyecto();
                        $detalle->id_caja_proyecto = $caja->id_caja_proyecto;
                        $isNuevo = true;
                    }
                    $detalle->id_variedad = $det_caj->receta;
                    $detalle->ramos_x_caja = $det_caj->ramos_x_caja;
                    $detalle->tallos_x_ramo = $det_caj->tallos_x_ramos;
                    $detalle->precio = $det_caj->precio_ped;
                    $detalle->longitud_ramo = $det_caj->longitud;
                    $detalle->save();

                    if ($isNuevo) {
                        $detalle->id_detalle_caja_proyecto = DB::table('detalle_caja_proyecto')
                            ->select(DB::raw('max(id_detalle_caja_proyecto) as id'))
                            ->get()[0]->id;

                        $getDetallesReceta = Variedad::find($det_caj->receta)->getDetallesReceta();
                        foreach ($getDetallesReceta as $det_receta) {
                            $dist_receta = new DistribucionReceta();
                            $dist_receta->id_detalle_caja_proyecto = $detalle->id_detalle_caja_proyecto;
                            $dist_receta->id_variedad = $det_receta->id_item;
                            $dist_receta->unidades = $det_receta->unidades;
                            $dist_receta->longitud = $detalle->longitud_ramo;
                            $dist_receta->save();
                        }
                    } elseif ($isCambioReceta) {
                        DB::select('delete from distribucion_receta where id_detalle_caja_proyecto = ' . $detalle->id_detalle_caja_proyecto);

                        $getDetallesReceta = Variedad::find($detalle->id_variedad)->getDetallesReceta();
                        foreach ($getDetallesReceta as $det_receta) {
                            $dist_receta = new DistribucionReceta();
                            $dist_receta->id_detalle_caja_proyecto = $detalle->id_detalle_caja_proyecto;
                            $dist_receta->id_variedad = $det_receta->id_item;
                            $dist_receta->unidades = $det_receta->unidades;
                            $dist_receta->longitud = $detalle->longitud_ramo;
                            $dist_receta->save();
                        }
                    }
                }
                DB::select('delete from caja_proyecto_marcacion where id_caja_proyecto = ' . $caja->id_caja_proyecto);
                foreach ($det_ped->valores_marcaciones as $marcacion) {
                    // NUEVA CAJA PROYECTO MARCACION
                    if ($marcacion->valor_marcacion != '') {
                        $caja_marcacion = new CajaProyectoMarcacion();
                        $caja_marcacion->id_caja_proyecto = $caja->id_caja_proyecto;
                        $caja_marcacion->id_dato_exportacion = $marcacion->id_marcacion;
                        $caja_marcacion->valor = $marcacion->valor_marcacion;
                        $caja_marcacion->save();
                    }
                }
                if ($pos_det == 0)
                    $cajas_actuales = $caja->id_caja_proyecto;
                else
                    $cajas_actuales .= ', ' . $caja->id_caja_proyecto;
            }
            DB::select('delete from caja_proyecto where id_proyecto = ' . $proyecto->id_proyecto . ' and id_caja_proyecto not in (' . $cajas_actuales . ')');
            bitacora('proyecto', $proyecto->id_proyecto, 'U', 'ACTUALIZAR PEDIDO');

            DB::commit();
            $success = true;
            $msg = 'Se ha <strong>MODIFICADO</strong> el pedido correctamente';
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

    public function copiar_pedido(Request $request)
    {
        $pedido = Proyecto::find($request->pedido);
        return view('adminlte.gestion.comercializacion.proyectos.forms.copiar_pedido', [
            'pedido' => $pedido,
        ]);
    }

    public function store_copiar_pedido(Request $request)
    {
        try {
            $pedOriginal = Proyecto::find($request->id_ped);
            foreach (json_decode($request->data) as $d) {
                DB::beginTransaction();
                // NUEVO PROYECTO
                $proyecto = new Proyecto();
                $proyecto->id_empresa = $pedOriginal->id_empresa;
                $proyecto->id_cliente = $pedOriginal->id_cliente;
                $proyecto->segmento = $pedOriginal->segmento;
                $proyecto->fecha = $d;
                $proyecto->tipo = 'OM';
                $proyecto->id_consignatario = $pedOriginal->id_consignatario;
                $proyecto->id_agencia_carga = $pedOriginal->id_agencia_carga;
                $proyecto->save();
                $proyecto->id_proyecto = DB::table('proyecto')
                    ->select(DB::raw('max(id_proyecto) as id'))
                    ->get()[0]->id;

                foreach ($pedOriginal->cajas as $det_ped) {
                    // NUEVA CAJA PROYECTO
                    $caja = new CajaProyecto();
                    $caja->id_proyecto = $proyecto->id_proyecto;
                    $caja->cantidad = $det_ped->cantidad;
                    $caja->tipo_caja = $det_ped->tipo_caja;
                    $caja->save();
                    $caja->id_caja_proyecto = DB::table('caja_proyecto')
                        ->select(DB::raw('max(id_caja_proyecto) as id'))
                        ->get()[0]->id;
                    foreach ($det_ped->detalles as $det_caj) {
                        // NUEVO DETALLE CAJA PROYECTO
                        $detalle = new DetalleCajaProyecto();
                        $detalle->id_caja_proyecto = $caja->id_caja_proyecto;
                        $detalle->id_variedad = $det_caj->id_variedad;
                        $detalle->ramos_x_caja = $det_caj->ramos_x_caja;
                        $detalle->tallos_x_ramo = $det_caj->tallos_x_ramo;
                        $detalle->precio = $det_caj->precio;
                        $detalle->longitud_ramo = $det_caj->longitud_ramo;
                        $detalle->save();
                        $detalle->id_detalle_caja_proyecto = DB::table('detalle_caja_proyecto')
                            ->select(DB::raw('max(id_detalle_caja_proyecto) as id'))
                            ->get()[0]->id;

                        $getDetallesReceta = Variedad::find($det_caj->id_variedad)->getDetallesReceta();
                        foreach ($getDetallesReceta as $det_receta) {
                            $dist_receta = new DistribucionReceta();
                            $dist_receta->id_detalle_caja_proyecto = $detalle->id_detalle_caja_proyecto;
                            $dist_receta->id_variedad = $det_receta->id_item;
                            $dist_receta->unidades = $det_receta->unidades;
                            $dist_receta->longitud = $detalle->longitud_ramo;
                            $dist_receta->save();
                        }
                    }
                    foreach ($det_ped->marcaciones as $marcacion) {
                        // NUEVA CAJA PROYECTO MARCACION
                        if ($marcacion->valor != '') {
                            $caja_marcacion = new CajaProyectoMarcacion();
                            $caja_marcacion->id_caja_proyecto = $caja->id_caja_proyecto;
                            $caja_marcacion->id_dato_exportacion = $marcacion->id_dato_exportacion;
                            $caja_marcacion->valor = $marcacion->valor;
                            $caja_marcacion->save();
                        }
                    }
                }
                DB::commit();
            }

            $success = true;
            $msg = 'Se ha <b>COPIADO</b> el pedido correctamente';
        } catch (\Exception $e) {

            DB::rollBack();
            $success = false;
            $msg = '<div class="alert alert-danger text-center">' .
                '<p> Ha ocurrido un problema al guardar la informacion al sistema</p>' .
                '<p>' . $e->getMessage() . ' ' . $e->getFile() . ' ' . $e->getLine() . '</p>'
                . '</div>';
        }
        return [
            'mensaje' => $msg,
            'success' => $success,
        ];
    }

    public function delete_pedido(Request $request)
    {
        try {
            DB::beginTransaction();
            $proyecto = Proyecto::find($request->id);
            if (count($proyecto->confirmaciones) == 0) {
                if (count($proyecto->ordenes_compra) == 0) {
                    $detalles_armados = $this->detallesArmadosPorEliminar($proyecto->id_proyecto);
                    if (count($detalles_armados) > 0 && (int) $request->input('confirmar_armados', 0) !== 1) {
                        DB::rollBack();
                        return [
                            'success' => false,
                            'requiere_confirmacion' => true,
                            'mensaje' => $this->mensajeConfirmarRemocionArmados(
                                $proyecto,
                                $detalles_armados,
                                'cancelar'
                            ),
                        ];
                    }
                    if (count($detalles_armados) > 0) {
                        $this->anotarMovimientosArmados($proyecto, $detalles_armados, 'PEDIDO CANCELADO');
                    }
                    $proyecto->delete();
                    bitacora('proyecto', $proyecto->id_proyecto, 'D', 'ELIMINAR PEDIDO');

                    DB::commit();
                    $success = true;
                    $msg = 'Se ha <b>CANCELADO</b> el pedido correctamente';
                } else {
                    DB::rollBack();
                    $success = false;
                    $msg = '<div class="alert alert-danger text-center">' .
                        '<h3>No se puede eliminar este pedido porque tiene una <b>ORDEN DE COMPRA</b> generada</h3>' .
                        '</div>';
                }
            } else {
                DB::rollBack();
                $success = false;
                $msg = '<div class="alert alert-danger text-center">' .
                    '<h3>No se puede eliminar este pedido porque tiene <b>DOCUMENTOS</b> confirmados por las fincas</h3>' .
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

    private function detallesArmadosPorEliminar($id_proyecto, $ids_conservados = [])
    {
        $query = DB::table('detalle_caja_proyecto as dc')
            ->join('caja_proyecto as cp', 'cp.id_caja_proyecto', '=', 'dc.id_caja_proyecto')
            ->join('variedad as v', 'v.id_variedad', '=', 'dc.id_variedad')
            ->where('cp.id_proyecto', $id_proyecto)
            ->where('dc.armados', '>', 0)
            ->where('v.receta', 0)
            ->select(
                'dc.id_detalle_caja_proyecto',
                'dc.armados',
                'dc.tallos_x_ramo',
                'dc.longitud_ramo',
                'v.nombre as variedad',
                'cp.tipo_caja'
            );

        if (count($ids_conservados) > 0) {
            $query->whereNotIn('dc.id_detalle_caja_proyecto', $ids_conservados);
        }

        return $query->get();
    }

    private function mensajeConfirmarRemocionArmados($proyecto, $detalles, $accion)
    {
        $cliente = DB::table('detalle_cliente')
            ->where('id_cliente', $proyecto->id_cliente)
            ->where('estado', 1)
            ->value('nombre');
        $cliente = $cliente ?: 'Cliente #' . $proyecto->id_cliente;
        $items = [];

        foreach ($detalles as $detalle) {
            $tallos = $detalle->armados * $detalle->tallos_x_ramo;
            $items[] = '<li><b>' . e($detalle->variedad) . '</b>, caja ' . e($detalle->tipo_caja) .
                ': ' . number_format($detalle->armados) . ' ramos (' . number_format($tallos) .
                ' tallos), longitud ' . e($detalle->longitud_ramo) . ' cm.</li>';
        }

        return '<div class="alert alert-warning">' .
            '<p>El pedido tiene flores sólidas armadas asociadas al inventario. Si continúa con la ' .
            e($accion) . ', se eliminará su relación con el pedido, pero la salida original se conservará ' .
            'y no se devolverá inventario automáticamente.</p>' .
            '<p><b>Pedido:</b> #' . e($proyecto->id_proyecto) . ' — ' . e($cliente) .
            ' — ' . e($proyecto->fecha) . '</p><ul>' . implode('', $items) . '</ul>' .
            '<p>El sistema dejará esta información en la descripción del movimiento.</p></div>';
    }

    private function anotarMovimientosArmados($proyecto, $detalles, $accion)
    {
        $cliente = DB::table('detalle_cliente')
            ->where('id_cliente', $proyecto->id_cliente)
            ->where('estado', 1)
            ->value('nombre');
        $cliente = $cliente ?: 'Cliente #' . $proyecto->id_cliente;
        $fecha_registro = date('Y-m-d H:i:s');
        $id_usuario = session('id_usuario', -1);

        foreach ($detalles as $detalle) {
            $tallos = $detalle->armados * $detalle->tallos_x_ramo;
            $nota = $accion . ' #' . $proyecto->id_proyecto .
                ' (' . $fecha_registro . ', usuario ' . $id_usuario . ')' .
                '; cliente ' . $cliente . '; fecha del pedido ' . $proyecto->fecha .
                '; caja ' . $detalle->tipo_caja . '; flor ' . $detalle->variedad .
                '; longitud ' . $detalle->longitud_ramo . ' cm; ' . $detalle->armados .
                ' ramos armados (' . $tallos . ' tallos).';

            $movimientos = RegistroMovimientos::where('id_detalle_caja_proyecto', $detalle->id_detalle_caja_proyecto)
                ->whereIn('concepto', ['FLOR_SOLIDA', 'RE_INGRESO'])
                ->get();
            foreach ($movimientos as $movimiento) {
                $descripcion = trim($movimiento->descripcion);
                $movimiento->descripcion = mb_substr(
                    ($descripcion != '' ? $descripcion . ' | ' : '') . $nota,
                    0,
                    5000
                );
                $movimiento->save();
            }
        }
    }

    public function descargar_despachos(Request $request)
    {
        $proyecto = Proyecto::find($request->id);
        $spread = new Spreadsheet();
        $this->excel_descargar_despachos($spread, $request);
        $fileName = "Despachos " . $proyecto->fecha . " " . $proyecto->cliente->detalle()->nombre . ".xlsx";
        $writer = new Xlsx($spread);

        //--------------------------- GUARDAR EL EXCEL -----------------------

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . urlencode($fileName) . '"');
        $writer->save('php://output');

        //$writer->save('/var/www/html/Dasalflor/storage/storage/excel/excel_prueba.xlsx');
    }

    public function excel_descargar_despachos($spread, $request)
    {
        $proyecto = Proyecto::find($request->id);
        $ids_detalles = DB::table('detalle_caja_proyecto as dc')
            ->join('caja_proyecto as c', 'c.id_caja_proyecto', '=', 'dc.id_caja_proyecto')
            ->select('dc.id_detalle_caja_proyecto')->distinct()
            ->where('c.id_proyecto', $proyecto->id_proyecto)
            ->get()->pluck('id_detalle_caja_proyecto')->toArray();

        // ORDENES DE TRABAJO
        $listado_ot = OrdenTrabajo::whereIn('id_detalle_caja_proyecto', $ids_detalles)
            ->orderBy('id_orden_trabajo')
            ->get();

        $columnas = getColumnasExcel();
        $sheet = $spread->getActiveSheet();
        $sheet->setTitle('OT');

        $row_ini = 1;
        foreach ($listado_ot as $orden_trabajo) {
            $despachador = $orden_trabajo->despachador;

            $row = $row_ini;
            $col = 0;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'OT');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'FECHA');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'CLIENTE');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RECETA');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'LONGITUD');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RAMOS');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'VARIEDAD');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TALLOS');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'UNIDADES');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TxR');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RESPONSABLE');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'OBSERVACION');

            setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '00b388');
            setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');

            $detalle = $orden_trabajo->detalle_caja_proyecto;
            $tallos_x_ramo = 0;
            $total_tallos = 0;
            $detalles_ot = $orden_trabajo->detalles;
            foreach ($detalles_ot as $det) {
                $total_tallos += $det->unidades * $orden_trabajo->ramos;
                $tallos_x_ramo += $det->unidades;
            }

            foreach ($detalles_ot as $pos_d => $det_ot) {
                $row++;
                if ($pos_d == 0) {
                    $col = 0;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, '#' . $orden_trabajo->id_orden_trabajo);
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, convertDateToText($detalle->getFecha()));
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $orden_trabajo->cliente->detalle()->nombre);
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $detalle->variedad->nombre);
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $orden_trabajo->longitud);
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $orden_trabajo->ramos);
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                }
                $col = 6;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det_ot->variedad->nombre);
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det_ot->unidades * $orden_trabajo->ramos);
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det_ot->unidades);
                if ($pos_d == 0) {
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $tallos_x_ramo);
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $despachador != '' ? $despachador->nombre : '');
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $orden_trabajo->observacion);
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($detalles_ot) - 1));
                }
            }
            $row++;
            $col = 7;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $total_tallos);
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $tallos_x_ramo);
            $col = 11;
            setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '00b388');
            setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');

            setTextCenterToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);
            setBorderToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);

            for ($i = 0; $i <= $col; $i++)
                $sheet->getColumnDimension($columnas[$i])->setAutoSize(true);

            $row_ini = $row + 2;
        }

        // OT NACIONALES
        $listado_ot_nacional = DB::table('ot_nacional')
            ->select('id_detalle_caja_proyecto')->distinct()
            ->whereIn('id_detalle_caja_proyecto', $ids_detalles)
            ->orderBy('numero')
            ->get()->pluck('id_detalle_caja_proyecto')->toArray();

        $sheet = $spread->createSheet()->setTitle('OT_Nacional');

        $row_ini = 1;
        foreach ($listado_ot_nacional as $id_det) {
            $detalle = DetalleCajaProyecto::find($id_det);
            $caja = $detalle->caja_proyecto;

            $row = $row_ini;
            $col = 0;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, '#' . $detalle->ot_nacional[0]->numero);
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $caja->cantidad . ' Cajas');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $caja->cantidad * $detalle->ramos_x_caja . ' Ramos');
            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col + 3] . $row);
            $col = 6;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $detalle->variedad->nombre);
            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col + 4] . $row);
            $col = 10;

            $row++;
            $col = 0;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'Fecha');
            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + 1));
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'Distribucion RECETA ORIGINAL');
            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col + 4] . $row);
            $col += 5;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'VARIEDAD / ESPECIE');
            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col + 3] . $row);
            $col += 4;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'Total Tallos');
            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + 1));

            setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '00b388');
            setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');

            $row++;
            $col = 1;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'PLANTA');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'VARIEDAD');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'UNIDADES');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TALLOS');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TxR');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'PLANTA');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'VARIEDAD');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'LONGITUD');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TALLOS');
            setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '5a7177');
            setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');
            $col++;

            $getOtNacional = $detalle->getOtNacional();
            $total_row = count($detalle->ot_nacional);
            $tallos_x_ramo = 0;
            $total_tallos = 0;
            foreach ($getOtNacional as $pos) {
                $tallos_x_ramo += $pos['unidades_dist'];
                foreach ($pos['detalles'] as $det) {
                    $total_tallos += $det->tallos;
                }
            }
            foreach ($getOtNacional as $pos_pos => $pos) {
                foreach ($pos['detalles'] as $pos_det => $det) {
                    $row++;
                    $col = 0;
                    if ($pos_pos == 0 && $pos_det == 0) {
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $pos['fecha']);
                        $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + $total_row - 1));
                    }
                    if ($pos_det == 0) {
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $pos['pta_dist_nombre']);
                        $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($pos['detalles']) - 1));
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $pos['var_dist_nombre'] . ' ' . $pos['longitud_dist'] . 'cm');
                        $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($pos['detalles']) - 1));
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $pos['unidades_dist']);
                        $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($pos['detalles']) - 1));
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $pos['total_tallos_dist']);
                        $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($pos['detalles']) - 1));
                    }
                    if ($pos_pos == 0 && $pos_det == 0) {
                        $col = 5;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $tallos_x_ramo);
                        $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + $total_row - 1));
                    }
                    $col = 6;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det->pta_nombre);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det->var_nombre);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det->longitud . 'cm');
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det->tallos);
                    if ($pos_pos == 0 && $pos_det == 0) {
                        $col = 10;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $total_tallos);
                        $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + $total_row - 1));
                    }
                }
            }
            $col = 10;

            setTextCenterToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);
            setBorderToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);

            for ($i = 0; $i <= $col; $i++)
                $sheet->getColumnDimension($columnas[$i])->setAutoSize(true);

            $row_ini = $row + 2;
        }

        // FLOR SOLIDA
        $listado_solido = [];
        foreach ($proyecto->cajas as $caja) {
            if (count($caja->detalles) == 1) {
                foreach ($caja->detalles as $det_caja) {
                    if ($det_caja->variedad->receta == 0) {
                        $listado_solido[] = $det_caja;
                    }
                }
            }
        }

        $sheet = $spread->createSheet()->setTitle('FLOR_SOLIDA');

        $row_ini = 1;
        foreach ($listado_solido as $model) {
            $salidas = DB::table('salidas_recepcion')
                ->select(
                    'orden_flor_solida',
                    DB::raw('sum(cantidad) as tallos'),
                )
                ->where('id_detalle_caja_proyecto', $model->id_detalle_caja_proyecto)
                ->whereNull('id_ot_nacional')
                ->whereNotNull('orden_flor_solida')
                ->where('cantidad', '>', 0)
                ->groupBy('orden_flor_solida')
                ->orderBy('orden_flor_solida')
                ->get();

            if (count($salidas) > 0) {
                $row = $row_ini;
                $col = 0;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'N°');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'FECHA');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'CLIENTE');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'VARIEDAD');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TxR');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'LONGITUD');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RAMOS');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TALLOS');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RESPONSABLE');
                $col++;
                setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'OBSERVACION');

                setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '00b388');
                setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');

                $total_ramos = 0;
                foreach ($salidas as $pos => $salida) {
                    $row++;
                    $col = 0;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $salida->orden_flor_solida);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $model->caja_proyecto->proyecto->fecha);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $model->caja_proyecto->proyecto->cliente->detalle()->nombre);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $model->variedad->nombre);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $model->tallos_x_ramo);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $model->longitud_ramo);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $salida->tallos / $model->tallos_x_ramo);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $salida->tallos);
                    $col += 2;

                    $total_ramos += $salida->tallos / $model->tallos_x_ramo;
                }
                if (count($salidas) > 0) {
                    $row++;
                    $col = 0;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TOTALES');
                    $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col + 5] . $row);
                    $col += 6;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $total_ramos);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $total_ramos * $model->tallos_x_ramo);
                    $col += 2;

                    setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '00b388');
                    setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');
                }

                setTextCenterToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);
                setBorderToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);

                for ($i = 0; $i <= $col; $i++)
                    $sheet->getColumnDimension($columnas[$i])->setAutoSize(true);

                $row_ini = $row + 2;
            }
        }

        // CAJAS COMBOS
        $listado_combos = [];
        foreach ($proyecto->cajas as $caja) {
            if (count($caja->detalles) > 1) {
                $list_detalles = [];
                foreach ($caja->detalles as $det_caja) {
                    if ($det_caja->variedad->receta == 0) {
                        $salidas = DB::table('salidas_recepcion')
                            ->select(
                                'orden_flor_solida',
                                DB::raw('sum(cantidad) as tallos'),
                            )
                            ->where('id_detalle_caja_proyecto', $det_caja->id_detalle_caja_proyecto)
                            ->whereNull('id_ot_nacional')
                            ->whereNotNull('orden_flor_solida')
                            ->where('cantidad', '>', 0)
                            ->groupBy('orden_flor_solida')
                            ->orderBy('orden_flor_solida')
                            ->get();
                        if (count($salidas) > 0) {
                            $list_detalles[] = [
                                'det_caja' => $det_caja,
                                'query' => $salidas,
                                'receta' => 0,
                                'tipo' => 'SOLIDO',
                            ];
                        }
                    } else {
                        $ordenes = OrdenTrabajo::where('id_detalle_caja_proyecto', $det_caja->id_detalle_caja_proyecto)
                            ->orderBy('id_orden_trabajo')
                            ->get();
                        if (count($ordenes) > 0) {
                            $list_detalles[] = [
                                'det_caja' => $det_caja,
                                'query' => $ordenes,
                                'receta' => 1,
                                'tipo' => 'OT',
                            ];
                        } else {
                            $ordenes_nacional = DB::table('ot_nacional')
                                ->select('numero')->distinct()
                                ->where('id_detalle_caja_proyecto', $det_caja->id_detalle_caja_proyecto)
                                ->orderBy('numero')
                                ->get()->pluck('numero')->toArray();
                            if (count($ordenes_nacional) > 0) {
                                $list_detalles[] = [
                                    'det_caja' => $det_caja,
                                    'query' => $ordenes_nacional[0],
                                    'receta' => 1,
                                    'tipo' => 'NACIONAL',
                                ];
                            }
                        }
                    }
                }
                if (count($list_detalles) > 0)
                    $listado_combos[] = [
                        'caja' => $caja,
                        'detalles' => $list_detalles,
                    ];
            }
        }

        $sheet = $spread->createSheet()->setTitle('COMBOS');

        $row_ini = 1;
        foreach ($listado_combos as $combo) {
            $row = $row_ini;
            $col = 0;
            $marcaciones = $combo['caja']->marcaciones->pluck('valor')->toArray();
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $combo['caja']->cantidad . ' Caja(s) ' . $combo['caja']->tipo_caja . ': ' . implode(' - ', $marcaciones));
            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col + 11] . $row);
            setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '5a7177');
            setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');

            $row++;
            $col = 0;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TIPO');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'N°');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'FECHA');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'CLIENTE');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'VARIEDAD');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TxR');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'LONGITUD');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RxC');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RAMOS');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'TALLOS');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'RESPONSABLE');
            $col++;
            setValueToCeldaExcel($sheet, $columnas[$col] . $row, 'OBSERVACION');

            setBgToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, '00b388');
            setColorTextToCeldaExcel($sheet, $columnas[0] . $row . ':' . $columnas[$col] . $row, 'ffffff');

            foreach ($combo['detalles'] as $det) {
                if ($det['tipo'] == 'NACIONAL') {
                    $row++;
                    $col = 0;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['tipo']);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['query']);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->caja_proyecto->proyecto->fecha);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->caja_proyecto->proyecto->cliente->detalle()->nombre);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->variedad->nombre);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->tallos_x_ramo);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->longitud_ramo);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->ramos_x_caja);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->ramos_x_caja * $combo['caja']->cantidad);
                    $col++;
                    setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->ramos_x_caja * $combo['caja']->cantidad * $det['det_caja']->tallos_x_ramo);
                    $col += 2;
                }
                if ($det['tipo'] == 'OT') {
                    foreach ($det['query'] as $pos_ot => $ot) {
                        $row++;
                        $col = 0;
                        if ($pos_ot == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['tipo']);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $ot->id_orden_trabajo);
                        $col++;
                        if ($pos_ot == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->caja_proyecto->proyecto->fecha);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        if ($pos_ot == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->caja_proyecto->proyecto->cliente->detalle()->nombre);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        if ($pos_ot == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->variedad->nombre);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $ot->getTxR());
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $ot->longitud);
                        $col++;
                        if ($pos_ot == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->ramos_x_caja);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $ot->ramos);
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $ot->getTotalTallos());
                        $col += 2;
                    }
                }
                if ($det['tipo'] == 'SOLIDO') {
                    foreach ($det['query'] as $pos_salida => $salida) {
                        $row++;
                        $col = 0;
                        if ($pos_salida == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['tipo']);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $salida->orden_flor_solida);
                        $col++;
                        if ($pos_salida == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->caja_proyecto->proyecto->fecha);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        if ($pos_salida == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->caja_proyecto->proyecto->cliente->detalle()->nombre);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        if ($pos_salida == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->variedad->nombre);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        if ($pos_salida == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->tallos_x_ramo);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        if ($pos_salida == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->longitud_ramo);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        if ($pos_salida == 0) {
                            setValueToCeldaExcel($sheet, $columnas[$col] . $row, $det['det_caja']->ramos_x_caja);
                            $sheet->mergeCells($columnas[$col] . $row . ':' . $columnas[$col] . ($row + count($det['query']) - 1));
                        }
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $salida->tallos / $det['det_caja']->tallos_x_ramo);
                        $col++;
                        setValueToCeldaExcel($sheet, $columnas[$col] . $row, $salida->tallos);
                        $col += 2;
                    }
                }
            }

            setTextCenterToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);
            setBorderToCeldaExcel($sheet, 'A' . $row_ini . ':' . $columnas[$col] . $row);

            for ($i = 0; $i <= $col; $i++)
                $sheet->getColumnDimension($columnas[$i])->setAutoSize(true);

            $row_ini = $row + 2;
        }
    }

    public function enviar_notificacion(Request $request)
    {
        try {
            DB::beginTransaction();
            $finca = getFincaActiva();
            $proyecto = Proyecto::find($request->id);
            if ($finca != 2 || !$proyecto || $proyecto->id_empresa != $finca) {
                DB::rollBack();
                return [
                    'success' => false,
                    'mensaje' => 'No se encontró el pedido o no tiene permiso para notificarlo.',
                ];
            }

            $notificaciones = $this->notificacionesWhatsappPedido($proyecto);
            $success = true;
            $msg = count($notificaciones) > 0
                ? 'Se prepararon ' . count($notificaciones) . ' enlace(s) para enviar manualmente por WhatsApp.'
                : 'No hay teléfonos válidos registrados para las fincas proveedoras activas.';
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
            'notificaciones' => isset($notificaciones) ? $notificaciones : [],
        ];
    }

    public function modal_confirmaciones(Request $request)
    {
        $proyecto = Proyecto::find($request->id);

        $variedades_pedido = DB::table('caja_proyecto as cp')
            ->join('detalle_caja_proyecto as dc', 'dc.id_caja_proyecto', '=', 'cp.id_caja_proyecto')
            ->join('variedad as v', 'v.id_variedad', '=', 'dc.id_variedad')

            ->leftJoin('planta as p', 'p.id_planta', '=', 'v.id_planta')

            ->leftJoin('distribucion_receta as dr', function ($join) {
                $join->on(
                    'dr.id_detalle_caja_proyecto',
                    '=',
                    'dc.id_detalle_caja_proyecto'
                );
            })

            ->leftJoin('variedad as vr', 'vr.id_variedad', '=', 'dr.id_variedad')
            ->leftJoin('planta as pr', 'pr.id_planta', '=', 'vr.id_planta')

            ->where('cp.id_proyecto', $proyecto->id_proyecto)

            ->select(
                DB::raw("
            CASE
                WHEN v.receta = 1 THEN dr.id_variedad
                ELSE dc.id_variedad
            END as id_variedad
        "),

                // ID DE PLANTA DE LA VARIEDAD
                DB::raw("
            CASE
                WHEN v.receta = 1 THEN vr.id_planta
                ELSE v.id_planta
            END as id_planta
        "),

                DB::raw("
            CASE
                WHEN v.receta = 1 THEN vr.nombre
                ELSE v.nombre
            END as var_nombre
        "),

                DB::raw("
            CASE
                WHEN v.receta = 1 THEN pr.nombre
                ELSE p.nombre
            END as pta_nombre
        "),

                DB::raw("
            SUM(
                cp.cantidad
                * dc.ramos_x_caja
                * CASE
                    WHEN v.receta = 1 THEN dr.unidades
                    ELSE dc.tallos_x_ramo
                  END
            ) as tallos
        "),

                DB::raw("'PEDIDO' as tipo_variedad")
            )

            ->groupBy(
                DB::raw("
            CASE
                WHEN v.receta = 1 THEN dr.id_variedad
                ELSE dc.id_variedad
            END
        "),

                // ID DE PLANTA
                DB::raw("
            CASE
                WHEN v.receta = 1 THEN vr.id_planta
                ELSE v.id_planta
            END
        "),

                DB::raw("
            CASE
                WHEN v.receta = 1 THEN vr.nombre
                ELSE v.nombre
            END
        "),

                DB::raw("
            CASE
                WHEN v.receta = 1 THEN pr.nombre
                ELSE p.nombre
            END
        ")
            );

        $variedades_confirmacion = DB::table('detalle_proyecto_confirmacion as det')
            ->join(
                'proyecto_confirmacion as pc',
                'pc.id_proyecto_confirmacion',
                '=',
                'det.id_proyecto_confirmacion'
            )
            ->join('variedad as v', 'v.id_variedad', '=', 'det.id_variedad')
            ->join('planta as p', 'p.id_planta', '=', 'v.id_planta')

            ->where('pc.id_proyecto', $proyecto->id_proyecto)

            // Solamente variedades que NO están en el pedido
            ->whereNotExists(function ($query) use ($proyecto) {

                $query->select(DB::raw(1))
                    ->from('caja_proyecto as cp2')
                    ->join(
                        'detalle_caja_proyecto as dc2',
                        'dc2.id_caja_proyecto',
                        '=',
                        'cp2.id_caja_proyecto'
                    )
                    ->leftJoin(
                        'distribucion_receta as dr2',
                        'dr2.id_detalle_caja_proyecto',
                        '=',
                        'dc2.id_detalle_caja_proyecto'
                    )
                    ->where('cp2.id_proyecto', $proyecto->id_proyecto)

                    ->whereRaw("
                CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM variedad v2
                        WHERE v2.id_variedad = dc2.id_variedad
                        AND v2.receta = 1
                    )
                    THEN dr2.id_variedad
                    ELSE dc2.id_variedad
                END = det.id_variedad
            ");
            })

            ->select(
                'det.id_variedad',

                // ID DE PLANTA
                'v.id_planta as id_planta',

                'v.nombre as var_nombre',
                'p.nombre as pta_nombre',
                'det.tallos_pedido as tallos',

                DB::raw("'CONFIRMACION' as tipo_variedad")
            );

        $listado = $variedades_pedido
            ->unionAll($variedades_confirmacion)
            ->orderBy('pta_nombre')
            ->orderBy('var_nombre')
            ->get();

        foreach ($listado as $item) {
            $confirmaciones = DB::table('detalle_proyecto_confirmacion as det')
                ->join('proyecto_confirmacion as pc', 'pc.id_proyecto_confirmacion', '=', 'det.id_proyecto_confirmacion')
                ->join('finca_proveedor as f', 'f.id_finca_proveedor', '=', 'pc.id_finca_proveedor')
                ->select(
                    'pc.id_finca_proveedor',
                    'f.nombre',
                    DB::raw('sum(det.confirmados) as cantidad')
                )
                ->where('pc.id_proyecto', $proyecto->id_proyecto)
                ->where('det.id_variedad', $item->id_variedad)
                ->groupBy(
                    'pc.id_finca_proveedor',
                    'f.nombre'
                )
                ->orderBy('f.nombre')
                ->get();
            $item->confirmaciones = $confirmaciones;
            $mi_finca = DB::table('planta_finca as pf')
                ->join('finca_proveedor as f', 'f.id_finca_proveedor', '=', 'pf.id_finca_proveedor')
                ->select('f.*')->distinct()
                ->where('pf.id_planta', '=', $item->id_planta)
                ->first();
            $item->mi_finca = $mi_finca;
            if ($mi_finca != '' && $mi_finca->margen > 0) {
                $item->tallos_margen = $item->tallos + intval(porcentaje($mi_finca->margen, $item->tallos, 2));
            } else {
                $item->tallos_margen = $item->tallos;
            }
        }
        $fincas = FincaProveedor::where('estado', 1)
            ->orderBy('nombre')
            ->get();
        foreach ($fincas as $f) {
            $confirmacion = ProyectoConfirmacion::where('id_proyecto', $proyecto->id_proyecto)
                ->where('id_finca_proveedor', $f->id_finca_proveedor)
                ->first();
            $f->confirmacion = $confirmacion;
        }

        $orden_compra = OrdenCompra::where('id_proyecto', $proyecto->id_proyecto)->first();
        return view('adminlte.gestion.comercializacion.proyectos.forms.modal_confirmaciones', [
            'proyecto' => $proyecto,
            'listado' => $listado,
            'fincas' => $fincas,
            'orden_compra' => $orden_compra,
        ]);
    }

    public function exportar_confirmaciones(Request $request)
    {
        $proyecto = Proyecto::find($request->id);
        if (!$proyecto) {
            abort(404);
        }

        $datos = $this->modal_confirmaciones(new Request(['id' => $proyecto->id_proyecto]))->getData();
        $listado = $datos['listado'];
        $fincas = $datos['fincas'];
        $spread = new Spreadsheet();
        $sheet = $spread->getActiveSheet();
        $sheet->setTitle('Confirmaciones');
        $columnas = getColumnasExcel();
        $ultimaColumna = $columnas[6 + count($fincas)];

        $sheet->mergeCells('A1:' . $ultimaColumna . '1');
        $sheet->setCellValue('A1', 'CONFIRMACIONES DEL PEDIDO #' . $proyecto->id_proyecto);
        $sheet->setCellValue('A2', 'Fecha de entrega: ' . $proyecto->fecha);

        $fila = 4;
        $encabezados = ['N°', 'Planta', 'Variedad', 'Tallos pedido', 'Tallos finca'];
        foreach ($fincas as $finca) {
            $encabezados[] = $finca->nombre;
        }
        $encabezados[] = 'Confirmados';
        $encabezados[] = 'Diferencia';
        foreach ($encabezados as $columna => $encabezado) {
            $sheet->setCellValue($columnas[$columna] . $fila, $encabezado);
        }

        $totalesFincas = array_fill(0, count($fincas), 0);
        $totalPedido = 0;
        $totalMargen = 0;
        $totalConfirmados = 0;
        $totalDiferencia = 0;
        $fila++;
        foreach ($listado as $pos => $item) {
            $confirmacionesPorFinca = [];
            foreach ($item->confirmaciones as $confirmacion) {
                $idFinca = $confirmacion->id_finca_proveedor;
                $confirmacionesPorFinca[$idFinca] = isset($confirmacionesPorFinca[$idFinca])
                    ? $confirmacionesPorFinca[$idFinca] + $confirmacion->cantidad
                    : $confirmacion->cantidad;
            }

            $confirmados = 0;
            $valores = [
                $pos + 1,
                $item->pta_nombre,
                $item->var_nombre,
                $item->tallos,
                $item->tallos_margen,
            ];
            foreach ($fincas as $posFinca => $finca) {
                $valor = isset($confirmacionesPorFinca[$finca->id_finca_proveedor])
                    ? $confirmacionesPorFinca[$finca->id_finca_proveedor]
                    : 0;
                $confirmados += $valor;
                $totalesFincas[$posFinca] += $valor;
                $valores[] = $valor;
            }

            $diferencia = $item->tipo_variedad == 'CONFIRMACION'
                ? '+' . $confirmados
                : $confirmados - $item->tallos_margen;
            $valores[] = $confirmados;
            $valores[] = $diferencia;
            foreach ($valores as $columna => $valor) {
                $sheet->setCellValue($columnas[$columna] . $fila, $valor);
            }

            $totalPedido += $item->tallos;
            $totalMargen += $item->tallos_margen;
            $totalConfirmados += $confirmados;
            if ($item->tipo_variedad != 'CONFIRMACION') {
                $totalDiferencia += $diferencia;
            }
            $fila++;
        }

        $sheet->mergeCells('A' . $fila . ':C' . $fila);
        $sheet->setCellValue('A' . $fila, 'TOTALES');
        $sheet->setCellValue('D' . $fila, $totalPedido);
        $sheet->setCellValue('E' . $fila, $totalMargen);
        foreach ($totalesFincas as $posFinca => $totalFinca) {
            $sheet->setCellValue($columnas[5 + $posFinca] . $fila, $totalFinca);
        }
        $sheet->setCellValue($columnas[5 + count($fincas)] . $fila, $totalConfirmados);
        $sheet->setCellValue(
            $columnas[6 + count($fincas)] . $fila,
            $totalDiferencia > 0 ? '+' . $totalDiferencia : $totalDiferencia
        );

        $ultimaFila = $fila;
        $sheet->getStyle('A1:' . $ultimaColumna . '1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A4:' . $ultimaColumna . '4')->getFont()->setBold(true);
        $sheet->getStyle('A4:' . $ultimaColumna . '4')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('00A77D');
        $sheet->getStyle('A' . $ultimaFila . ':' . $ultimaColumna . $ultimaFila)->getFont()->setBold(true);
        $sheet->getStyle('A4:' . $ultimaColumna . $ultimaFila)->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        for ($columna = 0; $columna <= 6 + count($fincas); $columna++) {
            $sheet->getColumnDimension($columnas[$columna])->setAutoSize(true);
        }

        $this->descargarSpreadsheet($spread, 'Confirmaciones_pedido_' . $proyecto->id_proyecto . '.xlsx');
    }

    public function exportar_confirmacion(Request $request)
    {
        $confirmacion = ProyectoConfirmacion::find($request->id);
        if (!$confirmacion) {
            abort(404);
        }
        $proyecto = Proyecto::find($confirmacion->id_proyecto);
        $finca = FincaProveedor::find($confirmacion->id_finca_proveedor);
        if (!$proyecto || !$finca) {
            abort(404);
        }

        $detalles = DB::table('detalle_proyecto_confirmacion as det')
            ->join('variedad as v', 'v.id_variedad', '=', 'det.id_variedad')
            ->join('planta as p', 'p.id_planta', '=', 'v.id_planta')
            ->select(
                'p.nombre as planta',
                'v.nombre as variedad',
                'det.tallos_pedido',
                'det.confirmados'
            )
            ->where('det.id_proyecto_confirmacion', $confirmacion->id_proyecto_confirmacion)
            ->orderBy('p.nombre')
            ->orderBy('v.nombre')
            ->get();

        $spread = new Spreadsheet();
        $sheet = $spread->getActiveSheet();
        $sheet->setTitle('Confirmacion');
        $sheet->mergeCells('A1:F1');
        $sheet->setCellValue('A1', 'CONFIRMACION #' . $confirmacion->id_proyecto_confirmacion);
        $sheet->setCellValue('A2', 'Pedido: #' . $proyecto->id_proyecto);
        $sheet->setCellValue('C2', 'Finca: ' . $finca->nombre);
        $sheet->setCellValue('A3', 'Fecha de entrega: ' . $proyecto->fecha);
        $sheet->setCellValue('C3', 'Estado: ' . $confirmacion->estado);

        $encabezados = ['N°', 'Planta', 'Variedad', 'Tallos pedido', 'Tallos confirmados', 'Diferencia'];
        foreach ($encabezados as $columna => $encabezado) {
            $sheet->setCellValueByColumnAndRow($columna + 1, 5, $encabezado);
        }

        $totalPedido = 0;
        $totalConfirmados = 0;
        $fila = 6;
        foreach ($detalles as $pos => $detalle) {
            $diferencia = $detalle->confirmados - $detalle->tallos_pedido;
            $valores = [
                $pos + 1,
                $detalle->planta,
                $detalle->variedad,
                $detalle->tallos_pedido,
                $detalle->confirmados,
                $diferencia,
            ];
            foreach ($valores as $columna => $valor) {
                $sheet->setCellValueByColumnAndRow($columna + 1, $fila, $valor);
            }
            $totalPedido += $detalle->tallos_pedido;
            $totalConfirmados += $detalle->confirmados;
            $fila++;
        }

        $sheet->mergeCells('A' . $fila . ':C' . $fila);
        $sheet->setCellValue('A' . $fila, 'TOTALES');
        $sheet->setCellValue('D' . $fila, $totalPedido);
        $sheet->setCellValue('E' . $fila, $totalConfirmados);
        $sheet->setCellValue('F' . $fila, $totalConfirmados - $totalPedido);
        $sheet->getStyle('A1:F1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A5:F5')->getFont()->setBold(true);
        $sheet->getStyle('A5:F5')->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('00A77D');
        $sheet->getStyle('A' . $fila . ':F' . $fila)->getFont()->setBold(true);
        $sheet->getStyle('A5:F' . $fila)->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $columna) {
            $sheet->getColumnDimension($columna)->setAutoSize(true);
        }

        $this->descargarSpreadsheet(
            $spread,
            'Confirmacion_' . $confirmacion->id_proyecto_confirmacion . '_pedido_' . $proyecto->id_proyecto . '.xlsx'
        );
    }

    private function descargarSpreadsheet($spread, $fileName)
    {
        $writer = new Xlsx($spread);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . urlencode($fileName) . '"');
        $writer->save('php://output');
    }

    public function confirmar_finca(Request $request)
    {
        try {
            DB::beginTransaction();
            $proyecto = Proyecto::find($request->proy);
            $confirmacion = ProyectoConfirmacion::where('id_proyecto', $proyecto->id_proyecto)
                ->where('id_finca_proveedor', $request->finca)
                ->first();
            if ($confirmacion != '' && $confirmacion->estado == 'P') {
                $confirmacion->estado = 'C';
                $confirmacion->save();

                DB::commit();
                $success = true;
                $msg = 'Se ha <b>CONFIRMADO</b> el pedido de flor <b style="font-size: 1.3em">#' . $confirmacion->id_proyecto_confirmacion . '</b> correctamente';
            } else {
                DB::rollBack();
                $success = false;
                $msg = '<div class="alert alert-danger text-center">' .
                    '<h3>Ya se encuentra <b>CONFIRMADO</b> el pedido de flor para esta finca</h3>' .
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

    public function store_orden_compra(Request $request)
    {
        try {
            DB::beginTransaction();
            $compra = OrdenCompra::where('id_proyecto', $request->id)
                ->first();
            if ($compra == '') {
                $compra = new OrdenCompra();
                $compra->id_proyecto = $request->id;
                $compra->estado = 'P';
                $compra->fecha = hoy();
                $compra->id_usuario = session('id_usuario');
                $compra->save();
                $compra->id_orden_compra = DB::table('orden_compra')
                    ->select(DB::raw('max(id_orden_compra) as id'))
                    ->get()[0]->id;

                foreach (json_decode($request->data) as $data) {
                    $detalle = new DetalleOrdenCompra();
                    $detalle->id_orden_compra = $compra->id_orden_compra;
                    $detalle->id_variedad = $data->variedad;
                    $detalle->tallos = abs($data->tallos);
                    $detalle->save();
                }

                DB::commit();
                $success = true;
                $msg = 'Se ha creado la <b>ORDEN de COMPRA</b> para el pedido con numero: <b style="font-size: 1.3em">#' . $compra->id_orden_compra . '</b> correctamente';
            } else {
                DB::rollBack();
                $success = false;
                $msg = '<div class="alert alert-danger text-center">' .
                    '<h3>Ya existe una <b>ORDEN de COMPRA</b> para este pedido</h3>' .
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

    public function modal_orden_compra(Request $request)
    {
        $compra = OrdenCompra::find($request->id);
        $detalles = $compra->detalles;
        foreach ($detalles as $det) {
            $proveedores = DB::table('variedad_proveedor as vp')
                ->join('configuracion_empresa as p', 'p.id_configuracion_empresa', '=', 'vp.id_proveedor')
                ->select('vp.id_proveedor', 'p.nombre')->distinct()
                ->where('p.id_empresa', getFincaActiva())
                ->where('p.proveedor', 1)
                ->where('vp.id_variedad', $det->id_variedad)
                ->get();
            $det->all_proveedores = $proveedores;
        }
        return view('adminlte.gestion.comercializacion.proyectos.forms.modal_orden_compra', [
            'compra' => $compra,
            'detalles' => $detalles,
        ]);
    }

    public function update_orden_compra(Request $request)
    {
        try {
            DB::beginTransaction();
            foreach (json_decode($request->data) as $data) {
                ProveedorDetalleOrdenCompra::where('id_detalle_orden_compra', $data->id_det)
                    ->delete();
                foreach ($data->proveedores as $prov) {
                    $model = new ProveedorDetalleOrdenCompra();
                    $model->id_detalle_orden_compra = $data->id_det;
                    $model->id_proveedor = $prov->proveedor;
                    $model->cantidad = $prov->comprar;
                    $model->id_usuario = session('id_usuario');
                    $model->save();
                }
            }

            DB::commit();
            $success = true;
            $msg = 'Se ha actualizado la <b>ORDEN de COMPRA</b> correctamente';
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

    public function exportar_orden_compra(Request $request)
    {
        $compra = OrdenCompra::find($request->id);
        $proyecto = $compra->proyecto;
        $spread = new Spreadsheet();
        $this->excel_orden_compra($spread, $request);
        $fileName = "Orden_de_Compra_#" . $compra->id_orden_compra . "_para_" . $proyecto->fecha . "_" . $proyecto->cliente->detalle()->nombre . ".xlsx";
        $writer = new Xlsx($spread);

        //--------------------------- GUARDAR EL EXCEL -----------------------

        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . urlencode($fileName) . '"');
        $writer->save('php://output');

        //$writer->save('/var/www/html/Dasalflor/storage/storage/excel/excel_prueba.xlsx');
    }

    public function excel_orden_compra($spread, $request)
    {
        $orden_compra = OrdenCompra::find($request->id);
        $proyecto = $orden_compra->proyecto;
        $detalles = $orden_compra->detalles()
            ->with(['variedad.planta', 'proveedores.proveedor'])
            ->get();
        $columnas = getColumnasExcel();
        $ultimaColumna = $columnas[4];
        $sheet = $spread->getActiveSheet();
        $sheet->setTitle('Orden de Compra');
        $sheet->mergeCells('A1:' . $ultimaColumna . '1');
        $sheet->setCellValue('A1', 'ORDEN DE COMPRA #' . $orden_compra->id_orden_compra);
        $sheet->setCellValue('A2', 'Pedido: #' . $proyecto->id_proyecto);
        $sheet->setCellValue('C2', 'Fecha: ' . $proyecto->fecha);
        $sheet->setCellValue('E2', 'Cliente: ' . $proyecto->cliente->detalle()->nombre);

        $encabezados = ['Planta', 'Variedad', 'Tallos', 'Comprar', 'Proveedor'];
        $filaEncabezado = 4;
        foreach ($encabezados as $columna => $encabezado) {
            $sheet->setCellValue($columnas[$columna] . $filaEncabezado, $encabezado);
        }

        $fila = $filaEncabezado + 1;
        foreach ($detalles as $detalle) {
            $sheet->setCellValue($columnas[0] . $fila, $detalle->variedad->planta->nombre);
            $sheet->setCellValue($columnas[1] . $fila, $detalle->variedad->nombre);
            $sheet->setCellValue($columnas[2] . $fila, $detalle->tallos);
            $cantidades = [];
            $nombresProveedores = [];
            foreach ($detalle->proveedores as $asignacion) {
                $nombreProveedor = $asignacion->proveedor
                    ? $asignacion->proveedor->nombre
                    : 'Proveedor #' . $asignacion->id_proveedor;
                $cantidades[] = $asignacion->cantidad;
                $nombresProveedores[] = $nombreProveedor;
            }
            $sheet->setCellValue($columnas[3] . $fila, implode("\n", $cantidades));
            $sheet->setCellValue($columnas[4] . $fila, implode("\n", $nombresProveedores));
            $sheet->getStyle('D' . $fila . ':E' . $fila)->getAlignment()->setWrapText(true);
            $fila++;
        }

        $sheet->getStyle('A1:' . $ultimaColumna . '1')->getFont()->setBold(true)->setSize(14);
        $sheet->getStyle('A' . $filaEncabezado . ':' . $ultimaColumna . $filaEncabezado)->getFont()->setBold(true);
        $sheet->getStyle('A' . $filaEncabezado . ':' . $ultimaColumna . $filaEncabezado)->getFill()
            ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setRGB('00B388');
        $sheet->getStyle('A' . $filaEncabezado . ':' . $ultimaColumna . $filaEncabezado)
            ->getFont()->getColor()->setRGB('FFFFFF');
        $ultimaFila = max($filaEncabezado, $fila - 1);
        $sheet->getStyle('A' . $filaEncabezado . ':' . $ultimaColumna . $ultimaFila)->getBorders()->getAllBorders()
            ->setBorderStyle(\PhpOffice\PhpSpreadsheet\Style\Border::BORDER_THIN);
        for ($columna = 0; $columna < 5; $columna++) {
            $sheet->getColumnDimension($columnas[$columna])->setAutoSize(true);
        }
    }
}
