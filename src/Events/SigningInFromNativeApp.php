<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Events;

use Flarum\User\User;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Dispatched before someone is signed in from a native app. The ID token has been verified, but nothing has been changed
 * yet: there is no forum token, no new link and, for a new member, no account.
 *
 * Throw a {@see \FoF\OAuth\NativeSignIn\NativeSignInException} to refuse, for example to ask for a second factor. The app
 * can then send the same ID token again with whatever is missing, which is in the request's parsed body. If it sent
 * something wrong, set the exception's `$failedAttempt`, so it can't be guessed.
 */
class SigningInFromNativeApp
{
    public function __construct(
        /**
         * Null for a new member.
         */
        public readonly ?User $user,
        public readonly string $provider,
        public readonly string $identifier,
        public readonly ResourceOwnerInterface $userResource,
        public readonly ServerRequestInterface $request
    ) {
    }
}
