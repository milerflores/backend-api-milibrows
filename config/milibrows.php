<?php

return [
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),
    'panel_url' => env('PANEL_URL', env('FRONTEND_URL', 'http://localhost:5174')),
    'token_dias' => (int) env('TOKEN_MOVIL_DIAS', 30),
];
