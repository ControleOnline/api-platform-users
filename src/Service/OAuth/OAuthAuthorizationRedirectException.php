<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

/**
 * Authorization request error raised only after client_id and redirect_uri
 * were verified against the signed client registration. RFC 6749 §4.1.2.1:
 * such errors are returned to the registered redirect_uri, never to an
 * unverified one (open redirect). Extends InvalidArgumentException so
 * callers that do not redirect keep answering a plain 400.
 */
final class OAuthAuthorizationRedirectException extends \InvalidArgumentException
{
    public function __construct(
        private readonly string $error,
        private readonly string $description,
        private readonly string $redirectUri,
    ) {
        parent::__construct($description);
    }

    public function getError(): string
    {
        return $this->error;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /** Registered redirect_uri with error, error_description and (when valid) state appended. */
    public function getRedirectUri(): string
    {
        return $this->redirectUri;
    }
}
