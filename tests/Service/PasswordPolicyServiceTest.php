<?php

namespace ControleOnline\Tests\Service;

require_once dirname(__DIR__, 2) . '/src/Service/PasswordPolicyService.php';

use ControleOnline\Service\PasswordPolicyService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class PasswordPolicyServiceTest extends TestCase
{
    public function testRejectsEmptyPassword(): void
    {
        $service = new PasswordPolicyService();
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage(PasswordPolicyService::MSG_REQUIRED);
        $service->assertValid('   ');
    }

    public function testRejectsShortPasswordWithMinLengthMessage(): void
    {
        $service = new PasswordPolicyService();
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage(
            sprintf(PasswordPolicyService::MSG_MIN_LENGTH, PasswordPolicyService::MIN_LENGTH)
        );
        $service->assertValid('123');
    }

    public function testAcceptsMinimumLengthPassword(): void
    {
        $service = new PasswordPolicyService();
        $service->assertValid('abcdef');
        $this->assertTrue(true);
    }

    public function testAcceptsCommonPasswordWithoutBreachCheck(): void
    {
        // Product decision (2026-12-16): passwords found in public breaches are accepted.
        $service = new PasswordPolicyService();
        $service->assertValid('123456', '123456');
        $this->assertTrue(true);
    }

    public function testRejectsConfirmMismatch(): void
    {
        $service = new PasswordPolicyService();
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage(PasswordPolicyService::MSG_CONFIRM_MISMATCH);
        $service->assertValid('abcdef', 'abcdeg');
    }

    public function testMapErrorMessageTranslatesEnglishBreach(): void
    {
        $service = new PasswordPolicyService();
        $mapped = $service->mapErrorMessage(
            'This password has been leaked in a data breach, it must not be used. Please use another password.'
        );
        $this->assertSame(PasswordPolicyService::MSG_COMPROMISED, $mapped);
    }

    public function testHelpLinesExposeMinLengthOnly(): void
    {
        $service = new PasswordPolicyService();
        $lines = $service->getHelpLines();
        $this->assertCount(1, $lines);
        $this->assertStringContainsString((string) PasswordPolicyService::MIN_LENGTH, $lines[0]);
        $this->assertStringNotContainsString('vaza', implode(' ', $lines));
    }
}
