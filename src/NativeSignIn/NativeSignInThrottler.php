<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\NativeSignIn;

use FoF\OAuth\Events\SigningInFromNativeApp;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Limits invalid ID tokens per IP address, and failed attempts to get past an extension's check per member. Sign-ins
 * aren't counted: many members can share a mobile network's address.
 */
class NativeSignInThrottler
{
    public static int $maxFailures = 30;

    public static int $maxAttempts = 5;

    public static int $decaySeconds = 600;

    public function __construct(
        protected RateLimiter $limiter,
        protected Cache $cache
    ) {
    }

    public function __invoke(ServerRequestInterface $request): ?bool
    {
        if ($request->getAttribute('routeName') !== 'fof-oauth.native-token') {
            return null;
        }

        return $this->limiter->tooManyAttempts($this->key($request), static::$maxFailures) ? true : null;
    }

    public function recordFailure(ServerRequestInterface $request): void
    {
        $this->limiter->hit($this->key($request), static::$decaySeconds);
    }

    /**
     * Ask extensions whether someone may sign in, one request at a time: of several at once, each would get a guess
     * before the others are counted.
     *
     * @param callable(): void $ask
     */
    public function limitAttempts(SigningInFromNativeApp $event, callable $ask): void
    {
        $key = 'fof-oauth.native-sign-in-attempts:'.($event->user->id ?? sha1("$event->provider:$event->identifier"));
        $store = $this->cache->getStore();
        $lock = $store instanceof LockProvider ? $store->lock("$key:lock", 30) : null;

        if ($lock && !$lock->get()) {
            throw $this->tooManyAttempts();
        }

        try {
            if ($this->limiter->tooManyAttempts($key, static::$maxAttempts)) {
                throw $this->tooManyAttempts();
            }

            $ask();
            $this->limiter->clear($key);
        } catch (NativeSignInException $e) {
            if ($e->failedAttempt) {
                $this->limiter->hit($key, static::$decaySeconds);
            }

            throw $e;
        } finally {
            $lock?->release();
        }
    }

    protected function tooManyAttempts(): NativeSignInException
    {
        return new NativeSignInException('too_many_attempts', 'Too many failed attempts. Try again later.', 429);
    }

    protected function key(ServerRequestInterface $request): string
    {
        return 'fof-oauth.native-sign-in:'.sha1((string) $request->getAttribute('ipAddress'));
    }
}
