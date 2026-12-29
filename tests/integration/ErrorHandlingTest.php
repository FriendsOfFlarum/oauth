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

use Flarum\Foundation\ValidationException;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use FoF\OAuth\Controllers\AbstractOAuthController;
use FoF\OAuth\Events\SettingSuggestions;
use FoF\OAuth\Providers\Facebook;
use FoF\OAuth\Providers\GitLab;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Cache\Store as CacheStore;
use League\OAuth2\Client\Provider\Facebook as FacebookClient;
use Omines\OAuth2\Client\Provider\Exception\GitlabIdentityProviderException;
use Omines\OAuth2\Client\Provider\Gitlab as GitlabClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\RequestInterface;
use UnexpectedValueException;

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
        $logs = $this->captureLogs();
        $init = $this->send($this->request('GET', '/auth/gitlab'));
        $this->assertEquals(302, $init->getStatusCode());

        // Submit a callback with a wrong state.
        $response = $this->send(
            $this->request('GET', '/auth/gitlab')
                ->withQueryParams(['code' => 'some-code', 'state' => 'TAMPERED'])
                ->withCookieParams($this->cookiesFrom($init))
        );

        $this->assertEquals(401, $response->getStatusCode());

        $this->assertFalse($logs->hasErrorRecords());

        $body = (string) $response->getBody();

        // Must not contain any JS window manipulation.
        $this->assertStringNotContainsString('window.close()', $body);
        $this->assertStringNotContainsString('window.opener', $body);

        // Must be HTML.
        $contentType = $response->getHeaderLine('Content-Type');
        $this->assertStringContainsString('text/html', $contentType);
    }

    #[Test]
    public function invalid_state_is_logged_when_enabled(): void
    {
        $this->setting('fof-oauth.log-oauth-errors', 1);
        $logs = $this->captureLogs();

        $response = $this->send(
            $this->request('GET', '/auth/gitlab')->withQueryParams(['code' => 'sample', 'state' => 'expired'])
        );

        $this->assertSame(401, $response->getStatusCode());
        $records = $logs->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('[OAuth][gitlab] Login failed: invalid_state', $records[0]['message']);
        $this->assertSame([], $records[0]['context']);
    }

    private function mockFacebookResponses(array $responses): void
    {
        $this->setting('fof-oauth.facebook', 1);
        $this->setting('fof-oauth.facebook.app_id', 'test');
        $this->setting('fof-oauth.facebook.app_secret', 'test');
        $client = new FacebookClient([
            'clientId' => 'test', 'clientSecret' => 'test', 'redirectUri' => 'http://localhost/auth/facebook', 'graphApiVersion' => 'v3.0',
        ]);
        $client->setHttpClient(new Client(['handler' => HandlerStack::create(new MockHandler($responses))]));
        $this->mockProviderClient(Facebook::class, $client);
    }

    private function mockGitlabResponses(array $responses): void
    {
        $client = new GitlabClient(['clientId' => 'test', 'clientSecret' => 'test', 'redirectUri' => 'http://localhost/auth/gitlab']);
        $client->setHttpClient(new Client(['handler' => HandlerStack::create(new MockHandler($responses))]));
        $this->mockProviderClient(GitLab::class, $client);
    }

    #[Test]
    #[TestWith([false])]
    #[TestWith([true])]
    public function connection_failure_is_logged_as_provider_unavailable(bool $debug): void
    {
        $this->config('debug', $debug);
        $this->mockFacebookResponses([
            new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"sample-token"}'),
            fn (RequestInterface $request) => throw new ConnectException("cURL error 6: Could not resolve host for {$request->getUri()}", $request, null, ['errno' => 6]),
        ]);
        $logs = $this->captureLogs();

        $response = $this->oauthCallback('facebook');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringNotContainsString('sample-token', (string) $response->getBody());
        $this->assertSame(
            ['[OAuth][facebook] Login failed: provider_unavailable ('.ConnectException::class.', cURL error 6)'],
            array_column($logs->getRecords(), 'message')
        );
    }

    #[Test]
    public function wrong_client_secret_is_logged_by_default(): void
    {
        $this->mockGitlabResponses([
            new Response(401, ['Content-Type' => 'application/json'], '{"error":"invalid_client","message":"sample-message"}'),
        ]);
        $logs = $this->captureLogs();

        $response = $this->oauthCallback('gitlab');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringNotContainsString('sample-message', (string) $response->getBody());
        $this->assertSame(
            ['[OAuth][gitlab] Login failed: oauth_error ('.GitlabIdentityProviderException::class.', code 401)'],
            array_column($logs->getRecords(), 'message')
        );
    }

    #[Test]
    public function access_token_of_another_type_shows_the_error_page(): void
    {
        $this->mockFacebookResponses([
            new Response(200, ['Content-Type' => 'application/json'], '{"access_token":["sample"]}'),
        ]);
        $logs = $this->captureLogs();

        $this->assertSame(401, $this->oauthCallback('facebook')->getStatusCode());
        $messages = array_column($logs->getRecords(), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('[OAuth][facebook] Login failed: oauth_error (TypeError at ', $messages[0]);
    }

    #[Test]
    #[DataProvider('unusableResponses')]
    public function unusable_provider_response_shows_the_error_page(array $responses, string $logged): void
    {
        $this->mockGitlabResponses(array_map(fn (array $response) => new Response(...$response), $responses));
        $logs = $this->captureLogs();

        $response = $this->oauthCallback('gitlab');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('no-referrer', $response->getHeaderLine('Referrer-Policy'));
        $this->assertStringNotContainsString('sample', (string) $response->getBody());
        $messages = array_column($logs->getRecords(), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith("[OAuth][gitlab] Login failed: $logged", $messages[0]);
        $this->assertStringNotContainsString('sample', $messages[0]);
    }

    public static function unusableResponses(): array
    {
        $json = ['Content-Type' => 'application/json'];

        return [
            'HTML error page'        => [[[500, ['Content-Type' => 'text/html'], '<p>sample</p>']], 'provider_unavailable (UnexpectedValueException'],
            'gateway error page'     => [[[503, ['Content-Type' => 'text/html'], '<p>sample</p>']], 'provider_unavailable (Omines'],
            'no access token'        => [[[200, $json, '{"sample":1}']], 'oauth_error (InvalidArgumentException'],
            'malformed access token' => [[[200, $json, '{"access_token":"sample\\n"}'], [200, $json, '{}']], 'oauth_error (InvalidArgumentException'],
        ];
    }

    #[Test]
    #[TestWith([200, 'provider_unavailable'])]
    #[TestWith([403, 'oauth_error'])]
    #[TestWith([503, 'provider_unavailable'])]
    public function failed_request_during_signup_suggestions_keeps_the_return_path(int $status, string $category): void
    {
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => 'new@machine.local']);
        $this->app()->getContainer()->make('events')->listen(
            SettingSuggestions::class,
            fn () => throw $status === 200
                ? new UnexpectedValueException('sample')
                : RequestException::create(new Request('GET', 'https://gitlab.example/?q=sample'), new Response($status))
        );
        $logs = $this->captureLogs();

        $response = $this->oauthCallback('gitlab', '/d/1-some-discussion');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('<a href="/d/1-some-discussion">', (string) $response->getBody());
        $messages = array_column($logs->getRecords(), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith("[OAuth][gitlab] Login failed: $category (", $messages[0]);
        $this->assertStringContainsString($status === 200 ? 'UnexpectedValueException' : "HTTP $status)", $messages[0]);
        $this->assertStringNotContainsString('sample', $messages[0]);
    }

    #[Test]
    public function missing_email_is_logged_by_default(): void
    {
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => '']);
        $logs = $this->captureLogs();

        $this->assertSame(401, $this->oauthCallback('gitlab')->getStatusCode());
        $this->assertSame(['[OAuth][gitlab] Login failed: invalid_email'], array_column($logs->getRecords(), 'message'));
    }

    #[Test]
    public function validation_message_is_shown(): void
    {
        $this->mockGitlab(['id' => 999, 'username' => 'newcomer', 'email' => 'new@machine.local']);
        $this->app()->getContainer()->make('events')->listen(
            SettingSuggestions::class,
            fn () => throw new ValidationException(['email' => 'new@machine.local is not allowed'])
        );
        $logs = $this->captureLogs();

        $response = $this->oauthCallback('gitlab');

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('new@machine.local is not allowed', (string) $response->getBody());
        $messages = array_column($logs->getRecords(), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('[OAuth][gitlab] Login failed: oauth_error ('.ValidationException::class, $messages[0]);
        $this->assertStringNotContainsString('new@machine.local', $messages[0]);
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
