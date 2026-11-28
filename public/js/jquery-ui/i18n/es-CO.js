jQuery(function($) {
	$.datepicker.regional["es"] = {
        "altFormat": "dd-mm-yy",
        "closeText": "Cerrar",
        "currentText": "Hoy",
        "dateFormat": "dd-mm-yy",
        "dayNames": ["Domingo", "Lunes", "Martes", "Miércoles", "Jueves", "Viernes", "Sábado"],
        "dayNamesMin": ["Do", "Lu", "Ma", "Mi", "Ju", "Vi", "Sá"],
        "dayNamesShort": ["Dom", "Lun", "Mar", "Mié", "Jue", "Vie", "Sáb"],
        "firstDay": 1,
        "monthNames": ["Enero", "Febrero", "Marzo", "Abril", "Mayo", "Junio", "Julio", "Agosto", "Septiembre", "Octubre", "Noviembre", "Diciembre"],
        "monthNamesShort": ["Ene", "Feb", "Mar", "Abr", "May", "Jun", "Jul", "Ago", "Sep", "Oct", "Nov", "Dic"],
        "nextText": "Siguiente",
        "prevText": "Anterior"
    };

	$.datepicker.setDefaults($.datepicker.regional["es"]);
});