<?php

declare(strict_types=1);

namespace ControleOnline\Tests\Controller;

use ControleOnline\Controller\OAuthController;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class OAuthAuthorizeTypoAliasTest extends TestCase
{
    private function controller(): OAuthController
    {
        // The alias does not touch any dependency; avoid doubling final services.
        return (new \ReflectionClass(OAuthController::class))->newInstanceWithoutConstructor();
    }

    public function testForwardsToAuthorizeWithExactQueryString(): void
    {
        $qs = 'response_type=code&client_id=abc&redirect_uri=https%3A%2F%2Fmuse.example%2Fcb&state=a%20b+c&scope=mcp%3Aread&code_challenge=x-y_z&code_challenge_method=S256&resource=https%3A%2F%2Fapi.controleonline.com%2Fmcp&empty=&arr[]=1';
        $request = Request::create('/oauth/autize?' . $qs);
        $request->server->set('QUERY_STRING', $qs);

        $response = $this->controller()->authorizeTypoAlias($request);

        self::assertSame(307, $response->getStatusCode());
        self::assertSame('/oauth/authorize?' . $qs, $response->headers->get('Location'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function testWithoutQueryStringHasNoTrailingQuestionMark(): void
    {
        $response = $this->controller()->authorizeTypoAlias(Request::create('/oauth/autize'));

        self::assertSame(307, $response->getStatusCode());
        self::assertSame('/oauth/authorize', $response->headers->get('Location'));
    }

    public function testAliasIsGetOnlyUnderOauthPrefix(): void
    {
        $method = new \ReflectionMethod(OAuthController::class, 'authorizeTypoAlias');
        $route = $method->getAttributes()[0]->newInstance();

        self::assertSame('/autize', $route->path);
        self::assertSame(['GET'], $route->methods);
    }
}
