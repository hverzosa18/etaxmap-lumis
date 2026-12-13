<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BarangayController;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\SetPermissionsTeam;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('login');

    Route::middleware(['auth:sanctum', SetPermissionsTeam::class])->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    });
});

Route::middleware(['auth:sanctum', SetPermissionsTeam::class])->group(function () {
    Route::get('/barangays', [BarangayController::class, 'index'])->name('barangays.index');
});
