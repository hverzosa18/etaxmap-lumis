<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BarangayController;
use App\Http\Controllers\BoundaryImportController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Lgu\LguController;
use App\Http\Controllers\Lgu\UserController;
use App\Http\Controllers\OwnerController;
use App\Http\Controllers\ParcelController;
use App\Http\Controllers\ParcelHistoryController;
use App\Http\Controllers\ParcelMapController;
use App\Http\Controllers\ParcelShapeController;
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
    Route::post('/barangays', [BarangayController::class, 'store'])->name('barangays.store');
    Route::get('/barangays/{barangay}', [BarangayController::class, 'show'])->whereNumber('barangay')->name('barangays.show');
    Route::patch('/barangays/{barangay}', [BarangayController::class, 'update'])->whereNumber('barangay')->name('barangays.update');

    // Barangay boundary uploads (plan Day 14).
    Route::get('/boundary-imports', [BoundaryImportController::class, 'index'])->name('boundary-imports.index');
    Route::post('/boundary-imports', [BoundaryImportController::class, 'store'])->name('boundary-imports.store');
    Route::get('/boundary-imports/{boundaryImport}', [BoundaryImportController::class, 'show'])->name('boundary-imports.show');
    Route::put('/boundary-imports/{boundaryImport}/matches', [BoundaryImportController::class, 'updateMatches'])->name('boundary-imports.matches');
    Route::post('/boundary-imports/{boundaryImport}/save', [BoundaryImportController::class, 'save'])->name('boundary-imports.save');
    Route::get('/barangays/boundaries', [BarangayController::class, 'boundaries'])->name('barangays.boundaries');
    Route::get('/barangays/outline', [BarangayController::class, 'outline'])->name('barangays.outline');

    // Owners and parcels (plan Days 16-18).
    Route::get('/owners', [OwnerController::class, 'index'])->name('owners.index');
    Route::get('/owners/similar', [OwnerController::class, 'similar'])->name('owners.similar');
    Route::post('/owners', [OwnerController::class, 'store'])->name('owners.store');
    Route::get('/owners/{owner}', [OwnerController::class, 'show'])->whereNumber('owner')->name('owners.show');
    Route::patch('/owners/{owner}', [OwnerController::class, 'update'])->whereNumber('owner')->name('owners.update');
    Route::delete('/owners/{owner}', [OwnerController::class, 'destroy'])->whereNumber('owner')->name('owners.destroy');

    Route::get('/parcels', [ParcelController::class, 'index'])->name('parcels.index');
    Route::get('/parcels/map', ParcelMapController::class)->name('parcels.map');
    Route::get('/parcels/by-pin/{pin}', [ParcelController::class, 'byPin'])->name('parcels.by-pin');
    Route::post('/parcels', [ParcelController::class, 'store'])->name('parcels.store');
    // Drawing tools (plan Days 32 and 34).
    Route::post('/parcels/shape-check', [ParcelShapeController::class, 'check'])->name('parcels.shape-check');
    Route::get('/parcels/{parcel}/shapes', [ParcelShapeController::class, 'versions'])->whereNumber('parcel')->name('parcels.shapes');
    Route::get('/parcels/{parcel}', [ParcelController::class, 'show'])->whereNumber('parcel')->name('parcels.show');
    Route::get('/parcels/{parcel}/history', ParcelHistoryController::class)->whereNumber('parcel')->name('parcels.history');
    Route::patch('/parcels/{parcel}', [ParcelController::class, 'update'])->whereNumber('parcel')->name('parcels.update');
    Route::delete('/parcels/{parcel}', [ParcelController::class, 'destroy'])->whereNumber('parcel')->name('parcels.destroy');

    // Users of the signed-in System Admin's LGU (plan Day 15).
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::post('/users', [UserController::class, 'store'])->name('users.store');
    Route::patch('/users/{user}', [UserController::class, 'update'])->whereNumber('user')->name('users.update');
    Route::put('/users/{user}/password', [UserController::class, 'resetPassword'])->whereNumber('user')->name('users.password');

    // The signed-in user's LGU (plan Days 11-12).
    Route::get('/lgu', [LguController::class, 'show'])->name('lgu.show');
    Route::patch('/lgu', [LguController::class, 'update'])->name('lgu.update');
    Route::put('/lgu/config', [LguController::class, 'updateConfig'])->name('lgu.config.update');
    Route::get('/lgu/logo', [LguController::class, 'logo'])->name('lgu.logo');
    Route::post('/lgu/logo', [LguController::class, 'uploadLogo'])->name('lgu.logo.store');
    Route::delete('/lgu/logo', [LguController::class, 'deleteLogo'])->name('lgu.logo.destroy');
});
