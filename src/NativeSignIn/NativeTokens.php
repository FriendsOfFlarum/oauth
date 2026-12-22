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

use Flarum\Http\AccessToken;
use Flarum\Http\RememberAccessToken;
use Flarum\User\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Collection;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Native apps' forum tokens are ordinary session tokens, listed in a table of their own rather than given a token type: core, flarum/suspend
 * and flarum/gdpr end a member's sessions by core's two session types, and would miss another one.
 */
class NativeTokens
{
    protected const string TABLE = 'fof_oauth_native_tokens';

    public function __construct(
        protected ConnectionInterface $db
    ) {
    }

    public function issue(User $user, string $provider, ServerRequestInterface $request): RememberAccessToken
    {
        return $this->db->transaction(function () use ($user, $provider, $request) {
            $token = RememberAccessToken::generate($user->id);
            $token->touch(request: $request);

            $this->db->table(self::TABLE)->insert(['access_token_id' => $token->id, 'provider' => $provider]);

            return $token;
        });
    }

    /**
     * Sign everyone out of the provider's native apps. Their sessions on the website are kept.
     *
     * @return int How many sessions were ended.
     */
    public function revoke(string $provider): int
    {
        $revoked = 0;

        // flarum/realtime sweeps for tokens deleted like this, and closes
        // their connections within half a minute.
        AccessToken::query()
            // A replica may not have the newest ones yet.
            ->useWritePdo()
            ->whereIn('id', $this->db->table(self::TABLE)->where('provider', $provider)->select('access_token_id'))
            ->select('id')
            ->chunkById(1000, function (Collection $tokens) use (&$revoked) {
                $revoked += AccessToken::query()->whereIn('id', $tokens->modelKeys())->delete();
            });

        return $revoked;
    }
}
