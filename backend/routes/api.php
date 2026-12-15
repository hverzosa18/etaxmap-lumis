<?php

use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BarangayBoundaryController;
use App\Http\Controllers\BarangayController;
use App\Http\Controllers\BoundaryImportController;
use App\Http\Controllers\BplsSyncController;
use App\Http\Controllers\BuildingController;
use App\Http\Controllers\BusinessController;
use App\Http\Controllers\BusinessImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\InventoryReportController;
use App\Http\Controllers\Lgu\IntegrationKeyController;
use App\Http\Controllers\Lgu\LguController;
use App\Http\Controllers\Lgu\UserController;
use App\Http\Controllers\MachineryController;
use App\Http\Controllers\MachineryImportController;
use App\Http\Controllers\MapPrintController;
use App\Http\Controllers\MapScanController;
use App\Http\Controllers\MapSourceController;
use App\Http\Controllers\OwnerController;
use App\Http\Controllers\ParcelController;
use App\Http\Controllers\ParcelExportController;
use App\Http\Controllers\ParcelHistoryController;
use App\Http\Controllers\ParcelImportController;
use App\Http\Controllers\ParcelMapController;
use App\Http\Controllers\ParcelRetireController;
use App\Http\Controllers\ParcelShapeController;
use App\Http\Controllers\ParcelSplitMergeController;
use App\Http\Controllers\ParcelTileController;
use App\Http\Controllers\PhotoController;
use App\Http\Controllers\PinController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SectionController;
use App\Http\Middleware\ResolveLgu;
use App\Http\Middleware\RestrictIntegrationKeys;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class)->name('health');

Route::prefix('auth')->name('auth.')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->name('login');
    // Field app (PWA): API tokens instead of the session cookie.
    Route::post('/tokens', [AuthController::class, 'issueToken'])->name('tokens.store');

    Route::middleware(['auth:sanctum', ResolveLgu::class, RestrictIntegrationKeys::class])->group(function () {
        Route::get('/me', [AuthController::class, 'me'])->name('me');
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::delete('/tokens/current', [AuthController::class, 'revokeToken'])->name('tokens.destroy');
    });
});

