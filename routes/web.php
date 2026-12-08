<?php

use Illuminate\Support\Facades\Route;

// The backend serves only the API (/api/*). The website is the Next.js app.
Route::get('/', fn () => response()->json([
    'app' => 'Unified Health Clinics API',
    'status' => 'ok',
]));
