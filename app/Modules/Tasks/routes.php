<?php

declare(strict_types=1);

use App\Modules\Tasks\Controllers\TaskAttachmentController;
use App\Modules\Tasks\Controllers\TaskCollaboratorController;
use App\Modules\Tasks\Controllers\TaskCommentController;
use App\Modules\Tasks\Controllers\TaskController;
use App\Modules\Tasks\Controllers\TaskExtensionController;
use App\Modules\Tasks\Controllers\TaskSeriesController;
use App\Modules\Tasks\Controllers\TaskStatisticsController;
use App\Modules\Tasks\Controllers\TaskSubmissionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Tasks Module Routes
|--------------------------------------------------------------------------
|
| Loaded by ModuleServiceProvider under /api/tasks (tasks design §13). No
| permission: who may do what follows the org tree (§4) and is the services'
| to decide, with their own Arabic refusals. The one exception is HR's
| statistics, `tasks.statistics.view` (§9.4).
|
*/

// The series routes come first: `/series` is not a task id.
Route::middleware(['auth:sanctum', 'audit'])
    ->name('tasks.')
    ->group(function () {
        Route::get('/series', [TaskSeriesController::class, 'index'])->name('series.index');
        Route::post('/series', [TaskSeriesController::class, 'store'])->name('series.store');
        Route::get('/series/{series}', [TaskSeriesController::class, 'show'])->whereNumber('series')->name('series.show');
        Route::patch('/series/{series}', [TaskSeriesController::class, 'update'])->whereNumber('series')->name('series.update');
        Route::post('/series/{series}/stop', [TaskSeriesController::class, 'stop'])->whereNumber('series')->name('series.stop');
        Route::post('/series/{series}/attachments', [TaskSeriesController::class, 'addFiles'])
            ->whereNumber('series')->name('series.attachments.store');
        Route::delete('/series/{series}/attachments/{attachment}', [TaskSeriesController::class, 'removeFile'])
            ->whereNumber(['series', 'attachment'])->name('series.attachments.destroy');
        Route::get('/series/{series}/attachments/{attachment}', [TaskSeriesController::class, 'file'])
            ->whereNumber(['series', 'attachment'])->name('series.attachments.show');

        Route::get('/', [TaskController::class, 'index'])->name('index');
        Route::get('/assignable', [TaskController::class, 'assignable'])->name('assignable');
        Route::get('/collaborators/search', [TaskController::class, 'searchCollaborators'])->name('collaborators.search');
        // HR's counts and ratios (§9.4): no contents, so a permission, not the tree.
        Route::get('/statistics', TaskStatisticsController::class)
            ->middleware('permission:tasks.statistics.view')->name('statistics');
        Route::post('/', [TaskController::class, 'store'])->name('store');
        Route::get('/{task}', [TaskController::class, 'show'])->whereNumber('task')->name('show');
        Route::patch('/{task}', [TaskController::class, 'update'])->whereNumber('task')->name('update');
        Route::delete('/{task}', [TaskController::class, 'destroy'])->whereNumber('task')->name('destroy');
        Route::post('/{task}/cancel', [TaskController::class, 'cancel'])->whereNumber('task')->name('cancel');

        Route::post('/{task}/start', [TaskController::class, 'start'])->whereNumber('task')->name('start');
        Route::post('/{task}/submissions', [TaskSubmissionController::class, 'store'])
            ->whereNumber('task')->name('submissions.store');
        Route::post('/{task}/submissions/{submission}/accept', [TaskSubmissionController::class, 'accept'])
            ->whereNumber(['task', 'submission'])->scopeBindings()->name('submissions.accept');
        Route::post('/{task}/submissions/{submission}/return', [TaskSubmissionController::class, 'return'])
            ->whereNumber(['task', 'submission'])->scopeBindings()->name('submissions.return');

        Route::post('/{task}/extensions', [TaskExtensionController::class, 'store'])
            ->whereNumber('task')->name('extensions.store');
        Route::post('/{task}/extensions/{extension}/approve', [TaskExtensionController::class, 'approve'])
            ->whereNumber(['task', 'extension'])->scopeBindings()->name('extensions.approve');
        Route::post('/{task}/extensions/{extension}/reject', [TaskExtensionController::class, 'reject'])
            ->whereNumber(['task', 'extension'])->scopeBindings()->name('extensions.reject');

        Route::get('/{task}/comments', [TaskCommentController::class, 'index'])->whereNumber('task')->name('comments.index');
        Route::post('/{task}/comments', [TaskCommentController::class, 'store'])->whereNumber('task')->name('comments.store');
        Route::get('/{task}/attachments/{attachment}', TaskAttachmentController::class)
            ->whereNumber(['task', 'attachment'])->name('attachments.show');

        Route::post('/{task}/collaborators', [TaskCollaboratorController::class, 'store'])
            ->whereNumber('task')->name('collaborators.store');
        Route::delete('/{task}/collaborators/{employee}', [TaskCollaboratorController::class, 'destroy'])
            ->whereNumber(['task', 'employee'])->name('collaborators.destroy');
    });
