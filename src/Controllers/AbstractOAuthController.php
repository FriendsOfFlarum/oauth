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

use Flarum\Forum\Auth\Registration;
use Flarum\Forum\Auth\ResponseFactory;
use Flarum\Foundation\ValidationException;
use Flarum\Http\RequestUtil;
use Flarum\Http\UrlGenerator;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\User\LoginProvider;
use Flarum\User\User;
use FoF\OAuth\Errors\AuthenticationException;
use FoF\OAuth\Errors\FailureDetail;
use FoF\OAuth\Errors\UnverifiedEmailInUseException;
use FoF\OAuth\Events\LinkingToProvider;
use FoF\OAuth\Events\OAuthLoginSuccessful;
use FoF\OAuth\Jobs\ApplyProviderAvatar;
use FoF\OAuth\ReturnPath;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Cache\Store as CacheStore;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Session\Store;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Laminas\Diactoros\Response\RedirectResponse;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Throwable;
use UnexpectedValueException;

abstract class AbstractOAuthController implements RequestHandlerInterface
{
    /**
     * @deprecated The state is stored in the pending authorization.
     */
    public const SESSION_OAUTH2STATE = 'oauth2state';

    /**
     * Cache key for the PKCE code verifier.
     */
    public const SESSION_OAUTH2_PKCE_CODE = 'oauth2_pkce_code';

    /**
     * @deprecated The account-linking user ID is stored in the pending authorization.
     */
    public const SESSION_LINKTO = 'linkTo';

    protected const SESSION_AUTHORIZATION = 'oauth2authorization';
    protected const AUTHORIZATION_ATTRIBUTE = 'fof-oauth.authorization';

    /**
     * Cache key for the validated returnTo URL.
     */
    public const SESSION_RETURN_TO = 'oauth_returnTo';

    /**
     * Cache key for the provider name (used by logout handler, email sync etc.).
     */
    public const SESSION_OAUTH2PROVIDER = 'oauth2provider';

    /**
     * Cache key for the fast-track OAuth data (token + resource owner).
     * Used to resume the flow after an interrupting step such as 2FA.
     */
    public const SESSION_OAUTH_DATA = 'oauth_data';

    /**
     * How long to hold OAuth session data in the cache (seconds).
     */
    public static int $OAUTH_DATA_CACHE_LIFETIME = 60 * 5; // 5 minutes

    public function __construct(
        protected ResponseFactory $response,
        protected SettingsRepositoryInterface $settings,
        protected UrlGenerator $url,
        protected Dispatcher $events,
        protected CacheStore $cache
    ) {
    }

    /**
     * @throws \Exception
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $provider = $this->buildProvider();

        /** @var Store $session */
        $session = $request->getAttribute('session');

        // Fast-track: resume a previously saved OAuth response (e.g. after 2FA).
        if ($this->get(self::SESSION_OAUTH_DATA, $session) !== null && $this->isFastTrack($session)) {
            $result = $this->fastTrack($session, $request);
            if ($result !== null) {
                return $result;
            }
        }

        if (!$this->hasAuthorizationCode($request)) {
            return $this->initiateAuthorization($provider, $session, $request);
        }

        $request = $request->withAttribute(
            self::AUTHORIZATION_ATTRIBUTE,
            $this->get(self::SESSION_AUTHORIZATION, $session)
        );
        $this->validateState($session, $request);

        $blocked = $this->blockedCompletion(
            RequestUtil::getActor($request),
            Arr::get($request->getAttribute(self::AUTHORIZATION_ATTRIBUTE), 'linkTo'),
            $session
        );
        if ($blocked !== null) {
            return $blocked;
        }

        // Restore the PKCE code verifier before exchanging the code.
        $pkceCode = $this->get(self::SESSION_OAUTH2_PKCE_CODE, $session);
        if (!empty($pkceCode)) {
            $provider->setPkceCode($pkceCode);
            $this->forget(self::SESSION_OAUTH2_PKCE_CODE, $session);
        }

