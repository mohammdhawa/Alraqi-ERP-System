<?php

declare(strict_types=1);

use App\Modules\Custody\Controllers\CustodyController;
use App\Modules\Custody\Controllers\DeductionController;
use App\Modules\Custody\Controllers\HandoverController;
use App\Modules\Custody\Controllers\IncidentController;
use App\Modules\Custody\Controllers\ItemController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Custody — العهد, under /api/custody
|--------------------------------------------------------------------------
|
| Recording needs `custody.manage`. Reading is either permission, so it is
| `CustodyReach`'s to check and not a middleware's. One's own, signing and
| objecting are under /api/me; approving, refusing and withdrawing a deduction
| are the approvals' own endpoints.
|
*/

Route::middleware(['auth:sanctum', 'audit'])->name('custody.')->group(function () {
    Route::get('/', [CustodyController::class, 'index'])->name('index');
    Route::get('/export', [CustodyController::class, 'export'])->name('export');
    Route::get('/items/{item}', [ItemController::class, 'show'])->whereNumber('item')->name('items.show');
    Route::get('/options', [CustodyController::class, 'options'])->name('options');
    Route::get('/deductions/{deduction}', [DeductionController::class, 'show'])->whereNumber('deduction')->name('deductions.show');

    Route::middleware('permission:custody.manage')->group(function () {
        Route::get('/people', [CustodyController::class, 'people'])->name('people');

        Route::prefix('items')->name('items.')->whereNumber('item')->group(function () {
            Route::post('/', [ItemController::class, 'store'])->name('store');
            Route::patch('/{item}', [ItemController::class, 'update'])->name('update');
            Route::delete('/{item}', [ItemController::class, 'destroy'])->name('destroy');
            Route::post('/{item}/retire', [ItemController::class, 'retire'])->name('retire');
            Route::post('/{item}/restore', [ItemController::class, 'restore'])->name('restore');
        });

        Route::prefix('handovers')->name('handovers.')->whereNumber('handover')->group(function () {
            Route::post('/', [HandoverController::class, 'store'])->name('store');
            Route::patch('/{handover}', [HandoverController::class, 'update'])->name('update');
            Route::post('/{handover}/cancel', [HandoverController::class, 'cancel'])->name('cancel');
            Route::post('/{handover}/return', [HandoverController::class, 'takeBack'])->name('return');
            Route::patch('/{handover}/return', [HandoverController::class, 'correctReturn'])->name('return.correct');
            Route::post('/{handover}/incidents', [IncidentController::class, 'store'])->name('incidents.store');
        });

        Route::prefix('incidents')->name('incidents.')->whereNumber('incident')->group(function () {
            Route::patch('/{incident}', [IncidentController::class, 'update'])->name('update');
            Route::post('/{incident}/waive', [IncidentController::class, 'waive'])->name('waive');
            Route::post('/{incident}/deductions', [DeductionController::class, 'store'])->name('deductions.store');
        });

        Route::prefix('deductions')->name('deductions.')->whereNumber('deduction')->group(function () {
            Route::post('/{deduction}/cancel', [DeductionController::class, 'cancel'])->name('cancel');
            Route::post('/{deduction}/taken', [DeductionController::class, 'taken'])->name('taken');
        });
    });
});
