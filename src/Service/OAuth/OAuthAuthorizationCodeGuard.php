<?php

declare(strict_types=1);

namespace ControleOnline\Service\OAuth;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\LockFactory;

/**
 * One-time use of stateless authorization codes: the code jti is marked as
 * consumed under a lock so a replayed or raced code is rejected. Extracted
 * from OAuthService (api-platform-mcp#230).
 */
final class OAuthAuthorizationCodeGuard
{
    public const AUTHORIZATION_CODE_TTL = 120;

    public function __construct(
        private readonly CacheItemPoolInterface $cache,
        private readonly LockFactory $lockFactory,
    ) {
    }

    public function consume(string $jti): void
    {
        if (preg_match('/^[a-f0-9]{48}$/', $jti) !== 1) {
            throw new \InvalidArgumentException('Invalid authorization code');
        }

        $cacheKey = 'users.oauth.authorization_code.' . hash('sha256', $jti);
        $lock = $this->lockFactory->createLock($cacheKey, 5);
        if (!$lock->acquire(true)) {
            throw new \InvalidArgumentException('Authorization code already used');
        }

        try {
            $item = $this->cache->getItem($cacheKey);
            if ($item->isHit()) {
                throw new \InvalidArgumentException('Authorization code already used');
            }

            $item->set(true);
            $item->expiresAfter(self::AUTHORIZATION_CODE_TTL);
            $this->cache->save($item);
        } finally {
            $lock->release();
        }
    }
}
