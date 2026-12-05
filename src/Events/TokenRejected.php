<?php

namespace Mpociot\ClaudeCode\Events;

use Mpociot\ClaudeCode\Exceptions\InvalidTokenException;

/**
 * Dispatched when Claude rejects the OAuth token, such as when it expired, even if the agent then fails over to another provider.
 */
class TokenRejected
{
    public function __construct(
        public string $provider,
        public InvalidTokenException $exception,
    ) {}
}
