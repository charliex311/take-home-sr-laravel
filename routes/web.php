<?php

use App\Http\Controllers\EstimateController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\RefreshGenerationController;
use Illuminate\Support\Facades\Route;

// The product is the generate page; guests are sent to log in first.
Route::redirect('/', '/generate')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::redirect('dashboard', '/generate')->name('dashboard');

    Route::get('generate', [GenerationController::class, 'create'])->name('generations.create');

    Route::get('generations', [GenerationController::class, 'index'])->name('generations.index');

    Route::post('generations', [GenerationController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('generations.store');

    // Called as the user types (debounced); only reads cached pricing.
    Route::post('generations/estimate', EstimateController::class)
        ->middleware('throttle:60,1')
        ->name('generations.estimate');

    // Each refresh can call Pixelforge, whose 60/minute limit is shared by everyone.
    Route::post('generations/{generation}/refresh', RefreshGenerationController::class)
        ->whereUuid('generation')
        ->middleware('throttle:10,1')
        ->name('generations.refresh');
});

require __DIR__.'/settings.php';
