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
 * The provider's signing keys couldn't be fetched, so no ID token can be checked.
 */
class SigningKeysUnavailableException extends RuntimeException
{
    /**
     * Code for a failure that has been reported already.
     */
    public const int REPEATED = 1;
}
