<?php

use App\Http\Controllers\LegacyPostRedirectController;
use Illuminate\Support\Facades\Route;

// Registered last: current public and authenticated routes retain precedence.
Route::get('/news/{legacySlug}', [LegacyPostRedirectController::class, 'show'])
    ->where('legacySlug', '[a-zA-Z0-9][a-zA-Z0-9-]*')->name('posts.legacy-news');
Route::get('/{legacySlug}', [LegacyPostRedirectController::class, 'show'])
    ->where('legacySlug', '[a-zA-Z0-9][a-zA-Z0-9-]*')->name('posts.legacy-root');
