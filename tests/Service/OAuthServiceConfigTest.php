<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Service;

use PHPUnit\Framework\TestCase;

/**
 * src/* is auto-registered as services: exception value objects must be
 * excluded or the host container fails to boot (autowiring a string ctor arg).
 */
final class OAuthServiceConfigTest extends TestCase
{
    public function testEveryOAuthExceptionIsExcludedFromServiceAutoRegistration(): void
    {
        $config = (string) file_get_contents(__DIR__ . '/../../config/services/services.yaml');
        self::assertSame(1, preg_match("#exclude: '\\.\\./\\.\\./src/\\{([^}]*)\\}'#", $config, $matches));
        $excluded = explode(',', $matches[1]);

        $exceptions = glob(__DIR__ . '/../../src/Service/OAuth/*Exception.php') ?: [];
        self::assertNotEmpty($exceptions);
        foreach ($exceptions as $file) {
            self::assertContains('Service/OAuth/' . basename($file), $excluded, basename($file) . ' must be excluded from services');
        }
    }
}
