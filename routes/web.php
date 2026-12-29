<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CameraPreviewController;
use App\Http\Controllers\EventSnapshotController;
use App\Http\Controllers\PersonPhotoController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\VehiclePhotoController;
use App\Livewire\Workspace;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::view('/login', 'auth.login')->name('login');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
});
Route::middleware('auth')->group(function () {
    Route::get('/', fn () => redirect()->route(Workspace::homeSectionFor(auth()->user()) ?? 'vehicle-events'));
    Route::get('/dashboard', fn () => redirect()->route(Workspace::homeSectionFor(auth()->user()) ?? 'vehicle-events'));
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::view('/password/change', 'auth.change-password')->name('password.change');
    Route::post('/password/change', [AuthController::class, 'changePassword'])->middleware('throttle:10,1')->name('password.update');
    Route::get('/reports/movements.csv', ReportController::class)->name('reports.movements');
    Route::post('/backups/upload', [BackupController::class, 'upload'])->name('backups.upload');
    Route::get('/backups/{backup}/download', [BackupController::class, 'download'])->name('backups.download');
    Route::post('/backups/{backup}/restore', [BackupController::class, 'restore'])->name('backups.restore');
    Route::get('/vehicles/{vehicle}/photo', VehiclePhotoController::class)->name('vehicles.photo');
    Route::get('/people/{person}/photo', PersonPhotoController::class)->name('people.photo');
    Route::get('/cameras/{camera}/preview', CameraPreviewController::class)->whereNumber('camera')->name('cameras.preview');
    Route::get('/snapshots/{snapshot}', EventSnapshotController::class)->name('snapshots.show');
    foreach (Workspace::SECTIONS as $section => $definition) {
        Route::get('/'.$section, Workspace::class)->defaults('section', $section)->name($section);
    }
});