Route::middleware(['auth:sanctum', ResolveLgu::class, RestrictIntegrationKeys::class])->group(function () {
    Route::get('/barangays', [BarangayController::class, 'index'])->name('barangays.index');
    Route::post('/barangays', [BarangayController::class, 'store'])->name('barangays.store');
    Route::get('/barangays/{barangay}', [BarangayController::class, 'show'])->whereNumber('barangay')->name('barangays.show');
    Route::patch('/barangays/{barangay}', [BarangayController::class, 'update'])->whereNumber('barangay')->name('barangays.update');
    // A barangay's outline edited on the Tax Map, with its earlier outlines.
    Route::get('/barangays/{barangay}/boundary', [BarangayBoundaryController::class, 'show'])->whereNumber('barangay')->name('barangays.boundary.show');
    Route::put('/barangays/{barangay}/boundary', [BarangayBoundaryController::class, 'update'])->whereNumber('barangay')->name('barangays.boundary.update');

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
    Route::get('/tiles/parcels/{z}/{x}/{y}.mvt', ParcelTileController::class)->whereNumber(['z', 'x', 'y'])
        ->withoutMiddleware('throttle:api')->middleware('throttle:tiles')->name('tiles.parcels');
    Route::post('/prints/tax-map', MapPrintController::class)->middleware('throttle:prints')->name('prints.tax-map');
    Route::get('/parcels/by-pin/{pin}', [ParcelController::class, 'byPin'])->name('parcels.by-pin');
    Route::post('/parcels', [ParcelController::class, 'store'])->name('parcels.store');
    // Drawing tools (plan Days 32 and 34).
    Route::post('/parcels/shape-check', [ParcelShapeController::class, 'check'])->name('parcels.shape-check');
    Route::get('/parcels/{parcel}/shapes', [ParcelShapeController::class, 'versions'])->whereNumber('parcel')->name('parcels.shapes');
    Route::get('/parcels/{parcel}', [ParcelController::class, 'show'])->whereNumber('parcel')->name('parcels.show');
    Route::get('/parcels/{parcel}/history', ParcelHistoryController::class)->whereNumber('parcel')->name('parcels.history');
    Route::patch('/parcels/{parcel}', [ParcelController::class, 'update'])->whereNumber('parcel')->name('parcels.update');
    Route::delete('/parcels/{parcel}', [ParcelController::class, 'destroy'])->whereNumber('parcel')->name('parcels.destroy');
    // Buildings (plan Days 56-58).
    Route::get('/buildings/map', [BuildingController::class, 'map'])->name('buildings.map');
    Route::get('/buildings/options', [BuildingController::class, 'options'])->name('buildings.options');
    Route::get('/parcels/{parcel}/buildings', [BuildingController::class, 'index'])->whereNumber('parcel')->name('parcels.buildings.index');
    Route::post('/parcels/{parcel}/buildings', [BuildingController::class, 'store'])->whereNumber('parcel')->name('parcels.buildings.store');
    Route::get('/buildings/{building}', [BuildingController::class, 'show'])->whereNumber('building')->name('buildings.show');
    Route::patch('/buildings/{building}', [BuildingController::class, 'update'])->whereNumber('building')->name('buildings.update');
    Route::delete('/buildings/{building}', [BuildingController::class, 'destroy'])->whereNumber('building')->name('buildings.destroy');
    // Businesses (plan Days 66-68).
    Route::get('/businesses', [BusinessController::class, 'search'])->name('businesses.search');
    Route::get('/businesses/map', [BusinessController::class, 'map'])->name('businesses.map');
    Route::get('/businesses/options', [BusinessController::class, 'options'])->name('businesses.options');
    Route::post('/businesses/import', BusinessImportController::class)->name('businesses.import');
    Route::get('/parcels/{parcel}/businesses', [BusinessController::class, 'index'])->whereNumber('parcel')->name('parcels.businesses.index');
    Route::post('/parcels/{parcel}/businesses', [BusinessController::class, 'store'])->whereNumber('parcel')->name('parcels.businesses.store');
    Route::get('/businesses/{business}', [BusinessController::class, 'show'])->whereNumber('business')->name('businesses.show');
    Route::patch('/businesses/{business}', [BusinessController::class, 'update'])->whereNumber('business')->name('businesses.update');
    Route::delete('/businesses/{business}', [BusinessController::class, 'destroy'])->whereNumber('business')->name('businesses.destroy');
    // The BPLS integration contract (plan Day 69; docs/integrations/bpls.md).
    Route::post('/integrations/bpls/businesses', BplsSyncController::class)->middleware('throttle:60,1')->name('integrations.bpls.businesses');
    Route::get('/lgu/integration-keys', [IntegrationKeyController::class, 'index'])->name('lgu.integration-keys.index');
    Route::post('/lgu/integration-keys', [IntegrationKeyController::class, 'store'])->name('lgu.integration-keys.store');
    Route::delete('/lgu/integration-keys/{key}', [IntegrationKeyController::class, 'destroy'])->whereNumber('key')->name('lgu.integration-keys.destroy');

    // Machinery (plan Days 61-64).
    Route::get('/machinery/options', [MachineryController::class, 'options'])->name('machinery.options');
    Route::post('/machinery/import', MachineryImportController::class)->name('machinery.import');
    Route::get('/parcels/{parcel}/machinery', [MachineryController::class, 'index'])->whereNumber('parcel')->name('parcels.machinery.index');
    Route::post('/parcels/{parcel}/machinery', [MachineryController::class, 'store'])->whereNumber('parcel')->name('parcels.machinery.store');
    Route::get('/machinery/{machinery}', [MachineryController::class, 'show'])->whereNumber('machinery')->name('machinery.show');
    Route::patch('/machinery/{machinery}', [MachineryController::class, 'update'])->whereNumber('machinery')->name('machinery.update');
    Route::delete('/machinery/{machinery}', [MachineryController::class, 'destroy'])->whereNumber('machinery')->name('machinery.destroy');
    // Photos of buildings and parcels (plan Days 59-60).
    Route::get('/search', SearchController::class)->middleware('throttle:120,1')->name('search');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/reports/inventory', [InventoryReportController::class, 'show'])->name('reports.inventory');
    Route::get('/reports/inventory/export', [InventoryReportController::class, 'export'])->name('reports.inventory.export');
    Route::get('/roles', RoleController::class)->name('roles.index');

    Route::get('/parcels/{parcel}/documents', [DocumentController::class, 'index'])->whereNumber('parcel')->name('parcels.documents.index');
    Route::post('/parcels/{parcel}/documents', [DocumentController::class, 'store'])->whereNumber('parcel')->name('parcels.documents.store');
    Route::get('/documents/{document}/file', [DocumentController::class, 'file'])->whereNumber('document')->name('documents.file');
    Route::patch('/documents/{document}', [DocumentController::class, 'update'])->whereNumber('document')->name('documents.update');
    Route::delete('/documents/{document}', [DocumentController::class, 'destroy'])->whereNumber('document')->name('documents.destroy');

    Route::get('/photos/map', [PhotoController::class, 'map'])->name('photos.map');
    Route::get('/buildings/{building}/photos', [PhotoController::class, 'buildingIndex'])->whereNumber('building')->name('buildings.photos.index');
    Route::post('/buildings/{building}/photos', [PhotoController::class, 'buildingStore'])->whereNumber('building')->name('buildings.photos.store');
    Route::get('/parcels/{parcel}/photos', [PhotoController::class, 'parcelIndex'])->whereNumber('parcel')->name('parcels.photos.index');
    Route::post('/parcels/{parcel}/photos', [PhotoController::class, 'parcelStore'])->whereNumber('parcel')->name('parcels.photos.store');
    Route::get('/photos/{photo}/file', [PhotoController::class, 'file'])->whereNumber('photo')->name('photos.file');
    Route::patch('/photos/{photo}', [PhotoController::class, 'update'])->whereNumber('photo')->name('photos.update');
    Route::delete('/photos/{photo}', [PhotoController::class, 'destroy'])->whereNumber('photo')->name('photos.destroy');
    // Retiring a parcel on its own, and undoing it (Assessors).
    Route::post('/parcels/{parcel}/retire', [ParcelRetireController::class, 'retire'])->whereNumber('parcel')->name('parcels.retire');
    Route::post('/parcels/{parcel}/restore', [ParcelRetireController::class, 'restore'])->whereNumber('parcel')->name('parcels.restore');

    // Split and merge (plan Days 36-37).
    Route::post('/parcels/merge', [ParcelSplitMergeController::class, 'merge'])->name('parcels.merge');
    Route::post('/parcels/{parcel}/split', [ParcelSplitMergeController::class, 'split'])->whereNumber('parcel')->name('parcels.split');

    // PIN assignment (plan Days 38 and 40).
    Route::get('/pins/pending', [PinController::class, 'pending'])->name('pins.pending');
    Route::post('/pins/assign', [PinController::class, 'assignMany'])->name('pins.assign-many');
    Route::get('/pins/retired', [PinController::class, 'retired'])->name('pins.retired');
    Route::post('/parcels/{parcel}/pin', [PinController::class, 'assign'])->whereNumber('parcel')->name('parcels.pin');
    Route::post('/parcels/{parcel}/pin-requests', [PinController::class, 'requestPin'])->whereNumber('parcel')->name('parcels.pin-requests');
    Route::get('/pin-requests', [PinController::class, 'requests'])->name('pin-requests.index');
    Route::post('/pin-requests/{pinRequest}/approve', [PinController::class, 'approve'])->whereNumber('pinRequest')->name('pin-requests.approve');
    Route::post('/pin-requests/{pinRequest}/reject', [PinController::class, 'reject'])->whereNumber('pinRequest')->name('pin-requests.reject');

    // Tax map sections (plan Day 39).
    Route::get('/sections', [SectionController::class, 'index'])->name('sections.index');
    Route::get('/sections/map', [SectionController::class, 'map'])->name('sections.map');
    Route::post('/sections', [SectionController::class, 'store'])->name('sections.store');
    Route::post('/sections/trace', [SectionController::class, 'trace'])->name('sections.trace');

    // Extra map layers (plan Day 48): outside tile services and cadastral scans.
    Route::get('/map/sources', MapSourceController::class)->name('map.sources');
    Route::get('/scans', [MapScanController::class, 'index'])->name('scans.index');
    Route::post('/scans', [MapScanController::class, 'store'])->name('scans.store');
    Route::get('/scans/{mapScan}', [MapScanController::class, 'show'])->whereNumber('mapScan')->name('scans.show');
    Route::patch('/scans/{mapScan}', [MapScanController::class, 'update'])->whereNumber('mapScan')->name('scans.update');
    Route::delete('/scans/{mapScan}', [MapScanController::class, 'destroy'])->whereNumber('mapScan')->name('scans.destroy');
    Route::get('/scans/{mapScan}/tiles/{z}/{x}/{y}.png', [MapScanController::class, 'tile'])
        ->whereNumber(['mapScan', 'z', 'x', 'y'])->withoutMiddleware('throttle:api')->middleware('throttle:tiles')->name('scans.tile');

    // Parcel exports (plan Day 46).
    Route::get('/exports', [ParcelExportController::class, 'index'])->name('exports.index');
    Route::post('/exports', [ParcelExportController::class, 'store'])->name('exports.store');
    Route::get('/exports/{parcelExport}', [ParcelExportController::class, 'show'])->name('exports.show');
    Route::get('/exports/{parcelExport}/download', [ParcelExportController::class, 'download'])->name('exports.download');
    Route::delete('/exports/{parcelExport}', [ParcelExportController::class, 'destroy'])->name('exports.destroy');

    // Data imports (plan Week 8).
    Route::get('/imports', [ParcelImportController::class, 'index'])->name('imports.index');
    Route::post('/imports', [ParcelImportController::class, 'store'])->name('imports.store');
    Route::get('/imports/{parcelImport}', [ParcelImportController::class, 'show'])->name('imports.show');
    Route::put('/imports/{parcelImport}/mapping', [ParcelImportController::class, 'mapping'])->name('imports.mapping');
    Route::get('/imports/{parcelImport}/rows', [ParcelImportController::class, 'rows'])->name('imports.rows');
    Route::get('/imports/{parcelImport}/map', [ParcelImportController::class, 'map'])->name('imports.map');
    Route::get('/imports/{parcelImport}/report', [ParcelImportController::class, 'report'])->name('imports.report');
    Route::post('/imports/{parcelImport}/commit', [ParcelImportController::class, 'commit'])->name('imports.commit');
    Route::delete('/imports/{parcelImport}', [ParcelImportController::class, 'destroy'])->name('imports.destroy');
    Route::get('/sections/{section}', [SectionController::class, 'show'])->whereNumber('section')->name('sections.show');
    Route::patch('/sections/{section}', [SectionController::class, 'update'])->whereNumber('section')->name('sections.update');
    Route::delete('/sections/{section}', [SectionController::class, 'destroy'])->whereNumber('section')->name('sections.destroy');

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
