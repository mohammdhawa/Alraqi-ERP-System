<?php

declare(strict_types=1);

use App\Modules\Announcements\Controllers\MyAnnouncementController;
use App\Modules\Approvals\Controllers\MyApprovalsController;
use App\Modules\Attendance\Controllers\MyAttendanceController;
use App\Modules\Documents\Controllers\DocumentAbilitiesController;
use App\Modules\Documents\Controllers\MySignatureController;
use App\Modules\Leave\Controllers\LeaveBalanceController;
use App\Modules\Leave\Controllers\MyLeaveController;
use App\Modules\Me\Controllers\DeviceTokenController;
use App\Modules\Me\Controllers\MyAttendanceDaysController;
use App\Modules\Me\Controllers\MyContractRenewalsController;
use App\Modules\Me\Controllers\MyContractsController;
use App\Modules\Me\Controllers\MyCustodyController;
use App\Modules\Me\Controllers\MyPapersController;
use App\Modules\Me\Controllers\MyPhotoController;
use App\Modules\Me\Controllers\MyProfileController;
use App\Modules\Me\Controllers\MyRequestsController;
use App\Modules\Me\Controllers\MySummaryController;
use App\Modules\Performance\Controllers\MyEvaluationController;
use App\Modules\Scheduling\Controllers\MyShiftSwapController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Me Module Routes — the caller's own surface
|--------------------------------------------------------------------------
|
| Loaded by ModuleServiceProvider under /api/me. This is the employee app's
| self-service surface (EMPLOYEE_APP_REQUIREMENTS.md §6, work order §4.8):
| profile, summary, attendance, leave and approvals land here as they are
| built. Device tokens are the first resident (work order §4.3).
|
| AUTHORIZATION MODEL: SELF-SCOPED (C7), for every route in this file. None
| carries a `permission:` middleware, because each acts only on the caller's
| own records and resolves them from the authenticated user, never from an id
| in the request. A route here that took somebody else's id would be a defect.
|
| MIDDLEWARE:
|   - auth:sanctum  every endpoint requires an authenticated user.
|   - audit         records a request-level trail for each action.
|
*/

