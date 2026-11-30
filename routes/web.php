<?php

use App\Http\Controllers\RefreshGenerationController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');

    // Each refresh can call Pixelforge, whose 60/minute limit is shared by everyone.
    Route::post('generations/{generation}/refresh', RefreshGenerationController::class)
        ->whereUuid('generation')
        ->middleware('throttle:10,1')
        ->name('generations.refresh');
});

require __DIR__.'/settings.php';
