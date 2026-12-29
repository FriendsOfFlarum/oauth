<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Errors;

use League\OAuth2\Client\Provider\Exception\IdentityProviderException;

/**
 * A provider's response failed one of our own checks. Unlike its parent's, the message is ours and goes to the log, so
 * write it in our own words.
 */
class ProviderVerificationException extends IdentityProviderException
{
}
