<?php

use App\Http\Controllers\Admin\AiProvidersController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'admin', 'audit', 'throttle:admin-actions'])->prefix('admin/ai-providers')->name('admin.ai-providers.')->group(function () {
    Route::get('/', [AiProvidersController::class, 'index'])->name('index');
    Route::put('/', [AiProvidersController::class, 'update'])->middleware('throttle:6,1')->name('update');
});
