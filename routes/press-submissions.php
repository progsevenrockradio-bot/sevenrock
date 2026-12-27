<?php

use App\Http\Controllers\PressSubmissionController;
use Illuminate\Support\Facades\Route;

Route::post('/enviar-noticias', [PressSubmissionController::class, 'store'])
    ->middleware('throttle:3,60')->name('press-submissions.store');
Route::get('/enviar-noticias/verificar/{submission}', [PressSubmissionController::class, 'verify'])
    ->middleware(['signed', 'throttle:10,1'])->name('press-submissions.verify');
Route::prefix('admin/envios-prensa')->name('admin.press-submissions.')
    ->middleware(['auth', 'admin', 'audit', 'throttle:admin-actions'])->group(function (): void {
        Route::get('/', [PressSubmissionController::class, 'index'])->name('index');
        Route::post('/ensayos', [PressSubmissionController::class, 'createTestFixture'])->name('test-fixtures.store');
        Route::get('/{submission}', [PressSubmissionController::class, 'show'])->name('show');
        Route::post('/{submission}/borrador', [PressSubmissionController::class, 'draft'])->name('draft');
        Route::get('/{submission}/archivo/{file}', [PressSubmissionController::class, 'download'])->whereNumber('file')->name('download');
        Route::post('/{submission}/embargo-resuelto', function (\App\Models\PressSubmission $submission) {
            $submission->update(['status' => 'embargo_cleared']);
            return back();
        })->name('embargo-cleared');
    });
