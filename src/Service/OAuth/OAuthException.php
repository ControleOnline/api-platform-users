<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * OAuth protocol error carrying the RFC 6749 error code returned to clients.
 * Extends InvalidArgumentException so existing callers keep treating it as a
 * client error (never as a transient server failure).
 */
final class OAuthException extends \InvalidArgumentException
{
    public function __construct(
        private readonly string $error,
        string $message = '',
    ) {
        parent::__construct($message !== '' ? $message : $error);
    }

    public function getError(): string
    {
        return $this->error;
    }
}
