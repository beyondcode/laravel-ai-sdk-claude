<?php

namespace BeyondCode\ClaudeCode\Exceptions;

use Laravel\Ai\Exceptions\FailoverableException;

/**
 * Claude rejected the OAuth token, because it expired, was revoked, or is not a valid token.
 *
 * It is failoverable, so an agent with another provider in its list keeps working while the token is renewed.
 */
class InvalidTokenException extends ClaudeCodeException implements FailoverableException
{
    public function __construct(public string $provider, string $reason)
    {
        parent::__construct("Claude rejected the OAuth token of AI provider [{$provider}]. Run `claude setup-token` to create a new one. {$reason}", 401);
    }
}
