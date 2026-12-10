<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    'panel_url' => env('PANEL_URL', env('FRONTEND_URL', 'http://localhost:5174')),
    'token_dias' => (int) env('TOKEN_MOVIL_DIAS', 30),
    // Máximo de servicios que puede incluir una cita nueva (clientes y personal). Se publica en GET /estudio.
    'max_servicios_cita' => max(1, (int) env('MAX_SERVICIOS_CITA', 2)),
    // Horas antes del inicio hasta las que un cliente puede cancelar o reprogramar su cita (0 = sin límite).
    // El personal no tiene este límite. Se publica en GET /estudio.
    'horas_minimas_cambio_cita' => max(0, (int) env('HORAS_MINIMAS_CAMBIO_CITA', 4)),
    // Horas de validez del enlace de verificación de correo que recibe un cliente al registrarse.
    'verificacion_horas' => (int) env('VERIFICACION_CORREO_HORAS', 24),
    // Disco donde se guardan las imágenes de servicios y estilistas: "public" (local) o "r2".
    'disco_imagenes' => env('IMAGENES_DISCO', 'public'),
    // Texto que se agrega al pie de todos los correos enviados por la API.
    'pie_correo' => env('CORREO_PIE', 'Correo generado por un proyecto académico (IDAT – EFSRT) basado en MiliBrows Studio. No es una comunicación oficial del negocio.'),
];
