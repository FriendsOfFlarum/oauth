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
 * The ID token wasn't issued to one of the provider's native apps, or can't be used any more.
 */
class InvalidIdTokenException extends RuntimeException
{
}
