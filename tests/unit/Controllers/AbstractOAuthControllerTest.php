<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Tests\unit\Controllers;

use Flarum\Http\ActorReference;
use Flarum\Http\RouteCollection;
use Flarum\Http\RouteCollectionUrlGenerator;
use Flarum\Http\UrlGenerator;
use Flarum\Testing\unit\TestCase;
use Flarum\User\User;
use FoF\OAuth\Controllers\AbstractOAuthController;
use FoF\OAuth\Errors\AuthenticationException;
use Illuminate\Cache\ArrayStore;
use Illuminate\Session\Store;
use Laminas\Diactoros\ServerRequest;
use League\OAuth2\Client\Provider\AbstractProvider;
use Mockery as m;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class AbstractOAuthControllerTest extends TestCase
{
    private Store $session;
    private ServerRequestInterface $request;

    protected function setUp(): void
    {
        parent::setUp();

        $this->session = m::mock(Store::class);
        $this->request = m::mock(ServerRequestInterface::class);
    }

    private function controller(?ArrayStore $cache = null): object
    {
        return new class($cache) extends AbstractOAuthController {
            public function __construct(?ArrayStore $cache)
            {
                $url = m::mock(UrlGenerator::class);
                $url->shouldReceive('to')->with('forum')
                    ->andReturn(new RouteCollectionUrlGenerator('https://forum.example.com', new RouteCollection()));
                $this->url = $url;
                $this->cache = $cache ?? new ArrayStore();
            }

            public function start(AbstractProvider $provider, Store $session, ServerRequestInterface $request): void
            {
                $this->initiateAuthorization($provider, $session, $request);
            }

            public function validateAuthorization(Store $session, string $state, mixed $authorization): void
            {
                $request = (new ServerRequest())
                    ->withQueryParams(['state' => $state])
                    ->withAttribute(self::AUTHORIZATION_ATTRIBUTE, $authorization);

                $this->validateState($session, $request);
            }

            public function callValidateReturnTo(string $returnTo, ServerRequestInterface $request): string
            {
                return $this->validateReturnTo($returnTo, $request);
            }

            protected function getRouteName(): string
            {
                return 'fof-oauth';
            }

            protected function getProvider(string $r): \League\OAuth2\Client\Provider\AbstractProvider
            {
                return m::mock(\League\OAuth2\Client\Provider\AbstractProvider::class);
            }

            protected function getProviderName(): string
            {
                return 'test';
            }

            protected function getAuthorizationUrlOptions(): array
            {
                return [];
            }

            protected function isPkceEnabled(): bool
            {
                return false;
            }

            protected function getIdentifier($user): string
            {
                return '';
            }

            protected function setSuggestions(\Flarum\Forum\Auth\Registration $r, $user, string $token): void
            {
            }
        };
    }

    #[Test]
    public function account_linking_intent_is_stored_with_its_provider_and_state(): void
    {
        $cache = new ArrayStore();
        $provider = m::mock(AbstractProvider::class);
        $provider->shouldReceive('getAuthorizationUrl')->with([])->andReturn('https://provider.example/authorize');
        $provider->shouldReceive('getState')->andReturn('test-state', 'sign-in-state');
        $provider->shouldReceive('getPkceCode')->andReturn(null);
        $this->session->shouldReceive('getId')->andReturn('session-id');
        $this->session->shouldReceive('save')->twice();
        $this->request->shouldReceive('getQueryParams')->andReturn(
            ['linkTo' => 2, 'returnTo' => '/settings'],
            ['returnTo' => '/']
        );
        $actor = new User();
        $actor->id = 2;
        $actor->exists = true;
        $reference = new ActorReference();
        $reference->setActor($actor);
        $this->request->shouldReceive('getAttribute')->with('actorReference')->andReturn($reference);

        $controller = $this->controller($cache);
        $controller->start($provider, $this->session, $this->request);

        $this->assertNull($cache->get('linkTo_session-id'));
        $this->assertNull($cache->get('oauth2state_session-id'));
        $this->assertSame([
            'state'    => 'test-state',
            'provider' => 'test',
            'linkTo'   => 2,
        ], $cache->get('oauth2authorization_session-id'));

        $reference->setActor(new User());
        $controller->start($provider, $this->session, $this->request);
        $authorization = $cache->get('oauth2authorization_session-id');
        $this->assertSame([
            'state'    => 'sign-in-state',
            'provider' => 'test',
            'linkTo'   => null,
        ], $authorization);

        $controller->validateAuthorization($this->session, 'sign-in-state', $authorization);
        $this->assertNull($cache->get('oauth2authorization_session-id'));

        $this->expectException(AuthenticationException::class);
        $controller->validateAuthorization($this->session, 'sign-in-state', $authorization);
    }

    #[Test]
    #[DataProvider('mismatchedAuthorizations')]
    public function authorization_requires_matching_provider_and_state(string $provider, string $state): void
    {
        $authorization = [
            'state'    => $state,
            'provider' => $provider,
            'linkTo'   => 2,
        ];
        $cache = new ArrayStore();
        $cache->put('oauth2authorization_session-id', $authorization, 300);
        $this->session->shouldReceive('getId')->andReturn('session-id');

        $this->expectException(AuthenticationException::class);

        try {
            $this->controller($cache)->validateAuthorization($this->session, 'test-state', $authorization);
        } finally {
            $this->assertSame($authorization, $cache->get('oauth2authorization_session-id'));
        }
    }

    public static function mismatchedAuthorizations(): array
    {
        return [
            'different provider' => ['other-provider', 'test-state'],
            'different state'    => ['test', 'other-state'],
        ];
    }

    #[Test]
    public function authorization_requires_the_current_cache_format(): void
    {
        $controller = $this->controller();

        $this->expectException(AuthenticationException::class);
        $controller->validateAuthorization($this->session, 'test-state', 'test-state');
    }

    // -------------------------------------------------------------------------
    // validateReturnTo
    // -------------------------------------------------------------------------

    #[Test]
    public function valid_relative_path_is_accepted(): void
    {
        $request = m::mock(ServerRequestInterface::class);
        $request->shouldReceive('getHeaderLine')->with('Referer')->andReturn('')->byDefault();

        $result = $this->controller()->callValidateReturnTo('/d/42-some-discussion', $request);

        $this->assertEquals('/d/42-some-discussion', $result);
    }

    #[Test]
    public function external_url_is_rejected_and_replaced_with_slash(): void
    {
        $request = m::mock(ServerRequestInterface::class);

        $result = $this->controller()->callValidateReturnTo('https://evil.com/steal', $request);

        $this->assertEquals('/', $result);
    }

    #[Test]
    public function protocol_relative_url_is_rejected(): void
    {
        $request = m::mock(ServerRequestInterface::class);

        $result = $this->controller()->callValidateReturnTo('//evil.com/steal', $request);

        $this->assertEquals('/', $result);
    }

    #[Test]
    public function non_slash_prefixed_path_is_rejected(): void
    {
        $request = m::mock(ServerRequestInterface::class);

        $result = $this->controller()->callValidateReturnTo('evil.com/path', $request);

        $this->assertEquals('/', $result);
    }

    #[Test]
    public function empty_returnTo_falls_back_to_referer_path(): void
    {
        $request = m::mock(ServerRequestInterface::class);
        $request->shouldReceive('getHeaderLine')->with('Referer')->andReturn('https://forum.example.com/d/42-discussion');

        $result = $this->controller()->callValidateReturnTo('', $request);

        $this->assertEquals('/d/42-discussion', $result);
    }

    #[Test]
    public function empty_returnTo_with_no_referer_falls_back_to_slash(): void
    {
        $request = m::mock(ServerRequestInterface::class);
        $request->shouldReceive('getHeaderLine')->with('Referer')->andReturn('');

        $result = $this->controller()->callValidateReturnTo('', $request);

        $this->assertEquals('/', $result);
    }

    #[Test]
    public function returnTo_with_query_string_is_preserved(): void
    {
        $request = m::mock(ServerRequestInterface::class);

        $result = $this->controller()->callValidateReturnTo('/d/42?page=2', $request);

        $this->assertEquals('/d/42?page=2', $result);
    }
}
