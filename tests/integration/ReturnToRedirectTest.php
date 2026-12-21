<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Tests\integration;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use FoF\OAuth\Controllers\AbstractOAuthController;
use Illuminate\Contracts\Cache\Store as CacheStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * Browsers read "\" as "/" and strip tab/CR/LF in a Location header, so returnTo values like "/\evil.example"
 * must never survive to the OAuth callback redirect: it would carry the registration token off-site.
 */
class ReturnToRedirectTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use PerformsOAuthLogin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-oauth');

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
        ]);

        $this->setting('fof-oauth.gitlab', 1);
        $this->setting('fof-oauth.gitlab.client_id', 'test');
        $this->setting('fof-oauth.gitlab.client_secret', 'test');
        $this->setting('fof-oauth.update_email_from_provider', 0);
    }

    #[Test]
    public function signed_in_member_uses_the_forum_home_when_the_return_path_is_invalid(): void
    {
        $this->config('url', 'http://localhost/forum');
        $response = $this->send($this->requestAsUser(
            $this->request('GET', '/forum/auth/gitlab')->withQueryParams(['returnTo' => '/outside']),
            $this->normalUser()['id']
        ));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/forum/', $response->getHeaderLine('Location'));
    }

    #[Test]
    #[DataProvider('forumReturnPaths')]
    public function registration_redirect_uses_a_valid_forum_path(string|array|null $returnTo, ?string $referer, string $expected): void
    {
        $this->config('url', 'http://localhost/forum');
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => 'newcomer@machine.local', 'confirmed_at' => '2021-01-01T00:00:00Z']);

        $request = $this->request('GET', '/forum/auth/gitlab');
        if ($returnTo !== null) {
            $request = $request->withQueryParams(['returnTo' => $returnTo]);
        }
        if ($referer !== null) {
            $request = $request->withHeader('Referer', $referer);
        }

        $init = $this->send($request);
        $this->assertSame(302, $init->getStatusCode());
        parse_str((string) parse_url($init->getHeaderLine('Location'), PHP_URL_QUERY), $providerQuery);

        $callback = $this->send(
            $this->request('GET', '/forum/auth/gitlab')
                ->withQueryParams(['code' => 'code', 'state' => $providerQuery['state']])
                ->withCookieParams($this->cookiesFrom($init))
        );

        $this->assertSame(302, $callback->getStatusCode());
        $this->assertStringStartsWith($expected, $callback->getHeaderLine('Location'));
    }

    public static function forumReturnPaths(): array
    {
        return [
            'missing'               => [null, null, '/forum/?_flarum_auth='],
            'auth path'             => ['/forum/auth/gitlab', null, '/forum/?_flarum_auth='],
            'auth referer'          => [null, 'http://localhost/forum/auth/gitlab', '/forum/?_flarum_auth='],
            'unexpected query type' => [['/forum/d/42'], null, '/forum/?_flarum_auth='],
            'invalid UTF-8'         => ["/forum/d/\xFF", null, '/forum/?_flarum_auth='],
            'sibling path'          => ['/forum-help', null, '/forum/?_flarum_auth='],
            'encoded discussion'    => ['/forum/d/42-caf%C3%A9', null, '/forum/d/42-caf%C3%A9?_flarum_auth='],
            'noncanonical path'     => ['/forum/d/%2E/42', null, '/forum/?_flarum_auth='],
            'forum base with query' => ['/forum?sort=latest', null, '/forum?sort=latest&_flarum_auth='],
            'discussion with query' => ['/forum/d/42?page=2', null, '/forum/d/42?page=2&_flarum_auth='],
            'discussion referer'    => [null, 'http://localhost/forum/d/42', '/forum/d/42?_flarum_auth='],
        ];
    }

    #[Test]
    public function registration_token_is_not_sent_to_a_backslash_returnTo(): void
    {
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => 'newcomer@machine.local', 'confirmed_at' => '2021-01-01T00:00:00Z']);

        $location = $this->oauthLogin('gitlab', '/\\evil.example');

        $this->assertStringStartsWith('/?_flarum_auth=', $location);
    }

    #[Test]
    public function registration_token_is_not_sent_to_a_returnTo_hiding_a_double_slash_behind_a_tab(): void
    {
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => 'newcomer@machine.local', 'confirmed_at' => '2021-01-01T00:00:00Z']);

        $location = $this->oauthLogin('gitlab', "/\t/evil.example");

        $this->assertStringStartsWith('/?_flarum_auth=', $location);
    }

    #[Test]
    #[DataProvider('cachedReturnPaths')]
    public function callback_revalidates_the_cached_return_path(mixed $cached, string $expected): void
    {
        $this->config('url', 'http://localhost/forum');
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => 'newcomer@machine.local', 'confirmed_at' => '2021-01-01T00:00:00Z']);

        $init = $this->send($this->request('GET', '/forum/auth/gitlab')->withQueryParams(['returnTo' => '/forum/']));
        $cookies = $this->cookiesFrom($init);
        parse_str((string) parse_url($init->getHeaderLine('Location'), PHP_URL_QUERY), $query);

        // Older releases stored returnTo after a weaker check; such an entry can still be in the cache.
        $this->app()->getContainer()->make(CacheStore::class)
            ->forever(AbstractOAuthController::SESSION_RETURN_TO.'_'.$cookies['flarum_session'], $cached);

        $callback = $this->send(
            $this->request('GET', '/forum/auth/gitlab')
                ->withQueryParams(['code' => 'code', 'state' => $query['state']])
                ->withCookieParams($cookies)
        );

        $this->assertSame(302, $callback->getStatusCode());
        $this->assertStringStartsWith($expected, $callback->getHeaderLine('Location'));
    }

    public static function cachedReturnPaths(): array
    {
        return [
            'old root fallback'  => ['/', '/forum/?_flarum_auth='],
            'invalid type'       => [['/forum/d/42'], '/forum/?_flarum_auth='],
            'auth path'          => ['/forum/auth/gitlab', '/forum/?_flarum_auth='],
            'backslash'          => ['/\\example.test', '/forum/?_flarum_auth='],
            'encoded discussion' => ['/forum/d/42-caf%C3%A9', '/forum/d/42-caf%C3%A9?_flarum_auth='],
            'noncanonical path'  => ['/forum/d/%2E/42', '/forum/?_flarum_auth='],
            'discussion'         => ['/forum/d/42', '/forum/d/42?_flarum_auth='],
        ];
    }
}
