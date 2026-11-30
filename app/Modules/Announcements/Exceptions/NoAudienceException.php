<?php

declare(strict_types=1);

namespace App\Modules\Announcements\Exceptions;

use App\Shared\Exceptions\DomainException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The audience, resolved at sending, reaches no account besides the sender's.
 */
class NoAudienceException extends \RuntimeException implements DomainException
{
    public function __construct(string $message = 'لا يصل هذا الإعلان إلى أحد.')
    {
        parent::__construct($message);
    }

    public function statusCode(): int
    {
        return Response::HTTP_UNPROCESSABLE_ENTITY;
    }
}
