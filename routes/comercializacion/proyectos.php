<?php

Route::get('proyectos', 'Comercializacion\ProyectoController@inicio');
Route::get('proyectos/listar_reporte', 'Comercializacion\ProyectoController@listar_reporte');
Route::get('proyectos/add_proyecto', 'Comercializacion\ProyectoController@add_proyecto');
Route::get('proyectos/cargar_opciones_orden_fija', 'Comercializacion\ProyectoController@cargar_opciones_orden_fija');
Route::post('proyectos/seleccionar_segmento', 'Comercializacion\ProyectoController@seleccionar_segmento');
Route::post('proyectos/seleccionar_cliente', 'Comercializacion\ProyectoController@seleccionar_cliente');
Route::post('proyectos/form_combos_seleccionar_receta', 'Comercializacion\ProyectoController@form_combos_seleccionar_receta');
Route::get('proyectos/agregar_combos_pedido', 'Comercializacion\ProyectoController@agregar_combos_pedido');
Route::post('proyectos/store_proyecto', 'Comercializacion\ProyectoController@store_proyecto');
Route::get('proyectos/editar_proyecto', 'Comercializacion\ProyectoController@editar_proyecto');
Route::post('proyectos/update_proyecto', 'Comercializacion\ProyectoController@update_proyecto');
Route::get('proyectos/copiar_pedido', 'Comercializacion\ProyectoController@copiar_pedido');
Route::post('proyectos/store_copiar_pedido', 'Comercializacion\ProyectoController@store_copiar_pedido');
Route::post('proyectos/delete_pedido', 'Comercializacion\ProyectoController@delete_pedido');
Route::get('proyectos/descargar_despachos', 'Comercializacion\ProyectoController@descargar_despachos');
Route::post('proyectos/enviar_notificacion', 'Comercializacion\ProyectoController@enviar_notificacion');
Route::get('proyectos/modal_confirmaciones', 'Comercializacion\ProyectoController@modal_confirmaciones');
Route::get('proyectos/exportar_confirmaciones', 'Comercializacion\ProyectoController@exportar_confirmaciones');
Route::get('proyectos/exportar_confirmacion', 'Comercializacion\ProyectoController@exportar_confirmacion');
Route::post('proyectos/confirmar_finca', 'Comercializacion\ProyectoController@confirmar_finca');
Route::post('proyectos/store_orden_compra', 'Comercializacion\ProyectoController@store_orden_compra');
Route::get('proyectos/modal_orden_compra', 'Comercializacion\ProyectoController@modal_orden_compra');
Route::post('proyectos/update_orden_compra', 'Comercializacion\ProyectoController@update_orden_compra');
Route::get('proyectos/exportar_orden_compra', 'Comercializacion\ProyectoController@exportar_orden_compra');
