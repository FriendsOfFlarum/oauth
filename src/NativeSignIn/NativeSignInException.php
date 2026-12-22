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

use RuntimeException;

/**
 * Refuses a native sign-in with an OAuth error response. The app reads `$error`; the description is for its developers.
 */
class NativeSignInException extends RuntimeException
{
    /**
     * @param array<string, mixed> $details       More members for the response.
     * @param bool                 $failedAttempt Whether this was a wrong guess, such as of a two-factor code. After a
     *                                            few, the member can't sign in from the app for a while.
     */
    public function __construct(
        public readonly string $error,
        public readonly string $description,
        public readonly int $status = 400,
        public readonly array $details = [],
        public readonly bool $failedAttempt = false
    ) {
        parent::__construct("$error: $description");
    }
}
