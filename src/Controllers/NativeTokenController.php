<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Controllers;

use Flarum\Api\Client;
use Flarum\Forum\Auth\Registration;
use Flarum\Http\Exception\RouteNotFoundException;
use Flarum\Http\RememberAccessToken;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\Guest;
use Flarum\User\LoginProvider;
use Flarum\User\RegistrationToken;
use Flarum\User\User;
use FoF\OAuth\Errors\AuthenticationException;
use FoF\OAuth\Errors\FailureDetail;
use FoF\OAuth\Events\NativeSignInSuccessful;
use FoF\OAuth\Events\SettingSuggestions;
use FoF\OAuth\Events\SigningInFromNativeApp;
use FoF\OAuth\Jobs\ApplyProviderAvatar;
use FoF\OAuth\Jobs\CheckAndUpdateUserEmail;
use FoF\OAuth\NativeSignIn\IdTokenVerifier;
use FoF\OAuth\NativeSignIn\InvalidIdTokenException;
use FoF\OAuth\NativeSignIn\NativeApp;
use FoF\OAuth\NativeSignIn\NativeSignInException;
use FoF\OAuth\NativeSignIn\NativeSignInThrottler;
use FoF\OAuth\NativeSignIn\NativeTokens;
use FoF\OAuth\NativeSignIn\SigningKeysUnavailableException;
use FoF\OAuth\NativeSignIn\SupportsNativeSignIn;
use FoF\OAuth\NativeSignIn\UsedIdTokens;
use FoF\OAuth\Provider;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Bus\Dispatcher as Bus;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Arr;
use Laminas\Diactoros\Response\JsonResponse;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Exchanges the ID token a native app got from a provider for a forum token (OAuth 2.0 Token Exchange, RFC 8693).
 */
class NativeTokenController implements RequestHandlerInterface
{
    protected const string GRANT_TYPE = 'urn:ietf:params:oauth:grant-type:token-exchange';
    protected const string ID_TOKEN_TYPE = 'urn:ietf:params:oauth:token-type:id_token';
    protected const string ACCESS_TOKEN_TYPE = 'urn:ietf:params:oauth:token-type:access_token';

    /**
     * The length of `login_providers.identifier`.
     */
    protected const int MAX_IDENTIFIER_LENGTH = 100;

    public function __construct(
        protected Container $container,
        protected IdTokenVerifier $verifier,
        protected UsedIdTokens $usedTokens,
        protected NativeTokens $tokens,
        protected NativeSignInThrottler $throttler,
        protected SettingsRepositoryInterface $settings,
        protected Client $api,
        protected Dispatcher $events,
        protected Bus $bus,
        protected LoggerInterface $logger
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $provider = $this->provider((string) Arr::get($request->getQueryParams(), 'provider'));
        $app = $provider->nativeApp() ?? throw new RouteNotFoundException();

        try {
            $response = $this->exchange($request, $provider, $app);
        } catch (NativeSignInException $e) {
            $response = new JsonResponse(['error' => $e->error, 'error_description' => $e->description, ...$e->details], $e->status);
        }

        return $response->withHeader('Cache-Control', 'no-store');
    }

    protected function provider(string $name): Provider&SupportsNativeSignIn
    {
        foreach ($this->container->tagged('fof-oauth.providers') as $provider) {
            if ($provider instanceof Provider && $provider instanceof SupportsNativeSignIn
                && $provider->name() === $name && $provider->enabled()) {
                return $provider;
            }
        }

        throw new RouteNotFoundException();
    }

