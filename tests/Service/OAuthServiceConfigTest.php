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

    /**
     * OAuthService builds its collaborators itself; autowiring them would fail
     * on the scalar secret/issuer arguments (api-platform-mcp#230).
     */
    public function testOAuthServiceCollaboratorsAreExcludedFromServiceAutoRegistration(): void
    {
        $config = (string) file_get_contents(__DIR__ . '/../../config/services/services.yaml');
        self::assertSame(1, preg_match("#exclude: '\\.\\./\\.\\./src/\\{([^}]*)\\}'#", $config, $matches));
        $excluded = explode(',', $matches[1]);

        // OAuthConsentCompanyScope is autowired (PeopleRoleService) for OAuthController (ui-login#85).
        $services = ['DbalOAuthRefreshTokenStore.php', 'OAuthRefreshTokenStoreInterface.php', 'OAuthConsentCompanyScope.php'];
        foreach (glob(__DIR__ . '/../../src/Service/OAuth/*.php') ?: [] as $file) {
            if (in_array(basename($file), $services, true)) {
                self::assertNotContains('Service/OAuth/' . basename($file), $excluded);
                continue;
            }
            self::assertContains('Service/OAuth/' . basename($file), $excluded, basename($file) . ' must be excluded from services');
        }
    }

    public function testOAuthServiceStaysWithinTheFileSizeLimit(): void
    {
        foreach (array_merge([__DIR__ . '/../../src/Service/OAuthService.php'], glob(__DIR__ . '/../../src/Service/OAuth/*.php') ?: []) as $file) {
            self::assertLessThanOrEqual(500, count(file($file)), basename($file) . ' exceeds 500 lines');
        }
    }
}
