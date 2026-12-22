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

use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;

/**
 * Lets each ID token sign someone in only once. In the database, as the cache can be cleared at any time.
 */
class UsedIdTokens
{
    protected const string TABLE = 'fof_oauth_used_id_tokens';

    public function __construct(
        protected ConnectionInterface $db
    ) {
    }

    /**
     * @return bool False when the token has been used, or is being used by another request.
     */
    public function claim(#[\SensitiveParameter] string $idToken, NativeApp $app): bool
    {
        $this->db->table(self::TABLE)->where('expires_at', '<', Carbon::now())->delete();

        return $this->db->table(self::TABLE)->insertOrIgnore([
            'hash' => $this->hash($idToken),
            // Longer than the token is accepted, whichever way the clocks differ.
            'expires_at' => Carbon::now()->addSeconds($app->maxAge + 3 * IdTokenVerifier::LEEWAY),
        ]) === 1;
    }

    public function release(#[\SensitiveParameter] string $idToken): void
    {
        $this->db->table(self::TABLE)->where('hash', $this->hash($idToken))->delete();
    }

    /**
     * Leaves out the signature, which can be spelled in more than one way.
     */
    protected function hash(#[\SensitiveParameter] string $idToken): string
    {
        return hash('sha256', substr($idToken, 0, (int) strrpos($idToken, '.')));
    }
}
