<?php

use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\PortalController;
use App\Http\Middleware\ActiveEmployee;
use App\Http\Middleware\PortalResponse;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->middleware([PortalResponse::class, 'throttle:portal'])->group(function () {
    Route::get('csrf', [PortalController::class, 'csrf']);
    Route::post('login', [PortalController::class, 'login'])->middleware('throttle:portal-login');
    Route::post('logout', [PortalController::class, 'logout']);

    Route::middleware(ActiveEmployee::class)->group(function () {
        Route::get('session', [PortalController::class, 'session'])->name('portal.session');
        Route::post('password', [PortalController::class, 'changePassword'])->name('portal.password');
        Route::get('snapshot', [PortalController::class, 'snapshot']);
        Route::get('records/{module}', [PortalController::class, 'index']);
        Route::get('records/{module}/{id}', [PortalController::class, 'show']);
        Route::post('records/{module}', [PortalController::class, 'mutate']);
        Route::match(['put', 'patch', 'delete'], 'records/{module}/{id}', [PortalController::class, 'mutate']);
        Route::get('records/{module}/{id}/files', [AttachmentController::class, 'index']);
        Route::post('records/{module}/{id}/files', [AttachmentController::class, 'store']);
        Route::get('records/{module}/{id}/files/{file}', [AttachmentController::class, 'show']);
        Route::post('records/{module}/{id}/files/{file}', [AttachmentController::class, 'replace']);
        Route::delete('records/{module}/{id}/files/{file}', [AttachmentController::class, 'destroy']);
    });
});
