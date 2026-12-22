<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Tests\unit\NativeSignIn;

use Carbon\Carbon;
use Firebase\JWT\JWT;
use Flarum\Testing\unit\TestCase;
use FoF\OAuth\NativeSignIn\IdTokenVerifier;
use FoF\OAuth\NativeSignIn\InvalidIdTokenException;
use FoF\OAuth\NativeSignIn\NativeApp;
use FoF\OAuth\NativeSignIn\SigningKeysUnavailableException;
use FoF\OAuth\Tests\fixtures\Flarum\IssuesFlarumIdTokens;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class IdTokenVerifierTest extends TestCase
{
    use IssuesFlarumIdTokens;

    private const ISSUER = 'https://id.example/api';
    private const APP = 'the-app';

    private Repository $cache;
    private MockHandler $http;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cache = new Repository(new ArrayStore());
        $this->http = new MockHandler();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function verify(string $idToken, ?NativeApp $app = null): array
    {
        $verifier = new IdTokenVerifier($this->cache, new Client(['handler' => HandlerStack::create($this->http)]));

        return $verifier->verify($idToken, $app ?? $this->nativeApp());
    }

    private function nativeApp(array $clientIds = [self::APP]): NativeApp
    {
        return new NativeApp(self::ISSUER, self::ISSUER.'/jwks', $clientIds);
    }

    private function assertRejected(string $idToken, ?NativeApp $app = null): void
    {
        try {
            $this->verify($idToken, $app);
        } catch (InvalidIdTokenException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The ID token was accepted.');
    }

    #[Test]
    public function a_token_the_issuer_signed_for_the_app_gives_its_claims(): void
    {
        $this->http->append($this->jwksResponse(0));

        $claims = $this->verify($this->issueIdToken(self::ISSUER, self::APP, ['azp' => self::APP, 'address' => ['country' => 'GB']]));

        $this->assertSame('42', $claims['sub']);
        $this->assertSame(['country' => 'GB'], $claims['address']);
    }

    public static function badClaims(): array
    {
        return [
            'another issuer'                   => [['iss' => 'https://test.id.example/api']],
            'no issuer'                        => [['iss' => null]],
            'another client'                   => [['aud' => 'the-website']],
            'another client as well'           => [['aud' => [self::APP, 'the-website']]],
            'no audience'                      => [['aud' => null]],
            'an empty audience list'           => [['aud' => []]],
            'requested by another client'      => [['azp' => 'the-website']],
            'expired'                          => [['exp' => time() - 120]],
            'no expiry'                        => [['exp' => null]],
            'issued too long ago'              => [['iat' => time() - 600]],
            'issued in the future'             => [['iat' => time() + 600]],
            'issued in the future, with nbf'   => [['iat' => time() + 600, 'nbf' => time()]],
            'no issue time'                    => [['iat' => null]],
            'no subject'                       => [['sub' => null]],
            'an empty subject'                 => [['sub' => '']],
            'a subject that is not a string'   => [['sub' => 42]],
        ];
    }

    #[Test]
    #[DataProvider('badClaims')]
    public function a_correctly_signed_token_with_bad_claims_is_rejected(array $claims): void
    {
        $this->http->append($this->jwksResponse(0));

        $this->assertRejected($this->issueIdToken(self::ISSUER, self::APP, $claims));
    }

    #[Test]
    public function any_of_the_providers_apps_may_sign_in(): void
    {
        $this->http->append($this->jwksResponse(0));

        $claims = $this->verify($this->issueIdToken(self::ISSUER, 'ios-app'), $this->nativeApp(['android-app', 'ios-app']));

        $this->assertSame('ios-app', $claims['aud']);
    }

    #[Test]
    public function a_token_signed_with_another_key_is_rejected(): void
    {
        $this->http->append($this->jwksResponse(0), $this->jwksResponse(0));

        $this->assertRejected($this->issueIdToken(self::ISSUER, self::APP, [], 1));
    }

    #[Test]
    public function a_token_signed_with_the_public_key_as_a_shared_secret_is_rejected(): void
    {
        $this->http->append($this->jwksResponse(0));

        $claims = ['iss' => self::ISSUER, 'aud' => self::APP, 'sub' => '42', 'iat' => time(), 'exp' => time() + 60];

        $this->assertRejected(JWT::encode($claims, self::signingKey(0)['public'], 'HS256', 'key-0'));
    }

    public static function malformedTokens(): array
    {
        $encode = fn (array $part) => JWT::urlsafeB64Encode((string) json_encode($part));
        $claims = $encode(['iss' => self::ISSUER, 'aud' => self::APP, 'sub' => '42', 'iat' => time(), 'exp' => time() + 60]);

        return [
            'empty'              => [''],
            'not a JWT'          => ['nonsense'],
            'not base64'         => ['%%.%%.%%'],
            'unsigned'           => [$encode(['alg' => 'none', 'typ' => 'JWT']).".$claims."],
            'a key id as a list' => [$encode(['alg' => 'RS256', 'kid' => ['key-0']]).".$claims.AAAA"],
        ];
    }

    #[Test]
    #[DataProvider('malformedTokens')]
    public function a_malformed_token_is_rejected(string $idToken): void
    {
        $this->http->append($this->jwksResponse(0), $this->jwksResponse(0));

        $this->assertRejected($idToken);
    }

    #[Test]
    public function the_keys_are_fetched_once_and_cached(): void
    {
        $this->http->append($this->jwksResponse(0));

        $this->verify($this->issueIdToken(self::ISSUER, self::APP));
        $this->verify($this->issueIdToken(self::ISSUER, self::APP, [], 0, true));

        $this->assertCount(0, $this->http);
    }

    #[Test]
    public function a_new_signing_key_is_picked_up(): void
    {
        $this->http->append($this->jwksResponse(0), $this->jwksResponse(0, 1));

        $this->verify($this->issueIdToken(self::ISSUER, self::APP, [], 0, true));
        $claims = $this->verify($this->issueIdToken(self::ISSUER, self::APP, [], 1, true));

        $this->assertSame('42', $claims['sub']);
    }

    #[Test]
    public function forged_tokens_cannot_make_the_forum_fetch_the_keys_over_and_over(): void
    {
        $this->http->append($this->jwksResponse(0), $this->jwksResponse(0));
        $this->verify($this->issueIdToken(self::ISSUER, self::APP));

        // One refresh, in case the key is new. A third request would find the mock's queue empty.
        for ($i = 0; $i < 3; $i++) {
            $this->assertRejected($this->issueIdToken(self::ISSUER, self::APP, [], 1, true));
        }

        $this->assertCount(0, $this->http);
    }

    public static function unusableKeyResponses(): array
    {
        return [
            'unreachable'        => [new ConnectException('unreachable', new Request('GET', self::ISSUER.'/jwks'))],
            'server error'       => [new Response(500)],
            'not JSON'           => [new Response(200, [], '<html>')],
            'no keys'            => [new Response(200, [], '{"keys":[]}')],
            'no RS256 key'       => [new Response(200, [], '{"keys":[{"kty":"oct","k":"AAAA","alg":"HS256","kid":"key-0"}]}')],
            'a broken RS256 key' => [new Response(200, [], '{"keys":[{"kty":"RSA","kid":"key-0"}]}')],
        ];
    }

    #[Test]
    #[DataProvider('unusableKeyResponses')]
    public function unusable_keys_are_the_providers_fault_not_the_tokens(mixed $response): void
    {
        $this->http->append($response);

        $this->expectException(SigningKeysUnavailableException::class);

        $this->verify($this->issueIdToken(self::ISSUER, self::APP));
    }

    #[Test]
    public function an_outage_is_remembered_briefly_so_requests_do_not_queue_up_behind_it(): void
    {
        $this->http->append(new Response(500), $this->jwksResponse(0));

        // A second fetch would succeed.
        for ($i = 0; $i < 3; $i++) {
            $this->assertKeysUnavailable($this->issueIdToken(self::ISSUER, self::APP));
        }
        $this->assertCount(1, $this->http);

        Carbon::setTestNow(Carbon::now()->addSeconds(IdTokenVerifier::KEYS_RETRY_INTERVAL + 1));
        $this->assertSame('42', $this->verify($this->issueIdToken(self::ISSUER, self::APP))['sub']);
    }

    #[Test]
    public function a_new_key_during_an_outage_is_the_providers_fault_every_time(): void
    {
        $this->http->append($this->jwksResponse(0), new Response(500));
        $this->verify($this->issueIdToken(self::ISSUER, self::APP));

        $this->assertKeysUnavailable($this->issueIdToken(self::ISSUER, self::APP, [], 1, true));
        $this->assertKeysUnavailable($this->issueIdToken(self::ISSUER, self::APP, [], 1, true));
    }

    #[Test]
    public function old_keys_keep_working_through_an_outage_and_are_replaced_after_it(): void
    {
        $this->http->append($this->jwksResponse(0), new Response(500), $this->jwksResponse(1));
        $this->verify($this->issueIdToken(self::ISSUER, self::APP));

        Carbon::setTestNow(Carbon::now()->addSeconds(IdTokenVerifier::KEYS_TTL + 1));
        $this->assertSame('42', $this->verify($this->issueIdToken(self::ISSUER, self::APP))['sub']);
        $this->assertCount(1, $this->http);

        // The provider has withdrawn the old key.
        Carbon::setTestNow(Carbon::now()->addSeconds(IdTokenVerifier::KEYS_REFRESH_INTERVAL + 1));
        $this->assertRejected($this->issueIdToken(self::ISSUER, self::APP));
        $this->assertCount(0, $this->http);
    }

    #[Test]
    public function requests_during_a_fetch_neither_repeat_it_nor_blame_the_token(): void
    {
        $during = function (int $key, bool $withKid) {
            return function () use ($key, $withKid) {
                $this->assertKeysUnavailable($this->issueIdToken(self::ISSUER, self::APP, [], $key, $withKid));

                return $this->jwksResponse($key);
            };
        };
        $this->http->append($during(0, true), $during(1, true));

        $this->assertSame('42', $this->verify($this->issueIdToken(self::ISSUER, self::APP, [], 0, true))['sub']);
        $this->assertSame('42', $this->verify($this->issueIdToken(self::ISSUER, self::APP, [], 1, true))['sub']);
        $this->assertCount(0, $this->http);
    }

    private function assertKeysUnavailable(string $idToken): void
    {
        try {
            $this->verify($idToken);
        } catch (SigningKeysUnavailableException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('The keys were available.');
    }

    #[Test]
    public function verifying_leaves_the_jwt_librarys_leeway_as_it_was(): void
    {
        $this->http->append($this->jwksResponse(0));
        $leeway = JWT::$leeway;

        $this->verify($this->issueIdToken(self::ISSUER, self::APP));

        $this->assertSame($leeway, JWT::$leeway);
    }

    public static function unsafeApps(): array
    {
        return [
            'keys over plain http' => ['http://id.example/jwks', [self::APP]],
            'no client'            => [self::ISSUER.'/jwks', []],
            'a blank client'       => [self::ISSUER.'/jwks', ['']],
        ];
    }

    #[Test]
    #[DataProvider('unsafeApps')]
    public function an_app_that_could_not_be_checked_safely_cannot_be_described(string $jwksUri, array $clientIds): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NativeApp(self::ISSUER, $jwksUri, $clientIds);
    }
}
