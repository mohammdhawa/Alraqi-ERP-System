<?php

declare(strict_types=1);

use App\Modules\Requests\Controllers\RequestController;
use App\Modules\Requests\Controllers\RequestTypeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Administrative requests, under /api/requests
|--------------------------------------------------------------------------
|
| Sending one and one's own list are under /api/me; deciding, withdrawing and
| reassigning are the approvals' own endpoints.
|
*/

Route::middleware(['auth:sanctum', 'audit'])->name('requests.')->group(function () {
    Route::get('/', [RequestController::class, 'index'])->middleware('permission:hr.requests.view')->name('index');

    Route::prefix('types')->name('types.')->middleware('permission:hr.requests.types.manage')->whereNumber('administrativeRequestType')->group(function () {
        Route::get('/', [RequestTypeController::class, 'index'])->name('index');
        Route::post('/', [RequestTypeController::class, 'store'])->name('store');
        Route::patch('/{administrativeRequestType}', [RequestTypeController::class, 'update'])->name('update');
        Route::delete('/{administrativeRequestType}', [RequestTypeController::class, 'destroy'])->name('destroy');
    });

    // Named in full, so as not to meet the HTTP request in a controller.
    Route::prefix('{administrativeRequest}')->whereNumber(['administrativeRequest', 'attachment'])
        ->middleware('can:view,administrativeRequest')->scopeBindings()->group(function () {
            Route::get('/', [RequestController::class, 'show'])->name('show');
            Route::get('/attachments/{attachment}', [RequestController::class, 'attachment'])->name('attachment');
        });
});
