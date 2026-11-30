<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Controllers;

use App\Modules\Announcements\Exceptions\AnnouncementDeletedException;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Announcements\Resources\AnnouncementResource;
use App\Modules\Auth\Models\User;
use App\Shared\Models\Attachment;
use App\Shared\Services\AttachmentStore;
use App\Shared\Traits\ApiRespond;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the caller received (documents design §12), under /api/me: only a
 * recipient sees an announcement — anyone else gets 404, even for an id that
 * exists — and a deleted one answers 410 to its recipients. The recipients
 * were fixed when it was sent.
 */
class MyAnnouncementController extends Controller
{
    use ApiRespond;

    /** GET /api/me/announcements — newest first, each with the caller's read_at. */
    public function index(Request $request): JsonResponse
    {
        $page = $this->received($request->user())
            ->orderByDesc('announcements.id')
            ->with(AnnouncementResource::RELATIONS)
            ->paginate($this->perPage($request));

        return $this->paginated(AnnouncementResource::collection($page));
    }

    /** GET /api/me/announcements/{announcement} — the first open marks it read. */
    public function show(Request $request, Announcement $announcement): JsonResponse
    {
        $user = $request->user();
        $this->refuseUnlessReceived($user, $announcement);

        DB::table('announcement_recipients')
            ->where('announcement_id', $announcement->id)
            ->where('user_id', $user->getKey())
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        $received = $this->received($user)
            ->whereKey($announcement->id)
            ->with(AnnouncementResource::RELATIONS)
            ->firstOrFail();

        return $this->success(AnnouncementResource::make($received)->resolve($request));
    }

    /** GET /api/me/announcements/{announcement}/attachments/{attachment} */
    public function attachment(Request $request, Announcement $announcement, Attachment $attachment, AttachmentStore $store): StreamedResponse
    {
        $this->refuseUnlessReceived($request->user(), $announcement);

        // The route includes deleted rows for the announcement's 410; a
        // deleted file is simply not there.
        abort_if($attachment->trashed(), 404);

        return $store->stream($attachment);
    }

    /** The live announcements the user received, with their own read_at. */
    private function received(User $user): Builder
    {
        return Announcement::query()
            ->join('announcement_recipients', 'announcement_recipients.announcement_id', '=', 'announcements.id')
            ->where('announcement_recipients.user_id', $user->getKey())
            ->select('announcements.*', 'announcement_recipients.read_at as my_read_at');
    }

    /**
     * 404 for anyone who did not receive it, before saying whether it was
     * deleted; 410 for a recipient of a deleted one.
     */
    private function refuseUnlessReceived(User $user, Announcement $announcement): void
    {
        $received = DB::table('announcement_recipients')
            ->where('announcement_id', $announcement->id)
            ->where('user_id', $user->getKey())
            ->exists();

        abort_unless($received, 404);

        if ($announcement->trashed()) {
            throw new AnnouncementDeletedException;
        }
    }
}
