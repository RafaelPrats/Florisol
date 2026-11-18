@if ($documentos->contains('puede_eliminar', true))
    <div class="api-pending-bulk-actions">
        <button type="button" class="btn btn-sm btn-yura_danger api-pending-delete-selected" disabled
            onclick="eliminar_documentos_api_pendientes_seleccionados()">
            <i class="fa fa-trash" aria-hidden="true"></i>
            Eliminar seleccionados (<span class="api-pending-selected-count">0</span>)
        </button>
    </div>
@endif
<div class="api-pending-table-wrap">
    <table class="api-pending-table">
        <thead>
            <tr>
                <th class="text-center">
                    <input type="checkbox" class="api-pending-select-all" aria-label="Seleccionar todos los documentos eliminables">
                </th>
                <th>Documento</th>
                <th>Fecha</th>
                <th class="text-center">Pendientes</th>
                <th class="text-center">Recibidos</th>
                <th class="text-center">Acción</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($documentos as $documento)
                <tr>
                    <td class="text-center">
                        @if ($documento->puede_eliminar)
                            <input type="checkbox" class="api-pending-select"
                                value="{{ $documento->id_api_store_cajas }}"
                                data-documento="{{ $documento->documento }}"
                                aria-label="Seleccionar documento {{ $documento->documento }}">
                        @else
                            <i class="fa fa-lock" aria-label="Documento no eliminable"
                                title="No hay detalles pendientes sin ingresos o movimientos asociados"></i>
                        @endif
                    </td>
                    <td>{{ $documento->documento }}</td>
                    <td>{{ $documento->fecha }}</td>
                    <td class="text-center">{{ number_format($documento->cantidad_pendiente) }}</td>
                    <td class="text-center">{{ number_format($documento->cantidad_recibida) }}</td>
                    <td class="text-center">
                        @if ($documento->puede_eliminar)
                            <button type="button" class="btn btn-xs btn-yura_danger"
                                title="{{ $documento->eliminara_encabezado ? 'Eliminar documento y detalles' : 'Eliminar solo detalles pendientes sin ingresos' }}"
                                aria-label="{{ $documento->eliminara_encabezado ? 'Eliminar documento y detalles' : 'Eliminar solo detalles pendientes sin ingresos' }}"
                                onclick="eliminar_documento_api_pendiente('{{ $documento->id_api_store_cajas }}', this)">
                                <i class="fa fa-trash" aria-hidden="true"></i>
                            </button>
                        @else
                            <button type="button" class="btn btn-xs btn-default" disabled
                                title="No hay detalles pendientes sin ingresos o movimientos asociados">
                                <i class="fa fa-lock" aria-hidden="true"></i>
                                No disponible
                            </button>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="6" class="api-pending-table-empty">
                        <i class="fa fa-check-circle" aria-hidden="true"></i>
                        No hay documentos API pendientes por recibir.
                    </td>
                </tr>
            @endforelse
        </tbody>
    </table>
</div>
