<?php

use App\Http\Controllers\Admin\RadioMaterialController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin/material-radio')
    ->name('admin.radio-materials.')
    ->middleware(['auth', 'admin', 'audit', 'throttle:admin-actions'])
    ->group(function (): void {
        Route::get('/', [RadioMaterialController::class, 'index'])->name('index');
        Route::get('/exportar', [RadioMaterialController::class, 'export'])->name('export');
        Route::post('/{item}/seleccionar', [RadioMaterialController::class, 'select'])->name('select');
        Route::post('/{item}/aviso-seleccion', [RadioMaterialController::class, 'sendSelectionNotice'])->name('send-selection-notice');
        Route::post('/{item}/solicitar-faltante', [RadioMaterialController::class, 'requestMissing'])->name('request-missing');
    });