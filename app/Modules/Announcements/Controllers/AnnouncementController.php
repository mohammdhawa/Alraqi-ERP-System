<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Controllers;

use App\Modules\Announcements\Exceptions\AnnouncementDeletedException;
use App\Modules\Announcements\Exceptions\NotAnAnnouncementSenderException;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Announcements\Requests\SendAnnouncementRequest;
use App\Modules\Announcements\Resources\AnnouncementResource;
use App\Modules\Announcements\Services\AnnouncementSending;
use App\Modules\Auth\Models\User;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use App\Shared\Traits\ApiRespond;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The sender's side of announcements (documents design §12, §16): the
 * system administrator and the HR manager (`announcements.send`). Each sender
 * sees what they sent; the administrator sees every announcement (plan
 * call 7). A deleted one answers 410.
 */
class AnnouncementController extends Controller
{
    use ApiRespond;

    /** GET /api/announcements — newest first, with each one's recipient count. */
    public function index(Request $request): JsonResponse
    {
        $user = $this->sender($request);

        $page = Announcement::query()
            ->when(! $user->isSuperAdmin(), static fn ($query) => $query->where('sender_id', $user->getKey()))
            ->orderByDesc('id')
            ->with(AnnouncementResource::RELATIONS)
            ->paginate($this->perPage($request));

        return $this->paginated(AnnouncementResource::collection($page));
    }

    /** POST /api/announcements — send one; the recipients are fixed now. */
    public function store(SendAnnouncementRequest $request, AnnouncementSending $sending): JsonResponse
    {
        $announcement = $sending->send($request->user(), $request->toInput());

        return $this->created(
            data: AnnouncementResource::make($announcement->load(AnnouncementResource::RELATIONS))->resolve($request),
            message: 'تم إرسال الإعلان.',
        );
    }

    /** GET /api/announcements/{announcement} — its sender or the administrator. */
    public function show(Request $request, Announcement $announcement): JsonResponse
    {
        $this->refuseUnlessTheirs($request, $announcement);

        return $this->success(AnnouncementResource::make($announcement->load(AnnouncementResource::RELATIONS))->resolve($request));
    }

    /** GET /api/announcements/{announcement}/attachments/{attachment} */
    public function attachment(Request $request, Announcement $announcement, Attachment $attachment, AttachmentStore $store): StreamedResponse
    {
        $this->refuseUnlessTheirs($request, $announcement);

        // The route includes deleted rows for the announcement's 410; a
        // deleted file is simply not there.
        abort_if($attachment->trashed(), 404);

        return $store->stream($attachment);
    }

    /**
     * DELETE /api/announcements/{announcement} — its sender or the system
     * administrator soft-deletes it, with `deleted_by`. Its recipient rows and
     * files are kept for the trail; it leaves every list, and opening it
     * answers 410.
     */
    public function destroy(Request $request, Announcement $announcement): JsonResponse
    {
        $user = $this->refuseUnlessTheirs($request, $announcement);

        DB::transaction(static function () use ($announcement, $user): void {
            $announcement->update(['deleted_by' => $user->getKey()]);
            $announcement->delete();
        });

        return $this->success(message: 'تم حذف الإعلان.');
    }

    /** The caller, when they may send; otherwise the sender's 403 in its own words. */
    private function sender(Request $request): User
    {
        if (Gate::denies('announcements.send')) {
            throw new NotAnAnnouncementSenderException;
        }

        return $request->user();
    }

    /** A sender, its own (or any, for the administrator), and not deleted. */
    private function refuseUnlessTheirs(Request $request, Announcement $announcement): User
    {
        $user = $this->sender($request);

        abort_unless($user->isSuperAdmin() || $announcement->sender_id === (int) $user->getKey(), 403);

        if ($announcement->trashed()) {
            throw new AnnouncementDeletedException;
        }

        return $user;
    }
}
