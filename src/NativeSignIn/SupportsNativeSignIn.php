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

use League\OAuth2\Client\Provider\ResourceOwnerInterface;

/**
 * For a {@see \FoF\OAuth\Provider} whose users can sign in from the forum's own native apps. The app signs in with the
 * provider itself, then exchanges the ID token it got at `POST /api/fof/oauth/{provider}/token` for a forum token.
 */
interface SupportsNativeSignIn
{
    /**
     * How to check the apps' ID tokens, or null while native sign-in is off. Turning it off leaves members signed in to
     * the app; {@see NativeTokens::revoke()} signs them out.
     */
    public function nativeApp(): ?NativeApp;

    /**
     * The user a verified ID token describes, as the same kind of resource owner the website's sign-in gives. Its
     * `getId()` must be the same too, or members get a second account.
     *
     * `suggestions()` and the other provider methods then get this resource owner, with the ID token as their `$token`.
     *
     * @param array<string, mixed> $claims
     *
     * @throws NativeSignInException To refuse someone.
     */
    public function nativeResourceOwner(array $claims): ResourceOwnerInterface;
}
