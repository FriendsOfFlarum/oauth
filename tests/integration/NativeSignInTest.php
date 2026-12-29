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

use Carbon\Carbon;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Http\AccessToken;
use Flarum\Http\RememberAccessToken;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\LoginProvider;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use FoF\OAuth\Controllers\NativeTokenController;
use FoF\OAuth\Errors\AuthenticationException;
use FoF\OAuth\Events\NativeSignInSuccessful;
use FoF\OAuth\Events\SettingSuggestions;
use FoF\OAuth\Events\SigningInFromNativeApp;
use FoF\OAuth\Extend\RegisterProvider;
use FoF\OAuth\Jobs\ApplyProviderAvatar;
use FoF\OAuth\NativeSignIn\IdTokenVerifier;
use FoF\OAuth\NativeSignIn\NativeSignInException;
use FoF\OAuth\NativeSignIn\NativeSignInThrottler;
use FoF\OAuth\NativeSignIn\NativeTokens;
use FoF\OAuth\Tests\fixtures\Flarum\IssuesFlarumIdTokens;
use FoF\OAuth\Tests\fixtures\NativeSignIn\NativeProvider;
use FoF\OAuth\Tests\fixtures\ThirdParty\ThirdPartyProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Cache\Repository as Cache;
use Laminas\Diactoros\ServerRequest;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class NativeSignInTest extends TestCase
{
    use RetrievesAuthorizedUsers;
    use PerformsOAuthLogin;
    use IssuesFlarumIdTokens;

    private const GRANT = 'urn:ietf:params:oauth:grant-type:token-exchange';
    private const ID_TOKEN = 'urn:ietf:params:oauth:token-type:id_token';

    private string $ip;

    protected function setUp(): void
    {
        parent::setUp();

        NativeProvider::$on = true;
        NativeProvider::$avatar = '';
        NativeProvider::$checksEmail = true;
        NativeProvider::$refusal = null;
        $this->ip = long2ip(random_int(1, 2 ** 31));

        $this->extension('fof-oauth');
        $this->extend(new RegisterProvider(NativeProvider::class), new RegisterProvider(ThirdPartyProvider::class));

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
                ['id' => 3, 'username' => 'linked', 'is_email_confirmed' => 1, 'email' => 'linked@machine.local'],
                ['id' => 4, 'username' => 'existing', 'is_email_confirmed' => 1, 'email' => 'existing@machine.local', 'avatar_url' => null],
                ['id' => 5, 'username' => 'unconfirmed', 'is_email_confirmed' => 0, 'email' => 'unconfirmed@machine.local'],
            ],
            LoginProvider::class => [
                ['id' => 1, 'user_id' => 3, 'provider' => 'native', 'identifier' => 'linked-id', 'created_at' => Carbon::now()],
            ],
        ]);

        $this->setting('fof-oauth.native', 1);
        $this->setting('fof-oauth.thirdparty', 1);
        $this->setting('fof-oauth.update_email_from_provider', 0);
        $this->setting('allow_sign_up', 1);
        $this->setting('mail_driver', 'log');
    }

    private function mockKeys(Response ...$responses): void
    {
        $container = $this->app()->getContainer();
        $cache = $container->make(Cache::class);
        $cache->forget('fof-oauth.native.jwks.'.hash('sha256', NativeProvider::ISSUER.'/jwks'));
        $cache->forget('fof-oauth.native.jwks.'.hash('sha256', NativeProvider::ISSUER.'/jwks').'.fetch');

        $http = new Client(['handler' => HandlerStack::create(new MockHandler($responses ?: [$this->jwksResponse(0), $this->jwksResponse(0)]))]);
        $container->instance(IdTokenVerifier::class, new IdTokenVerifier($cache, $http));
    }

    private function idToken(string $sub, array $claims = []): string
    {
        // `jti` keeps tokens issued in the same second apart.
        return $this->issueIdToken(NativeProvider::ISSUER, NativeProvider::APP, ['sub' => $sub, 'jti' => bin2hex(random_bytes(8)), ...$claims]);
    }

    private function newMember(array $claims = []): string
    {
        return $this->idToken('new-id', ['email' => 'new@machine.local', 'email_verified' => true, ...$claims]);
    }

    private function exchange(string $idToken, array $extra = [], string $provider = 'native', string $userAgent = 'TheApp/1.0 (Pixel 7)'): ResponseInterface
    {
        $request = new ServerRequest(
            ['REMOTE_ADDR' => $this->ip, 'HTTP_USER_AGENT' => $userAgent],
            [],
            "/api/fof/oauth/$provider/token",
            'POST'
        );

        return $this->send($request->withParsedBody([
            'grant_type'         => self::GRANT,
            'subject_token'      => $idToken,
            'subject_token_type' => self::ID_TOKEN,
            ...$extra,
        ]));
    }

    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true);
    }

    private function assertRefused(string $error, ResponseInterface $response, int $status = 400): void
    {
        $this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame($error, $this->json($response)['error'] ?? null);
        $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame(0, AccessToken::query()->count(), 'A token was issued.');
    }

    private function assertSignedIn(ResponseInterface $response): AccessToken
    {
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return AccessToken::query()->findOrFail($this->json($response)['token_id']);
    }

    #[Test]
    public function a_linked_member_gets_a_forum_token_that_works_on_the_api(): void
    {
        $this->mockKeys();

        $response = $this->exchange($this->idToken('linked-id'));

        $token = $this->assertSignedIn($response);
        $this->assertInstanceOf(RememberAccessToken::class, $token);
        $this->assertSame([
            'access_token'      => $token->token,
            'issued_token_type' => 'urn:ietf:params:oauth:token-type:access_token',
            'token_type'        => 'Token',
            'user_id'           => '3',
            'token_id'          => (string) $token->id,
        ], $this->json($response));
        $this->assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $this->assertSame('TheApp/1.0 (Pixel 7)', $token->last_user_agent);
        $this->assertStringNotContainsString('flarum_remember', $response->getHeaderLine('Set-Cookie'));

        $me = $this->send($this->request('GET', '/api/users/3')->withHeader('Authorization', "Token $token->token"));
        $this->assertSame('linked@machine.local', $this->json($me)['data']['attributes']['email']);
        $this->assertNotNull(LoginProvider::find(1)->last_login_at);
    }

    #[Test]
    public function a_form_that_is_not_a_token_exchange_is_refused(): void
    {
        $this->mockKeys();

        $this->assertRefused('unsupported_grant_type', $this->exchange($this->idToken('linked-id'), ['grant_type' => 'password']));
        $this->assertRefused('invalid_request', $this->exchange($this->idToken('linked-id'), ['subject_token_type' => 'urn:ietf:params:oauth:token-type:access_token']));
        $this->assertRefused('invalid_request', $this->exchange('', ['subject_token' => ['a']]));
        $this->assertRefused('invalid_request', $this->exchange(''));
    }

    #[Test]
    public function an_invalid_id_token_is_refused_without_saying_why(): void
    {
        $this->mockKeys();

        $response = $this->exchange($this->idToken('linked-id', ['aud' => 'the-website']));

        $this->assertRefused('invalid_request', $response);
        $this->assertStringNotContainsString('native app', (string) $response->getBody());
    }

    #[Test]
    public function keys_that_cannot_be_fetched_are_a_temporary_failure_and_are_logged(): void
    {
        $this->mockKeys(new Response(500));
        $logs = $this->captureLogs();

        $this->assertRefused('temporarily_unavailable', $this->exchange($this->idToken('linked-id')), 503);
        $this->assertTrue($logs->hasErrorThatContains('Could not fetch the keys'));
    }

    #[Test]
    public function an_id_token_signs_in_only_once(): void
    {
        $this->mockKeys();
        $idToken = $this->idToken('linked-id');

        $this->assertSignedIn($this->exchange($idToken));
        $again = $this->exchange($idToken);
        // The signature is the only part that isn't signed: its last character has bits that decoding ignores.
        $last = substr($idToken, -1);
        $respelled = $this->exchange(substr($idToken, 0, -1).chr(ord($last) + 1));

        $this->assertSame([400, 400], [$again->getStatusCode(), $respelled->getStatusCode()]);
        $this->assertSame(1, AccessToken::query()->count());
    }

    public static function unavailable(): array
    {
        return [
            'unknown provider'              => ['nonexistent', []],
            'provider without a native app' => ['thirdparty', []],
            'provider disabled'             => ['native', ['fof-oauth.native' => 0]],
        ];
    }

    #[Test]
    #[DataProvider('unavailable')]
    public function there_is_no_endpoint_without_native_sign_in(string $provider, array $settings): void
    {
        foreach ($settings as $key => $value) {
            $this->setting($key, $value);
        }
        $this->mockKeys();

        $this->assertSame(404, $this->exchange($this->idToken('linked-id'), [], $provider)->getStatusCode());
    }

    #[Test]
    public function a_provider_can_switch_native_sign_in_off(): void
    {
        NativeProvider::$on = false;
        $this->mockKeys();

        $this->assertSame(404, $this->exchange($this->idToken('linked-id'))->getStatusCode());
    }

    #[Test]
    public function a_verified_email_links_and_signs_in_the_account_that_uses_it(): void
    {
        NativeProvider::$avatar = 'https://id.example/avatar.png';
        $this->mockKeys();
        $jobs = [];
        $bus = $this->createStub(Bus::class);
        $bus->method('dispatch')->willReturnCallback(function ($job) use (&$jobs) {
            $jobs[] = $job;
        });
        $this->app()->getContainer()->instance(Bus::class, $bus);

        $token = $this->assertSignedIn($this->exchange($this->idToken('other-id', ['email' => 'existing@machine.local', 'email_verified' => true])));

        $this->assertSame(4, $token->user_id);
        $this->assertSame(4, LoginProvider::where('identifier', 'other-id')->value('user_id'));
        $this->assertCount(1, array_filter($jobs, fn ($job) => $job instanceof ApplyProviderAvatar));
    }

    public static function unverified(): array
    {
        return ['false' => [false], 'missing' => [null], 'the string "true"' => ['true']];
    }

    #[Test]
    #[DataProvider('unverified')]
    public function an_unverified_email_never_reaches_an_existing_account_even_if_the_provider_trusts_it(mixed $verified): void
    {
        $this->mockKeys();

        $this->assertRefused('email_unverified', $this->exchange($this->idToken('other-id', ['email' => 'existing@machine.local', 'email_verified' => $verified])));
        $this->assertSame(1, LoginProvider::query()->count());
    }

    #[Test]
    public function a_new_member_is_asked_for_a_username_then_signed_up_with_the_same_id_token(): void
    {
        $this->setting('fof-oauth.native.group', Group::MODERATOR_ID);
        $this->mockKeys();
        $idToken = $this->newMember();

        $ask = $this->exchange($idToken);
        $this->assertRefused('registration_required', $ask);
        $this->assertSame('suggested', $this->json($ask)['username']);
        $this->assertSame('new@machine.local', $this->json($ask)['email']);

        $token = $this->assertSignedIn($this->exchange($idToken, ['username' => 'chosen']));

        $user = User::findOrFail($token->user_id);
        $this->assertSame(['chosen', 'new@machine.local', true], [$user->username, $user->email, (bool) $user->is_email_confirmed]);
        $this->assertSame($user->id, LoginProvider::where('identifier', 'new-id')->value('user_id'));
        $this->assertTrue($user->groups()->whereKey(Group::MODERATOR_ID)->exists());
        $this->assertSame(0, RegistrationToken::query()->count());
    }

    #[Test]
    public function a_new_member_with_an_unverified_email_has_to_confirm_it(): void
    {
        $this->mockKeys();
        $logs = $this->captureLogs();

        $token = $this->assertSignedIn($this->exchange($this->newMember(['email_verified' => false]), ['username' => 'chosen']));

        $user = User::findOrFail($token->user_id);
        $this->assertSame('new@machine.local', $user->email);
        $this->assertFalse((bool) $user->is_email_confirmed);
        $this->assertCount(1, $this->sentMail($logs, 'new@machine.local'));
    }

    #[Test]
    public function a_username_that_is_taken_gives_the_usual_validation_error_and_can_be_corrected(): void
    {
        $this->mockKeys();
        $idToken = $this->newMember();

        $taken = $this->exchange($idToken, ['username' => 'existing']);

        $this->assertSame(422, $taken->getStatusCode());
        $this->assertSame('/data/attributes/username', $this->json($taken)['errors'][0]['source']['pointer']);
        $this->assertStringContainsString('no-store', $taken->getHeaderLine('Cache-Control'));
        $this->assertSame(0, RegistrationToken::query()->count());

        $this->assertSignedIn($this->exchange($idToken, ['username' => 'chosen']));
    }

    #[Test]
    public function only_the_username_can_be_chosen_when_signing_up(): void
    {
        $this->mockKeys();

        $token = $this->assertSignedIn($this->exchange($this->newMember(), ['username' => 'chosen', 'email' => 'other@machine.local', 'isEmailConfirmed' => true]));

        $this->assertSame('new@machine.local', User::findOrFail($token->user_id)->email);
    }

    #[Test]
    public function nobody_signs_up_while_registration_is_closed(): void
    {
        $this->setting('allow_sign_up', 0);
        $this->mockKeys();

        $this->assertRefused('registration_closed', $this->exchange($this->newMember()), 403);
        $this->assertRefused('registration_closed', $this->exchange($this->newMember(), ['username' => 'chosen']), 403);
        $this->assertSame(200, $this->exchange($this->idToken('linked-id'))->getStatusCode());
    }

    #[Test]
    public function members_can_sign_up_in_oauth_only_mode(): void
    {
        $this->setting('fof-oauth.oauth_only', 1);
        $this->mockKeys();

        $this->assertSignedIn($this->exchange($this->newMember(), ['username' => 'chosen']));
    }

    #[Test]
    public function an_id_token_without_an_email_is_refused_whether_or_not_the_provider_checks(): void
    {
        $this->mockKeys();
        $this->assertRefused('invalid_email', $this->exchange($this->idToken('new-id'), ['username' => 'chosen']));

        NativeProvider::$checksEmail = false;
        $this->assertRefused('invalid_email', $this->exchange($this->idToken('new-id'), ['username' => 'chosen']));
    }

    #[Test]
    public function an_account_whose_own_email_was_never_confirmed_is_not_taken_over_or_shared(): void
    {
        $this->mockKeys();

        $this->assertRefused('email_unverified', $this->exchange($this->idToken('other-id', ['email' => 'unconfirmed@machine.local', 'email_verified' => true])));
        $this->assertSame(1, LoginProvider::query()->count());
    }

    #[Test]
    public function identifiers_and_emails_the_database_only_considers_alike_do_not_match(): void
    {
        $this->mockKeys();

        // MySQL and MariaDB ignore case and accents.
        $this->assertNotSame(200, $this->exchange($this->idToken('LINKED-ID', ['email' => 'new@machine.local', 'email_verified' => true]))->getStatusCode());
        $this->assertNotSame(200, $this->exchange($this->idToken('other-id', ['email' => 'éxisting@machine.local', 'email_verified' => true]))->getStatusCode());
        $this->assertSame(0, AccessToken::query()->count());
    }

    #[Test]
    public function a_username_php_considers_empty_is_validated_like_any_other(): void
    {
        $this->mockKeys();

        $this->assertSame(422, $this->exchange($this->newMember(), ['username' => '0'])->getStatusCode());
        $this->assertSame(5, User::query()->count());
    }

    #[Test]
    public function an_extension_can_refuse_a_new_member_before_there_is_an_account(): void
    {
        $user = false;
        $this->extend((new Extend\Event())->listen(SigningInFromNativeApp::class, function (SigningInFromNativeApp $event) use (&$user) {
            $user = $event->user;

            throw new NativeSignInException('not_invited', 'Members only.');
        }));
        $this->mockKeys();

        $this->assertRefused('not_invited', $this->exchange($this->newMember(), ['username' => 'chosen']));
        $this->assertNull($user);
        $this->assertSame(5, User::query()->count());
    }

    #[Test]
    public function failed_second_factors_are_limited_per_member_whatever_the_ip_address(): void
    {
        $this->extend((new Extend\Event())->listen(SigningInFromNativeApp::class, function (SigningInFromNativeApp $event) {
            $otp = $event->request->getParsedBody()['otp'] ?? null;

            if ($otp !== 'right') {
                throw new NativeSignInException('two_factor_required', 'Enter a code.', failedAttempt: $otp !== null);
            }
        }));
        $this->mockKeys();
        $sub = 'linked-id';

        for ($i = 0; $i < NativeSignInThrottler::$maxAttempts + 1; $i++) {
            $this->assertRefused('two_factor_required', $this->exchange($this->idToken($sub)));
        }
        $this->assertRefused('two_factor_required', $this->exchange($this->idToken($sub), ['otp' => 'wrong']));
        $this->assertSignedIn($this->exchange($this->idToken($sub), ['otp' => 'right']))->delete();

        for ($i = 0; $i < NativeSignInThrottler::$maxAttempts; $i++) {
            $this->ip = "203.0.113.$i";
            $this->assertRefused('two_factor_required', $this->exchange($this->idToken($sub), ['otp' => 'wrong']));
        }
        $this->ip = '203.0.113.200';
        $this->assertRefused('too_many_attempts', $this->exchange($this->idToken($sub), ['otp' => 'right']), 429);
    }

    #[Test]
    public function an_id_token_stays_used_when_a_listener_fails_after_the_forum_token_was_issued(): void
    {
        $this->extend((new Extend\Event())->listen(NativeSignInSuccessful::class, function () {
            throw new RuntimeException('broken listener');
        }));
        $this->mockKeys();
        $idToken = $this->idToken('linked-id');

        $this->assertSame(500, $this->exchange($idToken)->getStatusCode());
        $this->assertSame(400, $this->exchange($idToken)->getStatusCode());
        // The app never got the forum token.
        $this->assertSame(0, AccessToken::query()->count());
    }

    #[Test]
    public function failed_attempts_of_someone_without_an_account_are_limited_too(): void
    {
        $this->extend((new Extend\Event())->listen(SigningInFromNativeApp::class, function () {
            throw new NativeSignInException('invite_required', 'Wrong invite code.', failedAttempt: true);
        }));
        $this->mockKeys();

        for ($i = 0; $i < NativeSignInThrottler::$maxAttempts; $i++) {
            $this->assertRefused('invite_required', $this->exchange($this->newMember(), ['username' => 'chosen']));
        }
        $this->assertRefused('too_many_attempts', $this->exchange($this->newMember(), ['username' => 'chosen']), 429);
        $this->assertRefused('invite_required', $this->exchange($this->idToken('someone-else', ['email' => 'else@machine.local', 'email_verified' => true]), ['username' => 'other']));
    }

    #[Test]
    public function attempts_at_the_same_time_cannot_get_past_the_limit(): void
    {
        $during = null;
        $asked = 0;
        $this->extend((new Extend\Event())->listen(SigningInFromNativeApp::class, function () use (&$during, &$asked) {
            if (++$asked === 1) {
                $during = $this->exchange($this->idToken('linked-id'));
            }
        }));
        $this->mockKeys();

        $this->assertSignedIn($this->exchange($this->idToken('linked-id')));
        $this->assertSame([429, 'too_many_attempts'], [$during->getStatusCode(), $this->json($during)['error']]);
    }

    #[Test]
    public function a_link_removed_during_the_sign_in_stays_removed(): void
    {
        $this->extend((new Extend\Event())->listen(SigningInFromNativeApp::class, function () {
            LoginProvider::query()->delete();
        }));
        $this->mockKeys();

        $this->exchange($this->idToken('linked-id'));

        $this->assertSame(0, LoginProvider::query()->count());
    }

    #[Test]
    public function a_username_of_spaces_is_no_username(): void
    {
        $this->mockKeys();

        $this->assertRefused('registration_required', $this->exchange($this->newMember(), ['username' => '   ']));
    }

    #[Test]
    public function a_username_the_provider_decides_is_the_one_that_is_validated(): void
    {
        $this->extend((new Extend\Event())->listen(SettingSuggestions::class, function (SettingSuggestions $event) {
            $event->registration->provide('username', 'linked');
        }));
        $this->mockKeys();

        $this->assertSame(422, $this->exchange($this->newMember(), ['username' => 'chosen'])->getStatusCode());
    }

    public static function refusals(): array
    {
        return [
            'website sign-in error' => [new AuthenticationException('invalid_email'), 'invalid_email'],
            'library error'         => [new IdentityProviderException('Wrong tenant.', 0, []), 'access_denied'],
        ];
    }

    #[Test]
    #[DataProvider('refusals')]
    public function a_provider_can_refuse_someone(Throwable $refusal, string $error): void
    {
        NativeProvider::$refusal = $refusal;
        $this->mockKeys();

        $this->assertRefused($error, $this->exchange($this->idToken('linked-id')));
    }

    #[Test]
    #[TestWith([null, 'temporarily_unavailable', 503])]
    #[TestWith([403, 'access_denied', 400])]
    public function a_failed_request_to_the_provider_is_logged(?int $answer, string $error, int $status): void
    {
        $this->mockKeys();
        $logs = $this->captureLogs();
        $request = new Request('GET', 'https://native.example/?q=sample');
        NativeProvider::$refusal = $answer === null
            ? new ConnectException('sample', $request)
            : RequestException::create($request, new Response($answer));

        $this->assertRefused($error, $this->exchange($this->newMember()), $status);
        $messages = array_column($logs->getRecords(), 'message');
        $this->assertCount(1, $messages);
        $this->assertStringStartsWith('[OAuth][native] Native sign-in failed: GuzzleHttp', $messages[0]);
        $this->assertStringNotContainsString('sample', $messages[0]);
    }

    #[Test]
    public function used_id_tokens_are_remembered_after_the_cache_is_cleared_and_forgotten_once_expired(): void
    {
        $this->mockKeys();
        $table = $this->database()->table('fof_oauth_used_id_tokens');
        $table->insert(['hash' => 'old', 'expires_at' => Carbon::now()->subMinute()]);
        $idToken = $this->idToken('linked-id');

        $this->assertSignedIn($this->exchange($idToken));
        $this->app()->getContainer()->make(Cache::class)->clear();
        $this->mockKeys();

        $this->assertSame(400, $this->exchange($idToken)->getStatusCode());
        $this->assertFalse($this->database()->table('fof_oauth_used_id_tokens')->where('hash', 'old')->exists());
        $this->assertSame(1, $this->database()->table('fof_oauth_used_id_tokens')->count());
    }

    #[Test]
    public function a_new_members_avatar_is_left_to_core(): void
    {
        NativeProvider::$avatar = 'https://id.example/avatar.png';
        $this->mockKeys();
        $container = $this->app()->getContainer();
        $bus = $this->createMock(Bus::class);
        $bus->expects($this->never())->method('dispatch');
        $container->when(NativeTokenController::class)->needs(Bus::class)->give(fn () => $bus);
        $provided = null;
        RegistrationToken::saving(function (RegistrationToken $token) use (&$provided) {
            $provided = $token->user_attributes;
        });

        $this->assertSignedIn($this->exchange($this->newMember(), ['username' => 'chosen']));
        $this->assertSame(NativeProvider::$avatar, $provided['avatar_url']);
    }

    #[Test]
    public function an_identifier_too_long_to_store_is_refused(): void
    {
        $this->mockKeys();

        $this->assertRefused('invalid_request', $this->exchange($this->idToken(str_repeat('a', 101), ['email' => 'new@machine.local'])));
    }

    #[Test]
    public function extensions_can_change_the_suggestions(): void
    {
        $this->extend((new Extend\Event())->listen(SettingSuggestions::class, function (SettingSuggestions $event) {
            $event->registration->suggestUsername('from-extension');
        }));
        $this->mockKeys();

        $this->assertSame('from-extension', $this->json($this->exchange($this->newMember()))['username']);
    }

    #[Test]
    public function an_extension_can_refuse_a_sign_in_and_nothing_is_linked_or_used_up(): void
    {
        $refuse = true;
        $seen = null;
        $this->extend((new Extend\Event())->listen(SigningInFromNativeApp::class, function (SigningInFromNativeApp $event) use (&$refuse, &$seen) {
            $seen = [$event->user->id, $event->provider, $event->request->getParsedBody()['otp'] ?? null];

            if ($refuse) {
                throw new NativeSignInException('two_factor_required', 'Enter a code.');
            }
        }));
        $this->mockKeys();
        $idToken = $this->idToken('other-id', ['email' => 'existing@machine.local', 'email_verified' => true]);

        $this->assertRefused('two_factor_required', $this->exchange($idToken));
        $this->assertSame(1, LoginProvider::query()->count());

        $refuse = false;
        $this->assertSignedIn($this->exchange($idToken, ['otp' => '123456']));
        $this->assertSame([4, 'native', '123456'], $seen);
    }

    #[Test]
    public function extensions_hear_about_a_successful_sign_in(): void
    {
        $heard = null;
        $this->extend((new Extend\Event())->listen(NativeSignInSuccessful::class, function (NativeSignInSuccessful $event) use (&$heard) {
            $heard = $event;
        }));
        $this->mockKeys();

        $token = $this->assertSignedIn($this->exchange($this->idToken('linked-id')));

        $this->assertSame([3, 'native', 'linked-id', $token->id], [$heard->user->id, $heard->provider, $heard->identifier, $heard->token->id]);
    }

    public static function emailSync(): array
    {
        return ['verified' => [true, 1], 'unverified' => [false, 0]];
    }

    #[Test]
    #[DataProvider('emailSync')]
    public function only_a_verified_email_starts_an_email_change(bool $verified, int $mails): void
    {
        $this->setting('fof-oauth.update_email_from_provider', 1);
        $this->mockKeys();
        $logs = $this->captureLogs();

        $this->assertSignedIn($this->exchange($this->idToken('linked-id', ['email' => 'changed@machine.local', 'email_verified' => $verified])));

        $this->assertCount($mails, $this->sentMail($logs, 'changed@machine.local'));
    }

    #[Test]
    public function invalid_tokens_are_rate_limited_per_ip_address_but_sign_ins_are_not(): void
    {
        $this->mockKeys();

        for ($i = 0; $i < NativeSignInThrottler::$maxFailures + 1; $i++) {
            $this->assertSame(200, $this->exchange($this->idToken('linked-id'))->getStatusCode());
        }

        for ($i = 0; $i < NativeSignInThrottler::$maxFailures; $i++) {
            $this->assertSame(400, $this->exchange('nonsense')->getStatusCode());
        }

        $this->assertSame(429, $this->exchange($this->idToken('linked-id'))->getStatusCode());

        $this->ip = '203.0.113.9';
        $this->assertSame(200, $this->exchange($this->idToken('linked-id'))->getStatusCode());
    }

    #[Test]
    public function all_of_a_providers_app_sign_ins_can_be_ended_and_no_others(): void
    {
        $this->mockKeys();
        $app = $this->assertSignedIn($this->exchange($this->idToken('linked-id')));
        $website = RememberAccessToken::generate(3);
        $tokens = $this->app()->getContainer()->make(NativeTokens::class);

        $this->assertSame(0, $tokens->revoke('thirdparty'));
        $this->assertSame(1, $tokens->revoke('native'));

        $this->assertNull(AccessToken::find($app->id));
        $this->assertNotNull(AccessToken::find($website->id));
        $this->assertSame(0, $tokens->revoke('native'));
    }

    #[Test]
    public function a_member_can_end_the_apps_session_themselves(): void
    {
        $this->mockKeys();
        $token = $this->assertSignedIn($this->exchange($this->idToken('linked-id')));

        $response = $this->send($this->request('DELETE', "/api/access-tokens/$token->id")->withHeader('Authorization', "Token $token->token"));

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull(AccessToken::find($token->id));
    }
}
