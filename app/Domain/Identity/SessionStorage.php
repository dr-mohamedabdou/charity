<?php

namespace App\Domain\Identity;

use RuntimeException;

/** Sessions hold the secrets of sign-ins, so neither the runtime role of the database nor the browser may read them. */
class SessionStorage
{
    public static function ensurePrivate(): void
    {
        $driver = config('session.driver');

        // These two keep sessions in a store of the cache, which could be any, also one in the database or one they do not work with.
        if (in_array($driver, ['memcached', 'redis'], true) && config('cache.stores.'.(config('session.store') ?: $driver).'.driver') !== $driver) {
            $driver = null;
        }

        // "array" keeps nothing between requests; tests use it.
        if (! in_array($driver, ['array', 'file', 'memcached', 'redis'], true)) {
            throw new RuntimeException('Sessions must be kept in files, Redis or Memcached. Check SESSION_DRIVER and SESSION_STORE; see docs/iam-architecture.md.');
        }
    }
}
