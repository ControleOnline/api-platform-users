<?php

declare(strict_types=1);

namespace ControleOnline\Service;

/**
 * Transient OAuth infrastructure failure (cache, lock). Callers must answer 503, never 401 or
 * invalid_grant: MCP clients drop the connection and force a new login on those.
 */
final class OAuthTemporarilyUnavailableException extends \RuntimeException
{
}
