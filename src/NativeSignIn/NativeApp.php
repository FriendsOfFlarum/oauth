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

use InvalidArgumentException;

/**
 * How to check the ID tokens a provider issues to the forum's own native apps.
 */
final readonly class NativeApp
{
    /**
     * @param string       $issuer    The exact `iss` of the provider's ID tokens.
     * @param string       $jwksUri   Where the provider publishes its RS256 signing keys. Must be https.
     * @param list<string> $clientIds The client IDs the provider gave the apps. Never list a client the forum doesn't
     *                                control: whoever runs it could sign in as any member who uses it.
     * @param int          $maxAge    How many seconds after it was issued an ID token can still be exchanged.
     */
    public function __construct(
        public string $issuer,
        public string $jwksUri,
        public array $clientIds,
        public int $maxAge = 300
    ) {
        if ($issuer === '') {
            throw new InvalidArgumentException('A native app needs the issuer of its ID tokens.');
        }

        if (!str_starts_with(strtolower($jwksUri), 'https://')) {
            throw new InvalidArgumentException('The signing keys of a native app must be fetched over https.');
        }

        if ($clientIds === [] || in_array('', $clientIds, true)) {
            throw new InvalidArgumentException('A native app needs at least one client ID, and none may be empty.');
        }
    }
}
