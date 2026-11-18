<?php

Route::get('ingreso_inventario', 'Postco\InventarioRecepcionController@inicio');
Route::get('ingreso_inventario/listar_reporte', 'Postco\InventarioRecepcionController@listar_reporte');
Route::get('ingreso_inventario/documentos_api_pendientes', 'Postco\InventarioRecepcionController@modal_documentos_api_pendientes');
Route::get('ingreso_inventario/listar_documentos_api_pendientes', 'Postco\InventarioRecepcionController@listar_documentos_api_pendientes');
Route::post('ingreso_inventario/eliminar_documento_api_pendiente', 'Postco\InventarioRecepcionController@eliminar_documento_api_pendiente');
Route::post('ingreso_inventario/eliminar_documentos_api_pendientes', 'Postco\InventarioRecepcionController@eliminar_documentos_api_pendientes');
Route::get('ingreso_inventario/modal_add', 'Postco\InventarioRecepcionController@modal_add');
Route::post('ingreso_inventario/store_inventario', 'Postco\InventarioRecepcionController@store_inventario');
Route::post('ingreso_inventario/recibir_pendientes', 'Postco\InventarioRecepcionController@recibir_pendientes');
Route::post('ingreso_inventario/recibir_all_pendientes', 'Postco\InventarioRecepcionController@recibir_all_pendientes');
Route::post('ingreso_inventario/update_inventario', 'Postco\InventarioRecepcionController@update_inventario');
Route::post('ingreso_inventario/delete_inventario', 'Postco\InventarioRecepcionController@delete_inventario');
Route::post('ingreso_inventario/botar_inventario', 'Postco\InventarioRecepcionController@botar_inventario');
Route::get('ingreso_inventario/mover_inventario', 'Postco\InventarioRecepcionController@mover_inventario');
Route::post('ingreso_inventario/store_movimiento', 'Postco\InventarioRecepcionController@store_movimiento');
Route::get('ingreso_inventario/admin_bodegas', 'Postco\InventarioRecepcionController@admin_bodegas');
Route::post('ingreso_inventario/update_bodega', 'Postco\InventarioRecepcionController@update_bodega');
Route::post('ingreso_inventario/seleccionar_proveedor', 'Postco\InventarioRecepcionController@seleccionar_proveedor');
Route::post('ingreso_inventario/seleccionar_planta', 'Postco\InventarioRecepcionController@seleccionar_planta');
Route::post('ingreso_inventario/seleccionar_orden_compra', 'Postco\InventarioRecepcionController@seleccionar_orden_compra');
Route::get('ingreso_inventario/get_orden_compra', 'Postco\InventarioRecepcionController@get_orden_compra');
