<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'name' => 'Criptografy API',
        'status' => 'healthy',
        'version' => config()->string('app.version'),
    ]);
});