        try {
            /** @var AccessToken $token */
            $token = $provider->getAccessToken('authorization_code', [
                'code' => Arr::get($request->getQueryParams(), 'code'),
            ]);

            $resourceOwner = $provider->getResourceOwner($token);
        } catch (Throwable $e) {
            // Provider clients throw all sorts here, down to a TypeError for an unexpected response.
            throw $this->authenticationFailure($e);
        }

        return $this->handleOAuthResponse($request, $token, $resourceOwner, $session);
    }

    protected function initiateAuthorization(
        AbstractProvider $provider,
        Store $session,
        ServerRequestInterface $request
    ): RedirectResponse {
        $queryParams = $request->getQueryParams();

        $requestedReturnTo = Arr::get($queryParams, 'returnTo', '');
        $returnTo = is_string($requestedReturnTo)
            ? $this->validateReturnTo($requestedReturnTo, $request)
            : ReturnPath::forumHome($this->url);

        $actor = RequestUtil::getActor($request);
        $linkTo = Arr::get($queryParams, 'linkTo');
        if ($linkTo) {
            if (!$actor->exists || $actor->id !== filter_var($linkTo, FILTER_VALIDATE_INT)) {
                $exception = new AuthenticationException('invalid_state');
                $exception->returnTo = $returnTo;

                throw $exception;
            }
        } elseif ($actor->exists) {
            return new RedirectResponse($returnTo);
        } else {
            $this->putForever(self::SESSION_OAUTH2PROVIDER, $this->getProviderName(), $session);
        }

        $this->put(self::SESSION_RETURN_TO, $returnTo, $session);

        $options = $this->getAuthorizationUrlOptions();

        // If PKCE is enabled for this provider, generate a verifier and inject the challenge manually.
        // (League's AbstractProvider only auto-generates PKCE when getPkceMethod() is overridden,
        // which none of the concrete provider packages do — so we drive it ourselves.)
        if ($this->isPkceEnabled()) {
            $verifier = rtrim(strtr(base64_encode(random_bytes(64)), '+/', '-_'), '=');
            $provider->setPkceCode($verifier);
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            $options['code_challenge'] = $challenge;
            $options['code_challenge_method'] = 'S256';
        }

        $authUrl = $provider->getAuthorizationUrl($options);

        $this->put(self::SESSION_AUTHORIZATION, [
            'state'    => $provider->getState(),
            'provider' => $this->getProviderName(),
            'linkTo'   => $linkTo ? $actor->id : null,
        ], $session);

        // Store the PKCE code verifier if we generated one.
        $pkceCode = $provider->getPkceCode();
        if (!empty($pkceCode)) {
            $this->put(self::SESSION_OAUTH2_PKCE_CODE, $pkceCode, $session);
        }

        $session->save();

        return new RedirectResponse($authUrl);
    }

    /**
     * Fast-track: if we already have a valid token + resource owner in the session
     * (e.g. after a 2FA step), skip re-doing the OAuth exchange.
     */
    protected function isFastTrack(Store $session): bool
    {
        $data = $this->get(self::SESSION_OAUTH_DATA, $session);

        return $data !== null
            && Arr::get($data, 'token') instanceof AccessTokenInterface
            && Arr::get($data, 'resourceOwner') instanceof ResourceOwnerInterface;
    }

    protected function fastTrack(Store $session, ServerRequestInterface $request): ?ResponseInterface
    {
        $data = $this->get(self::SESSION_OAUTH_DATA, $session);
        $token = Arr::get($data, 'token');
        $resourceOwner = Arr::get($data, 'resourceOwner');

        if ($token instanceof AccessTokenInterface && $resourceOwner instanceof ResourceOwnerInterface) {
            // A legacy link intent cannot be matched to the saved provider response.
            if ($this->get(self::SESSION_LINKTO, $session) !== null) {
                $this->forget(self::SESSION_LINKTO, $session);
                $this->forget(self::SESSION_AUTHORIZATION, $session);
                $this->forget(self::SESSION_OAUTH2_PKCE_CODE, $session);
                $this->forget(self::SESSION_OAUTH_DATA, $session);
                $exception = new AuthenticationException('invalid_state');
                $exception->returnTo = $this->consumeReturnTo($session);

                throw $exception;
            }

            return $this->handleOAuthResponse($request, $token, $resourceOwner, $session);
        }

        return null;
    }

    protected function hasAuthorizationCode(ServerRequestInterface $request): bool
    {
        return Arr::has($request->getQueryParams(), 'code');
    }

    /**
     * Validate the pending authorization loaded into the request by handle().
     */
    protected function validateState(Store $session, ServerRequestInterface $request): void
    {
        $returnedState = Arr::get($request->getQueryParams(), 'state');
        $authorization = $request->getAttribute(self::AUTHORIZATION_ATTRIBUTE);
        $savedState = Arr::get($authorization, 'state');

        if (!is_string($returnedState) || $returnedState === ''
            || !is_string($savedState) || $savedState === ''
            || Arr::get($authorization, 'provider') !== $this->getProviderName()
            || !hash_equals($savedState, $returnedState)
            || !$this->forget(self::SESSION_AUTHORIZATION, $session)
        ) {
            throw new AuthenticationException('invalid_state');
        }
    }

    protected function handleOAuthResponse(
        ServerRequestInterface $request,
        AccessTokenInterface $token,
        ResourceOwnerInterface $resourceOwner,
        Store $session
    ): ResponseInterface {
        $actor = RequestUtil::getActor($request);
        $authorization = $request->getAttribute(self::AUTHORIZATION_ATTRIBUTE);
        $linkToId = Arr::get($authorization, 'linkTo');
        $blocked = $this->blockedCompletion($actor, $linkToId, $session, $authorization === null);
        if ($blocked !== null) {
            return $blocked;
        }

        $returnTo = $this->consumeReturnTo($session);
        $alreadyLinked = $this->findLink($resourceOwner) !== null;
        $suggested = false;

        try {
            if ($linkToId !== null) {
                $response = $this->linkAccount($actor, $resourceOwner, $returnTo);

                if (!$alreadyLinked) {
                    $this->provideAvatarOnLink($actor, $resourceOwner, $token);
                }
            } else {
                $this->putForever(self::SESSION_OAUTH2PROVIDER, $this->getProviderName(), $session);

                // Normal login / registration flow.
                try {
                    $response = $this->response->make(
                        $this->getProviderName(),
                        $this->getIdentifier($resourceOwner),
                        function (Registration $registration) use ($resourceOwner, $token, &$suggested) {
                            $this->setSuggestions($registration, $resourceOwner, (string) $token);
                            $suggested = true;
                        },
                        $returnTo
                    );

                    // The account was linked by its email address just now, rather than signed up. The avatar comes from
                    // avatarUrl(), not the sign-up suggestions, which may hold a placeholder meant only for new accounts.
                    if (!$alreadyLinked && $suggested && ($link = $this->findLink($resourceOwner)) !== null) {
                        $this->provideAvatarOnLink($link->user, $resourceOwner, $token);
                    }
                } catch (UnverifiedEmailInUseException $e) {
                    return $this->unverifiedEmailInUseResponse($e, $returnTo);
                }
            }
        } catch (AuthenticationException|GuzzleException|IdentityProviderException|InvalidArgumentException|UnexpectedValueException|ValidationException $e) {
            $failure = $this->authenticationFailure($e);
            $failure->returnTo = $returnTo;

            throw $failure;
        }

        // Regenerate session ID after authentication to prevent session fixation.
        $session->regenerate(true);

        $this->dispatchSuccessEvent($token, $resourceOwner, $actor);

        return $response;
    }

    /**
     * The error to show for a failed login. Only a validation error is chained: its message is written for the user.
     */
    protected function authenticationFailure(Throwable $e): AuthenticationException
    {
        if ($e instanceof AuthenticationException) {
            $failure = $e;
        } else {
            $failure = match (true) {
                $e instanceof ValidationException       => new AuthenticationException($e->getMessage(), previous: $e),
                FailureDetail::isTemporary($e)          => new AuthenticationException('provider_unavailable'),
                $e instanceof IdentityProviderException => new AuthenticationException($e->getMessage()),
                default                                 => new AuthenticationException('oauth_error'),
            };
            $failure->detail = FailureDetail::describe($e);
        }

        $failure->provider ??= $this->getProviderName();

        return $failure;
    }

    private function blockedCompletion(
        User $actor,
        mixed $linkToId,
        Store $session,
        bool $isResuming = false
    ): ?RedirectResponse {
        $isLinking = $linkToId !== null;
        if ($isLinking ? $actor->exists && $actor->id === (int) $linkToId : !$actor->exists) {
            return null;
        }

        if ($isResuming) {
            $this->forget(self::SESSION_AUTHORIZATION, $session);
        }

        $this->forget(self::SESSION_OAUTH2_PKCE_CODE, $session);
        $this->forget(self::SESSION_OAUTH_DATA, $session);
        $returnTo = $this->consumeReturnTo($session);

        if ($isLinking) {
            $exception = new AuthenticationException('invalid_state');
            $exception->returnTo = $returnTo;

            throw $exception;
        }

        return new RedirectResponse($returnTo);
    }

    private function consumeReturnTo(Store $session): string
    {
        $returnTo = $this->get(self::SESSION_RETURN_TO, $session);
        $this->forget(self::SESSION_RETURN_TO, $session);

        return ReturnPath::resolve($returnTo, ReturnPath::forumHome($this->url));
    }

    protected function findLink(ResourceOwnerInterface $resourceOwner): ?LoginProvider
    {
        return LoginProvider::where('provider', $this->getProviderName())
            ->where('identifier', $this->getIdentifier($resourceOwner))
            ->first();
    }

    /**
     * Give an account that was just linked the provider's avatar, if it has none. Sign-ups get it from core.
     *
     * Best effort: the download runs as a queued job, and nothing here may fail the login. With the sync queue
     * driver the job runs during this request, so the first link can take a few seconds longer.
     */
    protected function provideAvatarOnLink(User $user, ResourceOwnerInterface $resourceOwner, AccessTokenInterface $token): void
    {
        if ($user->getRawOriginal('avatar_url') !== null || (bool) $this->settings->get('fof-oauth.disable_avatars')) {
            return;
        }

        try {
            $url = $this->providerAvatarUrl($resourceOwner, (string) $token);

            if (is_string($url) && $url !== '') {
                resolve(BusDispatcher::class)->dispatch(new ApplyProviderAvatar($user->id, $url));
            }
        } catch (Throwable $e) {
            resolve(LoggerInterface::class)->warning("[OAuth][{$this->getProviderName()}] Could not apply the provider's avatar to user {$user->id}: ".FailureDetail::describe($e));
        }
    }

    /**
     * The user's avatar URL at the provider, for an account that was just linked.
     */
    protected function providerAvatarUrl(ResourceOwnerInterface $resourceOwner, string $token): ?string
    {
        return null;
    }

    /**
     * Link the OAuth account to the authenticated user and redirect back.
     */
    protected function linkAccount(User $user, ResourceOwnerInterface $resourceOwner, string $returnTo): RedirectResponse
    {
        /** @var LoginProvider|null $existing */
        $existing = LoginProvider::where('identifier', $this->getIdentifier($resourceOwner))
            ->where('provider', $this->getProviderName())
            ->first();

        if ($existing && $existing->user_id !== $user->id) {
            throw new AuthenticationException('already_linked');
        }

        $this->events->dispatch(new LinkingToProvider(
            $this->getProviderName(),
            $this->getIdentifier($resourceOwner),
            $user
        ));

        $user->loginProviders()->firstOrCreate([
            'provider'   => $this->getProviderName(),
            'identifier' => $this->getIdentifier($resourceOwner),
        ])->touch();

        $base = $returnTo ?: ReturnPath::forumHome($this->url);
        $separator = str_contains($base, '?') ? '&' : '?';

        return new RedirectResponse($base.$separator.'_flarum_linked='.urlencode($this->getProviderName()));
    }

    /**
     * Redirect back with only the provider name, so the forum can ask the user to log in and link that provider.
     * The email is deliberately not put in the URL, where it would end up in logs and referrers.
     */
    protected function unverifiedEmailInUseResponse(UnverifiedEmailInUseException $e, string $returnTo): RedirectResponse
    {
        $base = $returnTo ?: ReturnPath::forumHome($this->url);
        $separator = str_contains($base, '?') ? '&' : '?';

        return new RedirectResponse($base.$separator.'_fof_oauth_unverified='.urlencode($e->provider));
    }

    /**
     * Dispatch OAuthLoginSuccessful after every successful OAuth callback.
     */
    protected function dispatchSuccessEvent(
        AccessTokenInterface $token,
        ResourceOwnerInterface $resourceOwner,
        ?User $actor
    ): void {
        $this->events->dispatch(new OAuthLoginSuccessful(
            $token,
            $resourceOwner,
            $this->getProviderName(),
            $this->getIdentifier($resourceOwner),
            $actor
        ));
    }

    protected function validateReturnTo(string $returnTo, ServerRequestInterface $request): string
    {
        $forumHome = ReturnPath::forumHome($this->url);

        if ($returnTo === '') {
            $referer = $request->getHeaderLine('Referer');
            $returnTo = parse_url($referer, PHP_URL_PATH) ?: '';
        }

        return ReturnPath::resolve($returnTo, $forumHome);
    }

    /**
     * Check the URL syntax. Forum-specific checks also need the configured base path.
     */
    public static function isSafeReturnPath(string $returnTo): bool
    {
        return ReturnPath::isSafe($returnTo);
    }

    // -------------------------------------------------------------------------
    // Cache helpers (keyed by session ID)
    // -------------------------------------------------------------------------

    protected function put(string $key, mixed $value, Store $session): bool
    {
        return $this->cache->put($this->cacheKey($key, $session), $value, self::$OAUTH_DATA_CACHE_LIFETIME);
    }

    protected function putForever(string $key, mixed $value, Store $session): bool
    {
        return $this->cache->forever($this->cacheKey($key, $session), $value);
    }

    protected function get(string $key, Store $session): mixed
    {
        return $this->cache->get($this->cacheKey($key, $session));
    }

    protected function forget(string $key, Store $session): bool
    {
        return $this->cache->forget($this->cacheKey($key, $session));
    }

    protected function has(string $key, Store $session): bool
    {
        return $this->cache->get($this->cacheKey($key, $session)) !== null;
    }

    protected function cacheKey(string $key, Store $session): string
    {
        return "{$key}_{$session->getId()}";
    }

    // -------------------------------------------------------------------------
    // Abstract interface — implemented by concrete controllers / AuthController
    // -------------------------------------------------------------------------

    /**
     * Return the route name used to build the OAuth callback redirect URI.
     * Example: 'fof-oauth'.
     */
    abstract protected function getRouteName(): string;

    /**
     * Build and return the configured League OAuth2 provider instance.
     */
    abstract protected function getProvider(string $redirectUri): AbstractProvider;

    /**
     * Return the provider name string as stored in `login_providers.provider`.
     * Example: 'github', 'google'.
     */
    abstract protected function getProviderName(): string;

    /**
     * Return the options array passed to `getAuthorizationUrl()`.
     * Use this to set scopes, access type, etc.
     */
    abstract protected function getAuthorizationUrlOptions(): array;

    /**
     * Whether PKCE (Proof Key for Code Exchange) should be used for this provider.
     */
    abstract protected function isPkceEnabled(): bool;

    /**
     * Extract the unique identifier for this user from the resource owner.
     */
    abstract protected function getIdentifier(ResourceOwnerInterface $user): string;

    /**
     * Populate the Registration value object with data from the provider.
     * Called only for new users during registration.
     */
    abstract protected function setSuggestions(Registration $registration, ResourceOwnerInterface $user, string $token): void;

    /**
     * Build the provider using the correct redirect URI.
     */
    private function buildProvider(): AbstractProvider
    {
        $redirectUri = $this->url->to('forum')->route(
            $this->getRouteName(),
            ['provider' => $this->getProviderName()]
        );

        return $this->getProvider($redirectUri);
    }
}
