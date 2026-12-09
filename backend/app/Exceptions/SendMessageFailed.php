<?php

namespace App\Exceptions;

/**
 * A send that the dashboard should see as an error response (body + HTTP status).
 */
class SendMessageFailed extends \RuntimeException
{
    public function __construct(public readonly array $body, public readonly int $status)
    {
        parent::__construct($body['message'] ?? 'Send failed');
    }
}
