<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Services;

use App\Modules\Announcements\Enums\AnnouncementAudience;
use App\Modules\Announcements\Exceptions\NoAudienceException;
use App\Modules\Announcements\Models\Announcement;
use App\Modules\Auth\Models\User;
use App\Modules\Auth\Services\NotificationService;
use App\Shared\Services\AttachmentStore;
use App\Shared\Support\NotificationEventCatalogue;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends an announcement (documents design §12). One transaction resolves the
 * recipients first, before anything is written (an audience of nobody is
 * refused), then writes the row, its recipients, its files and one
 * notification each. Only the push waits for the commit.
 *
 * IN CHUNKS: the recipient rows and the notifications go `$chunk` people to an
 * insert (500 by default), so a company-wide audience never passes MySQL's
 * 65,535-placeholder limit and never costs a query per person.
 *
 * A FILE IS NOT IN THE TRANSACTION: a throw inside it removes every file
 * already stored, so a failure leaves nothing on disk.
 */
final class AnnouncementSending
{
    public function __construct(
        private readonly AnnouncementAudiences $audiences,
        private readonly AttachmentStore $attachments,
        private readonly NotificationService $notifications,
        private readonly int $chunk = 500,
    ) {}

    /**
     * @param  array{title: string, body: string, audience: AnnouncementAudience, unit_id: int|null, attachments: array<int, UploadedFile>}  $input
     *
     * @throws NoAudienceException
     */
    public function send(User $sender, array $input): Announcement
    {
        return DB::transaction(function () use ($sender, $input): Announcement {
            $recipients = $this->audiences->resolve($input['audience'], $input['unit_id'], $sender);

            if ($recipients === []) {
                throw new NoAudienceException;
            }

            $stored = [];

            try {
                $announcement = Announcement::create([
                    'sender_id'        => $sender->getKey(),
                    'title'            => $input['title'],
                    'body'             => $input['body'],
                    'audience'         => $input['audience'],
                    'unit_id'          => $input['audience'] === AnnouncementAudience::Unit ? $input['unit_id'] : null,
                    'recipients_count' => count($recipients),
                ]);

                $chunks = array_chunk($recipients, $this->chunk);

                foreach ($chunks as $chunk) {
                    DB::table('announcement_recipients')->insert(array_map(
                        static fn (int $userId): array => ['announcement_id' => $announcement->id, 'user_id' => $userId],
                        $chunk,
                    ));
                }

                foreach ($input['attachments'] as $file) {
                    $stored[] = $this->attachments->store($file, $announcement, $sender)->path;
                }

                $body = Str::limit($announcement->body, 200);

                foreach ($chunks as $chunk) {
                    $this->notifications->sendToUsers(
                        $chunk,
                        $announcement->title,
                        $body,
                        NotificationEventCatalogue::ANNOUNCEMENT_SENT,
                        $announcement,
                    );
                }

                return $announcement;
            } catch (Throwable $e) {
                $this->attachments->deleteFiles($stored);

                throw $e;
            }
        });
    }
}
