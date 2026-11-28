<?php

namespace FirstlightUI\Chat;

use FirstlightUI\ChatProtocol\Enums\ErrorCode;

/**
 * A failed call to the chat server. $error is null for network failures and
 * responses without a protocol error, which are worth retrying.
 */
final class ApiException extends \RuntimeException
{
    public function __construct(public readonly ?ErrorCode $error, string $message, public readonly int $status = 0)
    {
        parent::__construct($message);
    }

    /** Whether a message being sent should be marked failed rather than retried. */
    public function failsMessage(): bool
    {
        return $this->error?->failsMessage() ?? false;
    }
}
