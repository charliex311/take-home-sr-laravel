<?php

use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\CreditsController;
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
        ->middleware('throttle:generate')
        ->name('generations.store');

    // Called as the user types (debounced); only reads cached pricing.
    Route::post('generations/estimate', EstimateController::class)
        ->middleware('throttle:estimate')
        ->name('generations.estimate');

    // Each refresh can call Pixelforge, whose 60/minute limit is shared by everyone.
    Route::post('generations/{generation}/refresh', RefreshGenerationController::class)
        ->whereUuid('generation')
        ->middleware('throttle:refresh')
        ->name('generations.refresh');

    Route::get('credits', [CreditsController::class, 'index'])->name('credits.index');

    // Fake purchases; the browser's idempotency key makes a double click buy once.
    Route::post('credits/purchases', [CreditsController::class, 'store'])
        ->middleware('throttle:credits')
        ->name('credits.purchase');

    // Gated by ADMIN_EMAILS (see AppServiceProvider). Reconciling calls
    // Pixelforge's usage endpoint, so it is throttled too.
    Route::get('admin/report', ReportController::class)
        ->middleware(['can:view-admin-report', 'throttle:admin-report'])
        ->name('admin.report');
});

require __DIR__.'/settings.php';
