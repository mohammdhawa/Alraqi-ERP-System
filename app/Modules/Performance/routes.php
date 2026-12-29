<?php

declare(strict_types=1);

use App\Modules\Performance\Controllers\BatchController;
use App\Modules\Performance\Controllers\CycleController;
use App\Modules\Performance\Controllers\EvaluationController;
use App\Modules\Performance\Controllers\MonthlyBoardController;
use App\Modules\Performance\Controllers\NoteController;
use App\Modules\Performance\Controllers\PartController;
use App\Modules\Performance\Controllers\PlanController;
use App\Modules\Performance\Controllers\ReportController;
use App\Modules\Performance\Controllers\ReviewRequestController;
use App\Modules\Performance\Controllers\RuleController;
use App\Modules\Performance\Controllers\StepController;
use App\Modules\Performance\Controllers\TemplateController;
use App\Modules\Performance\Controllers\TemplateVersionController;
use App\Modules\Performance\Services\Reports\PerformanceReports;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Performance Module Routes
|--------------------------------------------------------------------------
|
| Loaded by ModuleServiceProvider under /api/performance (evaluation design
| §14). Setup is by permission, company-wide only. Evaluating follows
| position, not a permission; so will reviewing, verifying and approving (§10).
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

    // No permission here: `EntryPeople` answers by position, and by HR's
    // entry permission within its scope.
    Route::prefix('evaluations')->name('evaluations.')->group(function () {
        Route::get('/', [EvaluationController::class, 'index'])->name('index');
        Route::get('/filters', [EvaluationController::class, 'filters'])->name('filters');
        Route::post('/submit-hr', [PartController::class, 'submitHr'])->name('submit-hr');

        // Cut to what the caller may see: `EvaluationReaders`.
        Route::get('/{evaluation}', [EvaluationController::class, 'show'])->whereNumber('evaluation')->name('show');

        // Whoever holds the step: `EvaluationSteps`.
        Route::post('/{evaluation}/pass', [StepController::class, 'pass'])->whereNumber('evaluation')->name('pass');
        Route::post('/{evaluation}/return', [StepController::class, 'return'])->whereNumber('evaluation')->name('return');
        Route::post('/{evaluation}/reopen', [StepController::class, 'reopen'])->whereNumber('evaluation')->name('reopen');

        // The employee's request for another look; they ask under /api/me.
        Route::prefix('/{evaluation}/review-request')->whereNumber('evaluation')->name('review-request.')->group(function () {
            Route::post('/decide', [ReviewRequestController::class, 'decide'])->name('decide');
            Route::post('/confirm', [ReviewRequestController::class, 'confirm'])->name('confirm');
            Route::post('/send-back', [ReviewRequestController::class, 'sendBack'])->name('send-back');
        });

        Route::prefix('/{evaluation}/parts/{part}')->whereNumber('evaluation')->whereIn('part', ['manager', 'hr'])->name('parts.')->group(function () {
            Route::get('/', [PartController::class, 'show'])->name('show');
            Route::put('/', [PartController::class, 'draft'])->name('draft');
            Route::post('/submit', [PartController::class, 'submit'])->name('submit');
        });
    });

    // المدير العام's: `Batches` refuses everyone else.
    Route::get('/batches', [BatchController::class, 'index'])->name('batches.index');
    Route::prefix('/cycles/{cycle}/batches/{division}')->whereNumber(['cycle', 'division'])->name('batches.')->group(function () {
        Route::get('/', [BatchController::class, 'show'])->name('show');
        Route::post('/approve', [BatchController::class, 'approve'])->name('approve');
    });

    // `ImprovementPlans` says whose; a task is the tasks module's to give.
    Route::prefix('plans')->name('plans.')->group(function () {
        Route::get('/', [PlanController::class, 'index'])->name('index');
        Route::get('/{plan}', [PlanController::class, 'show'])->whereNumber('plan')->name('show');
        Route::post('/{plan}/tasks', [PlanController::class, 'storeTask'])->whereNumber('plan')->name('tasks.store');
    });

    // Reports by position, widened by `performance.reports.view`: `ReportReach`.
    Route::get('/reports/filters', [ReportController::class, 'filters'])->name('reports.filters');
    Route::get('/reports/{report}', [ReportController::class, 'show'])->whereIn('report', PerformanceReports::REPORTS)->name('reports.show');
    Route::get('/monthly/filters', [MonthlyBoardController::class, 'filters'])->name('monthly.filters');
    Route::get('/monthly', [MonthlyBoardController::class, 'show'])->name('monthly');

    // By position too: `PerformanceNotes` says who writes and who reads.
    Route::prefix('notes')->name('notes.')->group(function () {
        Route::get('/', [NoteController::class, 'index'])->name('index');
        Route::get('/people', [NoteController::class, 'people'])->name('people');
        Route::post('/', [NoteController::class, 'store'])->name('store');
        Route::get('/{note}/attachments/{attachment}', [NoteController::class, 'attachment'])->whereNumber(['note', 'attachment'])->name('attachment');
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