Route::middleware(['auth:sanctum', 'audit'])->group(function () {
    // The caller's own employee record (work order §4.8), with their own pay
    // block and national id by the self rule — EmployeeResource::forSelf(),
    // never a viewSalary grant (requirements §6.1).
    Route::get('/profile', [MyProfileController::class, 'show'])
        ->name('me.profile');

    // The caller's own photo (§4.8; no photo is imported, 2026-10-14). A new
    // upload replaces the old one; nobody approves it (2026-10-19). Streamed,
    // never a URL.
    Route::post('/photo', [MyPhotoController::class, 'store'])
        ->name('me.photo.store');

    Route::get('/photo', [MyPhotoController::class, 'show'])
        ->name('me.photo.show');

    // The caller's own papers (employee file design §5, §8): everything
    // current on their record, HR's additions included, and what they sent. A
    // paper sent waits for HR and is on the record only once accepted.
    // Another's paper, or a previous copy, is a 404. Streamed, never a URL.
    Route::prefix('/papers')->name('me.papers.')->group(function () {
        Route::get('/', [MyPapersController::class, 'index'])->name('index');
        Route::get('/{document}/file', [MyPapersController::class, 'file'])->whereNumber('document')->name('file');
        Route::post('/uploads', [MyPapersController::class, 'send'])->name('uploads.store');
        Route::get('/uploads/{upload}/file', [MyPapersController::class, 'uploadFile'])->whereNumber('upload')->name('uploads.file');
        Route::post('/uploads/{upload}/withdraw', [MyPapersController::class, 'withdraw'])->whereNumber('upload')->name('uploads.withdraw');
    });

    // The caller's own contracts (contracts design §8, §10.3): kinds, dates and
    // the signed copy, read through /papers. Never HR's note or the opinion.
    Route::get('/contracts', [MyContractsController::class, 'index'])->name('me.contracts.index');

    // The contracts of the people the caller manages, from 30 days before they
    // end until renewed (contracts design §7). Who that is, is worked out on
    // every call; another's contract is a 404.
    Route::prefix('/contract-renewals')->name('me.contract-renewals.')->group(function () {
        Route::get('/', [MyContractRenewalsController::class, 'index'])->name('index');
        Route::put('/{contract}', [MyContractRenewalsController::class, 'update'])->whereNumber('contract')->name('update');
    });

    // What the caller was handed (custody design §5.2, §12): signing for it with
    // their saved signature, or saying that it is not so. Another's is a 404.
    Route::prefix('/custody')->name('me.custody.')->group(function () {
        Route::get('/', [MyCustodyController::class, 'index'])->name('index');
        Route::post('/sign', [MyCustodyController::class, 'sign'])->name('sign');
        Route::post('/{handover}/object', [MyCustodyController::class, 'object'])->whereNumber('handover')->name('object');
    });

    // The caller's own administrative requests (their design §4, §11): the
    // types they may ask for, with what each form needs, and sending one.
    Route::prefix('/requests')->name('me.requests.')->group(function () {
        Route::get('/', [MyRequestsController::class, 'index'])->name('index');
        Route::get('/types', [MyRequestsController::class, 'types'])->name('types');
        Route::post('/', [MyRequestsController::class, 'store'])->name('store');
    });

    // The caller's own signature (documents design §10.1): drawn once, the
    // first time one is needed (D14, D24), then only seen. No delete or
    // replace route for its owner (D15); the system administrator's is under
    // /api/hr/employees/{employee}/signature. Streamed, never a URL.
    Route::post('/signature', [MySignatureController::class, 'store'])
        ->name('me.signature.store');

    Route::get('/signature', [MySignatureController::class, 'show'])
        ->name('me.signature.show');

    // What the documents screens may offer the caller (API doc §20.18): a
    // hint for the client's menus, never the check itself.
    Route::get('/documents-abilities', DocumentAbilitiesController::class)
        ->name('me.documents-abilities');

    // The home screen (§4.8, requirements §6.2): one object of cards, each
    // null until its module can answer — today only salary (Stage 4).
    Route::get('/summary', [MySummaryController::class, 'show'])
        ->name('me.summary');

    // Push tokens. The body carries the token rather than the path: FCM
    // tokens are long and not guaranteed URL-safe, and legacy's client already
    // sends it this way.
    Route::post('/device-tokens', [DeviceTokenController::class, 'store'])
        ->name('me.device-tokens.store');

    Route::delete('/device-tokens', [DeviceTokenController::class, 'destroy'])
        ->name('me.device-tokens.destroy');

    // Attendance (work order §4.5). The logic is the Attendance module's; the
    // routes are here because they are the caller's own. No permission and no
    // flag: every active employee with an account records (Q7, 2026-10-16).
    Route::get('/attendance', [MyAttendanceController::class, 'index'])
        ->name('me.attendance.index');

    Route::post('/attendance', [MyAttendanceController::class, 'store'])
        ->name('me.attendance.store');

    Route::post('/attendance/sync', [MyAttendanceController::class, 'sync'])
        ->name('me.attendance.sync');

    // The month calendar (app spec A10): §14.3's day grid for the caller's
    // own employee, read through the same days() as /summary, so the
    // day-state precedence is decided in one place.
    Route::get('/attendance/days', [MyAttendanceDaysController::class, 'index'])
        ->name('me.attendance.days');

    // The caller's own record by id: a notification carries only the id
    // (API §6), and the app opens the day it is about (app slice 6, N1). A
    // colleague's record is a 404, as the selfie below.
    Route::get('/attendance/{record}', [MyAttendanceController::class, 'show'])
        ->whereNumber('record')
        ->name('me.attendance.show');

    // The caller's own selfie — streamed, never a URL (Q11). The id is looked
    // up among the caller's own records only: a colleague's is a 404.
    Route::get('/attendance/{record}/selfie', [MyAttendanceController::class, 'selfie'])
        ->whereNumber('record')
        ->name('me.attendance.selfie');

    // The approver's inbox (work order §4.6, design §7): the steps waiting
    // on the caller's employee now, or with ?status=decided what they
    // decided. The app's and the dashboard's (2026-10-14).
    Route::get('/approvals', [MyApprovalsController::class, 'index'])
        ->name('me.approvals.index');

    // Leave (work order §4.7). The caller's own balance for a year.
    Route::get('/leave-balance', [LeaveBalanceController::class, 'mine'])
        ->name('me.leave-balance');

    // The caller's own leave, with HR's excuses for them.
    Route::get('/leave-requests', [MyLeaveController::class, 'index'])
        ->name('me.leave-requests.index');

    // Filing — the chain is resolved, never chosen (Q1). Multipart, for the
    // files a sick leave needs.
    Route::post('/leave-requests', [MyLeaveController::class, 'store'])
        ->name('me.leave-requests.store');

    // Withdrawing — the engine's, before any decision (§9 Q1 = B). Looked up
    // among the caller's own leave only.
    Route::post('/leave-requests/{leaveRequest}/cancel', [MyLeaveController::class, 'cancel'])
        ->whereNumber('leaveRequest')
        ->name('me.leave-requests.cancel');

    // Duty exchanges (work shifts piece 2, spec §6.1): a guard trades one of
    // his duties for a colleague's; the direct manager decides. Only the two
    // guards see one.
    Route::get('/shift-swaps/options', [MyShiftSwapController::class, 'options'])
        ->name('me.shift-swaps.options');
    Route::get('/shift-swaps', [MyShiftSwapController::class, 'index'])
        ->name('me.shift-swaps.index');
    Route::post('/shift-swaps', [MyShiftSwapController::class, 'store'])
        ->name('me.shift-swaps.store');
    Route::get('/shift-swaps/{swap}', [MyShiftSwapController::class, 'show'])
        ->whereNumber('swap')
        ->name('me.shift-swaps.show');
    Route::post('/shift-swaps/{swap}/cancel', [MyShiftSwapController::class, 'cancel'])
        ->whereNumber('swap')
        ->name('me.shift-swaps.cancel');

    // The caller's own evaluations (evaluation design §11.2): the approved
    // result and its band, never the scores. Another's, or one not out yet,
    // is a 404.
    Route::prefix('/evaluations')->name('me.evaluations.')->group(function () {
        Route::get('/', [MyEvaluationController::class, 'index'])->name('index');
        Route::get('/{evaluation}', [MyEvaluationController::class, 'show'])->whereNumber('evaluation')->name('show');
        Route::post('/{evaluation}/acknowledge', [MyEvaluationController::class, 'acknowledge'])->whereNumber('evaluation')->name('acknowledge');
        Route::post('/{evaluation}/review-request', [MyEvaluationController::class, 'askReview'])->whereNumber('evaluation')->name('review-request');
    });

    // Announcements the caller received (documents design §12): only a
    // recipient sees one, anyone else gets 404; a deleted one answers 410 to
    // its recipients, so the bindings include it. The first open marks it read.
    Route::get('/announcements', [MyAnnouncementController::class, 'index'])
        ->name('me.announcements.index');
    Route::get('/announcements/{announcement}', [MyAnnouncementController::class, 'show'])
        ->whereNumber('announcement')
        ->withTrashed()
        ->name('me.announcements.show');
    Route::get('/announcements/{announcement}/attachments/{attachment}', [MyAnnouncementController::class, 'attachment'])
        ->whereNumber(['announcement', 'attachment'])
        ->withTrashed()
        ->scopeBindings()
        ->name('me.announcements.attachment');
});
