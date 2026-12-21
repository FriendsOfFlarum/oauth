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
use FoF\OAuth\Controllers\AbstractOAuthController;
use Illuminate\Contracts\Cache\Store as CacheStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ErrorHandlingTest extends TestCase
{
    use PerformsOAuthLogin;
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-oauth');

        $this->prepareDatabase([
            'users' => [$this->normalUser()],
        ]);

        $this->setting('fof-oauth.gitlab.client_id', 'test');
        $this->setting('fof-oauth.gitlab.client_secret', 'test');
        $this->setting('fof-oauth.gitlab', 1);
    }

    #[Test]
    public function invalid_state_returns_401_html_page_not_js(): void
    {
        $init = $this->send($this->request('GET', '/auth/gitlab'));
        $this->assertEquals(302, $init->getStatusCode());

        // Submit a callback with a wrong state.
        $response = $this->send(
            $this->request('GET', '/auth/gitlab')
                ->withQueryParams(['code' => 'some-code', 'state' => 'TAMPERED'])
                ->withCookieParams($this->cookiesFrom($init))
        );

        $this->assertEquals(401, $response->getStatusCode());

        $body = (string) $response->getBody();

        // Must not contain any JS window manipulation.
        $this->assertStringNotContainsString('window.close()', $body);
        $this->assertStringNotContainsString('window.opener', $body);

        // Must be HTML.
        $contentType = $response->getHeaderLine('Content-Type');
        $this->assertStringContainsString('text/html', $contentType);
    }

    #[Test]
    public function error_page_does_not_expose_raw_exception_message(): void
    {
        $init = $this->send($this->request('GET', '/auth/gitlab'));
        $response = $this->send(
            $this->request('GET', '/auth/gitlab')
                ->withQueryParams(['code' => 'code', 'state' => 'bad'])
                ->withCookieParams($this->cookiesFrom($init))
        );

        $body = (string) $response->getBody();
        // Raw PHP exception messages should not appear verbatim in the response.
        $this->assertStringNotContainsString('FoF\\OAuth\\Errors\\AuthenticationException', $body);
        $this->assertStringNotContainsString('Throwable', $body);
    }

    #[Test]
    #[DataProvider('signupReturnPaths')]
    public function error_page_back_link_preserves_return_path_when_signup_suggestions_fail(string $returnTo, string $expected): void
    {
        $this->config('url', 'http://localhost/forum');
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => '']);

        $route = '/forum/auth/gitlab';
        $query = $returnTo === '' ? [] : ['returnTo' => $returnTo];
        $init = $this->send($this->request('GET', $route)->withQueryParams($query));
        $this->assertEquals(302, $init->getStatusCode());

        parse_str((string) parse_url($init->getHeaderLine('Location'), PHP_URL_QUERY), $providerQuery);
        $cookies = $this->cookiesFrom($init);
        $response = $this->send(
            $this->request('GET', $route)
                ->withQueryParams(['code' => 'code', 'state' => $providerQuery['state']])
                ->withCookieParams($cookies)
        );

        $this->assertEquals(401, $response->getStatusCode());
        $this->assertStringContainsString('<a href="'.$expected.'">Back</a>', (string) $response->getBody());
        $this->assertNull($this->app()->getContainer()->make(CacheStore::class)
            ->get(AbstractOAuthController::SESSION_RETURN_TO.'_'.$cookies['flarum_session']));
    }

    public static function signupReturnPaths(): array
    {
        return [
            'discussion'          => ['/forum/d/1-some-discussion', '/forum/d/1-some-discussion'],
            'auth return path'    => ['/forum/auth/gitlab', '/forum/'],
            'missing return path' => ['', '/forum/'],
        ];
    }

    #[Test]
    #[DataProvider('cachedReturnPaths')]
    public function error_page_back_link_validates_the_cached_path(string $cached, string $expectedHref): void
    {
        $this->config('url', 'http://localhost/forum');
        $route = '/forum/auth/gitlab';

        $init = $this->send($this->request('GET', $route));
        $cookies = $this->cookiesFrom($init);

        $this->app()->getContainer()->make(CacheStore::class)
            ->forever(AbstractOAuthController::SESSION_RETURN_TO.'_'.$cookies['flarum_session'], $cached);

        $response = $this->send(
            $this->request('GET', $route)
                ->withQueryParams(['code' => 'code', 'state' => 'TAMPERED'])
                ->withCookieParams($cookies)
        );

        $this->assertEquals(401, $response->getStatusCode());
        $this->assertStringContainsString('<a href="'.$expectedHref.'">Back</a>', (string) $response->getBody());
    }

    public static function cachedReturnPaths(): array
    {
        return [
            'discussion'        => ['/forum/d/42', '/forum/d/42'],
            'auth route'        => ['/forum/auth/gitlab', '/forum/'],
            'old root fallback' => ['/', '/forum/'],
            'escaped query'     => ['/forum/d/42?q="A&B"', '/forum/d/42?q=&quot;A&amp;B&quot;'],
        ];
    }
}
