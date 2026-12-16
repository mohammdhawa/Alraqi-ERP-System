<?php

declare(strict_types=1);

use App\Modules\Performance\Controllers\CycleController;
use App\Modules\Performance\Controllers\RuleController;
use App\Modules\Performance\Controllers\TemplateController;
use App\Modules\Performance\Controllers\TemplateVersionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Performance Module Routes
|--------------------------------------------------------------------------
|
| Loaded by ModuleServiceProvider under /api/performance (evaluation design
| §14). Setup is by permission, company-wide only. Evaluating, reviewing,
| verifying and approving will follow position, not a permission (§10).
|
*/

Route::middleware(['auth:sanctum', 'audit'])->name('performance.')->group(function () {
    Route::middleware('permission:performance.cycles.manage')->prefix('cycles')->name('cycles.')->group(function () {
        Route::get('/', [CycleController::class, 'index'])->name('index');
        Route::post('/', [CycleController::class, 'store'])->name('store');
        Route::get('/{cycle}', [CycleController::class, 'show'])->whereNumber('cycle')->name('show');
        Route::get('/{cycle}/readiness', [CycleController::class, 'readiness'])->whereNumber('cycle')->name('readiness');
        Route::post('/{cycle}/start', [CycleController::class, 'start'])->whereNumber('cycle')->name('start');
        Route::post('/{cycle}/extensions', [CycleController::class, 'extend'])->whereNumber('cycle')->name('extend');
        Route::patch('/{cycle}', [CycleController::class, 'update'])->whereNumber('cycle')->name('update');
        Route::delete('/{cycle}', [CycleController::class, 'destroy'])->whereNumber('cycle')->name('destroy');
    });

    Route::middleware('permission:performance.templates.manage')->group(function () {
        Route::prefix('templates')->name('templates.')->group(function () {
            Route::get('/', [TemplateController::class, 'index'])->name('index');
            Route::post('/', [TemplateController::class, 'store'])->name('store');
            Route::patch('/{template}', [TemplateController::class, 'update'])->whereNumber('template')->name('update');
            Route::delete('/{template}', [TemplateController::class, 'destroy'])->whereNumber('template')->name('destroy');

            // Scoped: a version is reached only through its own template.
            Route::scopeBindings()->prefix('/{template}/versions')->whereNumber(['template', 'version'])->name('versions.')->group(function () {
                Route::post('/', [TemplateVersionController::class, 'store'])->name('store');
                Route::patch('/{version}', [TemplateVersionController::class, 'update'])->name('update');
                Route::delete('/{version}', [TemplateVersionController::class, 'destroy'])->name('destroy');
            });
        });

        Route::prefix('rules')->name('rules.')->group(function () {
            Route::get('/', [RuleController::class, 'index'])->name('index');
            Route::post('/', [RuleController::class, 'store'])->name('store');
            Route::patch('/{version}', [RuleController::class, 'update'])->whereNumber('version')->name('update');
            Route::delete('/{version}', [RuleController::class, 'destroy'])->whereNumber('version')->name('destroy');
        });
    });
});
