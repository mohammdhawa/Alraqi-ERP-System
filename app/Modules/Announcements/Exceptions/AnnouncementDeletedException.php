<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The announcement was deleted (documents design §12). Its recipients may
 * still tap its notification, so it answers 410, not 404.
 */
class AnnouncementDeletedException extends \RuntimeException implements DomainException
{
    public function __construct(string $message = 'حُذف هذا الإعلان.')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return Response::HTTP_GONE;
    }
}
