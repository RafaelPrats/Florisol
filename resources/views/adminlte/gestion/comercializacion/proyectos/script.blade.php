<script>
    $('#vista_actual').val('proyectos');
    $('#cliente_filtro').select2();
    listar_reporte();

    function listar_reporte() {
        datos = {
            desde: $('#desde_filtro').val(),
            hasta: $('#hasta_filtro').val(),
            segmento: $('#segmento_filtro').val(),
            tipo: $('#tipo_filtro').val(),
            cliente: $('#cliente_filtro').val(),
        };
        get_jquery('{{ url('proyectos/listar_reporte') }}', datos, function(retorno) {
            $('#div_listar_reporte').html(retorno);
        });
    }

    function add_proyecto() {
        datos = {}
        get_jquery('{{ url('proyectos/add_proyecto') }}', datos, function(retorno) {
            modal_view('modal_add_proyecto', retorno, '<i class="fa fa-fw fa-plus"></i> Nuevo Pedido',
                true, false, '{{ isPC() ? '95%' : '' }}',
                function() {});
        })
    }

    function mostrar_notificaciones_whatsapp(notificaciones) {
        var $contenido = $('<div>');
        $('<div class="alert alert-info">')
            .text('Cada enlace abre WhatsApp con el mensaje y el pedido preparados. Revisa el chat y pulsa Enviar; el envío no es automático.')
            .appendTo($contenido);

        if (!notificaciones || notificaciones.length == 0) {
            $('<div class="alert alert-warning">')
                .text('No hay teléfonos válidos registrados para las fincas proveedoras activas.')
                .appendTo($contenido);
        } else {
            var $lista = $('<ul class="list-group">').appendTo($contenido);
            $.each(notificaciones, function(_, notificacion) {
                var $item = $('<li class="list-group-item">').appendTo($lista);
                $('<strong>').text(notificacion.finca).appendTo($item);
                $('<span>').text(' — ' + notificacion.telefono).appendTo($item);
                $('<a>')
                    .addClass('btn btn-success btn-sm pull-right')
                    .attr({
                        href: notificacion.url,
                        target: '_blank',
                        rel: 'noopener noreferrer'
                    })
                    .html('<i class="fa fa-whatsapp"></i> Abrir WhatsApp')
                    .appendTo($item);
                $('<div>').css('clear', 'both').appendTo($item);
            });
        }

        modal_view(
            'modal_notificaciones_whatsapp',
            $contenido.prop('outerHTML'),
            '<i class="fa fa-whatsapp"></i> Notificar a fincas',
            true,
            false,
            '{{ isPC() ? '60%' : '100%' }}',
            function() {}
        );
    }
</script>
