<?php

namespace BeyondCode\ClaudeCode\Events;

use BeyondCode\ClaudeCode\Exceptions\InvalidTokenException;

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