    protected function exchange(ServerRequestInterface $request, Provider&SupportsNativeSignIn $provider, NativeApp $app): ResponseInterface
    {
        $body = (array) $request->getParsedBody();
        $idToken = Arr::get($body, 'subject_token');

        if (Arr::get($body, 'grant_type') !== self::GRANT_TYPE) {
            throw new NativeSignInException('unsupported_grant_type', 'The grant type must be '.self::GRANT_TYPE.'.');
        }

        if (Arr::get($body, 'subject_token_type') !== self::ID_TOKEN_TYPE || !is_string($idToken)) {
            throw new NativeSignInException('invalid_request', 'The subject token must be an ID token.');
        }

        $claims = $this->verify($request, $provider, $app, $idToken);

        if (!$this->usedTokens->claim($idToken, $app)) {
            throw $this->invalidToken($request);
        }

        $token = null;

        try {
            return $this->signIn($request, $provider, $claims, $idToken, $token);
        } finally {
            // The app sends the same ID token again with what was missing, such as a username.
            if (!$token) {
                $this->usedTokens->release($idToken);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function verify(ServerRequestInterface $request, Provider $provider, NativeApp $app, #[\SensitiveParameter] string $idToken): array
    {
        try {
            return $this->verifier->verify($idToken, $app);
        } catch (SigningKeysUnavailableException $e) {
            if ($e->getCode() !== SigningKeysUnavailableException::REPEATED) {
                $this->logger->error("[OAuth][{$provider->name()}] Native sign-in failed: {$e->getMessage()}");
            }

            throw new NativeSignInException('temporarily_unavailable', 'The ID token could not be checked. Try again later.', 503);
        } catch (InvalidIdTokenException $e) {
            if ((bool) $this->settings->get('fof-oauth.log-oauth-errors')) {
                $this->logger->info("[OAuth][{$provider->name()}] Refused an ID token: {$e->getMessage()}");
            }

            throw $this->invalidToken($request);
        }
    }

    protected function invalidToken(ServerRequestInterface $request): NativeSignInException
    {
        $this->throttler->recordFailure($request);

        return new NativeSignInException('invalid_request', 'The ID token is not valid, or has been used already.');
    }

    /**
     * @param array<string, mixed>     $claims
     * @param RememberAccessToken|null $token  Set as soon as there is one, even if something fails after that.
     */
    protected function signIn(ServerRequestInterface $request, Provider&SupportsNativeSignIn $provider, array $claims, #[\SensitiveParameter] string $idToken, ?RememberAccessToken &$token): ResponseInterface
    {
        $name = $provider->name();
        $owner = $this->orRefuse($provider, fn () => $provider->nativeResourceOwner($claims));
        $identifier = (string) $owner->getId();

        if ($identifier === '' || strlen($identifier) > self::MAX_IDENTIFIER_LENGTH) {
            throw new NativeSignInException('invalid_request', 'The ID token does not identify the user.');
        }

        $link = $this->link($name, $identifier);
        $user = $link?->user;
        $registration = null;
        $linking = false;

        if (!$user) {
            $registration = $this->registration($provider, $owner, $claims, $idToken);
            $user = $this->userWithEmail($registration);
            $linking = $user !== null;
        }

        $username = $user ? null : $this->chosenUsername($request, $registration);

        $event = new SigningInFromNativeApp($user, $name, $identifier, $owner, $request);
        $this->throttler->limitAttempts($event, fn () => $this->events->dispatch($event));

        if (!$user) {
            $user = $this->register($request, $name, $identifier, $registration, $username);

            if ($user instanceof ResponseInterface) {
                return $user;
            }
        }

        // An existing link isn't created again, in case it was removed in the meantime.
        $link ??= $user->loginProviders()->firstOrCreate(['provider' => $name, 'identifier' => $identifier]);
        $link->touch();

        $token = $this->tokens->issue($user, $name, $request);

        if ($linking) {
            $this->provideAvatar($user, $provider, $owner, $idToken);
        }

        try {
            $this->events->dispatch(new NativeSignInSuccessful($user, $name, $identifier, $owner, $token));
        } catch (Throwable $e) {
            // The app won't get it.
            $token->delete();

            throw $e;
        }

        $this->updateEmail($provider, $owner, $identifier, $claims, $idToken);

        return new JsonResponse([
            'access_token'      => $token->token,
            'issued_token_type' => self::ACCESS_TOKEN_TYPE,
            'token_type'        => 'Token',
            'user_id'           => (string) $user->id,
            'token_id'          => (string) $token->id,
        ]);
    }

    protected function link(string $provider, string $identifier): ?LoginProvider
    {
        /** @var LoginProvider|null $link */
        $link = LoginProvider::query()->where('provider', $provider)->where('identifier', $identifier)->first();

        // MySQL and MariaDB ignore case and accents, so this can be someone else.
        if ($link && $link->identifier !== $identifier) {
            throw new NativeSignInException('invalid_request', 'The ID token does not identify the user.');
        }

        return $link;
    }

    /**
     * Turn the errors a provider can refuse someone with on the website into the endpoint's.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    protected function orRefuse(Provider $provider, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (AuthenticationException $e) {
            throw new NativeSignInException($e->getShortCode(), 'The provider refused the sign-in.');
        } catch (IdentityProviderException $e) {
            throw new NativeSignInException('access_denied', 'The provider refused the sign-in.');
        } catch (GuzzleException $e) {
            $this->logger->error("[OAuth][{$provider->name()}] Native sign-in failed: ".FailureDetail::describe($e));

            if (!FailureDetail::isTemporary($e)) {
                throw new NativeSignInException('access_denied', 'The provider refused the sign-in.');
            }

            throw new NativeSignInException('temporarily_unavailable', 'The provider could not be reached. Try again later.', 503);
        }
    }

    /**
     * @param array<string, mixed> $claims
     */
    protected function registration(Provider $provider, ResourceOwnerInterface $owner, array $claims, #[\SensitiveParameter] string $idToken): Registration
    {
        $given = new Registration();

        $this->orRefuse($provider, function () use ($provider, $given, $owner, $idToken) {
            $provider->suggestions($given, $owner, $idToken);
            $this->events->dispatch(new SettingSuggestions($provider->name(), $given, $owner, $idToken));
        });

        $registration = (new Registration())->setPayload($given->getPayload());

        foreach ($given->getSuggested() as $key => $value) {
            $registration->suggest($key, $value);
        }

        foreach ($given->getProvided() as $key => $value) {
            // Some providers trust every address on the website.
            if ($key === 'email' && !$this->isVerified($value, $claims)) {
                $registration->suggestEmail($value);
            } else {
                $registration->provide($key, $value);
            }
        }

        return $registration;
    }

    /**
     * @param array<string, mixed> $claims
     */
    protected function isVerified(?string $email, array $claims): bool
    {
        return $email !== null && ($claims['email'] ?? null) === $email && ($claims['email_verified'] ?? null) === true;
    }

    /**
     * Stricter than {@see \Flarum\Forum\Auth\ResponseFactory::findUserToLink()}: whoever created an account with an address
     * they never confirmed may not own it, and would share the account with its owner.
     */
    protected function userWithEmail(Registration $registration): ?User
    {
        $trusted = Arr::get($registration->getProvided(), 'email');
        $email = $trusted ?: Arr::get($registration->getSuggested(), 'email');

        if (!$email) {
            throw new NativeSignInException('invalid_email', 'The provider did not give an email address.');
        }

        $user = User::query()->where('email', $email)->first();

        // MySQL and MariaDB also ignore accents, which make it another address.
        if ($user && (!$trusted || !$user->is_email_confirmed || mb_strtolower($user->email) !== mb_strtolower($email))) {
            throw new NativeSignInException('email_unverified', 'An account uses this email address, but it has not been verified by both the provider and the forum.');
        }

        return $user;
    }

    protected function chosenUsername(ServerRequestInterface $request, Registration $registration): string
    {
        if (!$this->settings->get('allow_sign_up')) {
            throw new NativeSignInException('registration_closed', 'The forum does not accept new members.', 403);
        }

        $username = Arr::get((array) $request->getParsedBody(), 'username');

        // Core doesn't validate a blank one: https://github.com/flarum/framework/issues/5905
        if (is_string($username) && trim($username) !== '') {
            // Core uses the provider's over the one it's sent, without validating it.
            return $registration->getProvided()['username'] ?? $username;
        }

        $details = [...$registration->getSuggested(), ...$registration->getProvided()];

        throw new NativeSignInException('registration_required', 'Send the same request again with a username.', details: [
            'username' => $details['username'] ?? null,
            'email'    => $details['email'] ?? null,
        ]);
    }

    /**
     * @return User|ResponseInterface The API's response if it refuses.
     */
    protected function register(ServerRequestInterface $request, string $provider, string $identifier, Registration $registration, string $username): User|ResponseInterface
    {
        $provided = $registration->getProvided();
        $suggested = $registration->getSuggested();

        $token = RegistrationToken::generate($provider, $identifier, $provided, array_merge(['suggested' => $suggested], (array) $registration->getPayload()));
        $token->save();

        try {
            $response = $this->api
                ->withParentRequest($request)
                ->withActor(new Guest())
                ->withBody(['data' => ['type' => 'users', 'attributes' => array_filter([
                    'username' => $username,
                    'email'    => isset($provided['email']) ? null : ($suggested['email'] ?? null),
                    'token'    => $token->token,
                ], fn ($value) => $value !== null)]])
                ->post('/users');
        } finally {
            RegistrationToken::query()->whereKey($token->token)->delete();
        }

        $id = Arr::get((array) json_decode((string) $response->getBody(), true), 'data.id');

        return $id ? User::query()->findOrFail($id) : $response;
    }

    /**
     * Best effort, like on the website: nothing here may fail the sign-in.
     *
     * @see AbstractOAuthController::provideAvatarOnLink()
     */
    protected function provideAvatar(User $user, Provider $provider, ResourceOwnerInterface $owner, #[\SensitiveParameter] string $idToken): void
    {
        if ($user->getRawOriginal('avatar_url') !== null || (bool) $this->settings->get('fof-oauth.disable_avatars')) {
            return;
        }

        try {
            if ($url = $provider->avatarUrl($owner, $idToken)) {
                $this->bus->dispatch(new ApplyProviderAvatar($user->id, $url));
            }
        } catch (Throwable $e) {
            $this->logger->warning("[OAuth][{$provider->name()}] Could not apply the provider's avatar to user {$user->id}: ".FailureDetail::describe($e));
        }
    }

    /**
     * @param array<string, mixed> $claims
     *
     * @see \FoF\OAuth\Listeners\UpdateEmailFromProvider
     */
    protected function updateEmail(Provider $provider, ResourceOwnerInterface $owner, string $identifier, array $claims, #[\SensitiveParameter] string $idToken): void
    {
        if (!(bool) $this->settings->get('fof-oauth.update_email_from_provider')) {
            return;
        }

        try {
            $email = $provider->getProviderVerifiedEmail($owner, $idToken);

            if ($this->isVerified($email, $claims)) {
                $this->bus->dispatch(new CheckAndUpdateUserEmail($provider->name(), $identifier, $email));
            }
        } catch (Throwable $e) {
            $this->logger->warning("[OAuth][{$provider->name()}] Email sync skipped: ".FailureDetail::describe($e));
        }
    }
}
