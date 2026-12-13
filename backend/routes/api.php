<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BarangayController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\ResolveLgu;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('login');
    // Field app (PWA): API tokens instead of the session cookie.
    Route::post('/tokens', [AuthController::class, 'issueToken'])->name('tokens.store');

    Route::middleware(['auth:sanctum', ResolveLgu::class])->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::delete('/tokens/current', [AuthController::class, 'revokeToken'])->name('tokens.destroy');
    });
});

Route::middleware(['auth:sanctum', ResolveLgu::class])->group(function () {
    Route::get('/barangays', [BarangayController::class, 'index'])->name('barangays.index');
});
