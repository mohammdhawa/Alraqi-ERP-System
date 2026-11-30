<?php

declare(strict_types=1);

use App\Modules\Announcements\Controllers\AnnouncementController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Announcements Module Routes
|--------------------------------------------------------------------------
|
| Loaded by ModuleServiceProvider under /api/announcements (documents design
| §12, §16). The sender's side is here; what a recipient received is under
| /api/me/announcements, in the Me module's route file.
|
| WHO: the system administrator or the HR manager (`announcements.send`),
| checked by the request or the controller so the refusal has its own words.
|
*/

Route::middleware(['auth:sanctum', 'audit'])
    ->name('announcements.')
    ->group(function () {
        // المرسلة — the caller's own; the administrator's are all of them.
        Route::get('/', [AnnouncementController::class, 'index'])->name('index');

        // إرسال إعلان — the recipients are fixed now.
        Route::post('/', [AnnouncementController::class, 'store'])->name('store');

        // A deleted one answers 410, so the bindings include it.
        Route::get('/{announcement}', [AnnouncementController::class, 'show'])
            ->whereNumber('announcement')
            ->withTrashed()
            ->name('show');
        // الحذف — its sender or the administrator; never edited.
        Route::delete('/{announcement}', [AnnouncementController::class, 'destroy'])
            ->whereNumber('announcement')
            ->withTrashed()
            ->name('destroy');
        Route::get('/{announcement}/attachments/{attachment}', [AnnouncementController::class, 'attachment'])
            ->whereNumber(['announcement', 'attachment'])
            ->withTrashed()
            ->scopeBindings()
            ->name('attachment');
    });
