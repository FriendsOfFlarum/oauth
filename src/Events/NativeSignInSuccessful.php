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

use Flarum\Http\AccessToken;
use Flarum\User\User;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;

/**
 * Dispatched after a member signed in, or signed up, from a native app. Separate from {@see OAuthLoginSuccessful}, whose
 * listeners expect a browser session and an access token of the provider: neither exists here.
 */
class NativeSignInSuccessful
{
    public function __construct(
        public readonly User $user,
        public readonly string $provider,
        public readonly string $identifier,
        public readonly ResourceOwnerInterface $userResource,
        public readonly AccessToken $token
    ) {
    }
}
