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
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use Illuminate\Contracts\Cache\Repository as Cache;
use Throwable;
use UnexpectedValueException;

/**
 * Checks that an ID token was issued by a provider to one of the forum's native apps, just now.
 */
class IdTokenVerifier
{
    /**
     * Allowed clock difference with the provider, in seconds.
     */
    public const int LEEWAY = 60;

    /**
     * Seconds until the keys are fetched again. Older ones are still used, up to the maximum age, while that fails.
     */
    public const int KEYS_TTL = 86400;
    public const int KEYS_MAX_AGE = 3 * 86400;

    /**
     * Seconds between fetches of keys that are already cached. Anyone can send a token with an unknown key.
     */
    public const int KEYS_REFRESH_INTERVAL = 60;

    /**
     * Seconds to wait after a fetch failed, so an unreachable provider doesn't hold up a PHP worker per request.
     */
    public const int KEYS_RETRY_INTERVAL = 15;

    /**
     * Seconds a fetch may take, longer than its timeout.
     */
    protected const int KEYS_FETCH_TIME = 10;

    protected ClientInterface $http;

    public function __construct(
        protected Cache $cache,
        ?ClientInterface $http = null
    ) {
        $this->http = $http ?? new Client();
    }

    /**
     * @throws InvalidIdTokenException
     * @throws SigningKeysUnavailableException
     *
     * @return array<string, mixed> The ID token's claims.
     */
    public function verify(#[\SensitiveParameter] string $idToken, NativeApp $app): array
    {
        $claims = $this->decode($idToken, $app);

        if (($claims['iss'] ?? null) !== $app->issuer) {
            throw new InvalidIdTokenException('Unexpected issuer.');
        }

        // Every audience has to be one of the apps: a token also meant for another service could have been sent here by it.
        $audience = (array) ($claims['aud'] ?? []);

        if ($audience === [] || array_filter($audience, fn ($client) => !in_array($client, $app->clientIds, true)) !== []) {
            throw new InvalidIdTokenException('Not issued to a native app.');
        }

        if (isset($claims['azp']) && !in_array($claims['azp'], $app->clientIds, true)) {
            throw new InvalidIdTokenException('Requested by another client.');
        }

        // The library only checks `exp` when there is one, and doesn't check `iat` when there's an `nbf`.
        if (!is_numeric($claims['exp'] ?? null)) {
            throw new InvalidIdTokenException('No expiry.');
        }

        $age = is_numeric($claims['iat'] ?? null) ? time() - $claims['iat'] : null;

        if ($age === null || $age > $app->maxAge + self::LEEWAY || $age < -self::LEEWAY) {
            throw new InvalidIdTokenException('Not issued just now.');
        }

        if (!is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw new InvalidIdTokenException('No subject.');
        }

        return $claims;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(#[\SensitiveParameter] string $idToken, NativeApp $app): array
    {
        $kid = $this->keyId($idToken);
        $cacheKey = 'fof-oauth.native.jwks.'.hash('sha256', $app->jwksUri);
        $cached = $this->cache->get($cacheKey);
        $claims = null;

        if (is_array($cached)) {
            $claims = $this->decodeWith($idToken, $kid, JWK::parseKeySet($cached['jwks'], 'RS256'));

            if ($claims !== null && $cached['fetched_at'] > Carbon::now()->timestamp - self::KEYS_TTL) {
                return $claims;
            }
        }

        if (!$this->cache->add("$cacheKey.fetch", 'started', self::KEYS_FETCH_TIME)) {
            return $claims ?? throw ($this->cache->get("$cacheKey.fetch") === 'done'
                ? new InvalidIdTokenException('No known key verifies the signature.')
                : new SigningKeysUnavailableException("The keys at $app->jwksUri are being fetched, or could not be a moment ago.", SigningKeysUnavailableException::REPEATED));
        }

        try {
            $jwks = $this->fetchKeys($app->jwksUri);
            $keys = JWK::parseKeySet($jwks, 'RS256');
        } catch (Throwable $e) {
            $this->cache->put("$cacheKey.fetch", 'failed', self::KEYS_RETRY_INTERVAL);

            return $claims ?? throw new SigningKeysUnavailableException("Could not fetch the keys at $app->jwksUri: {$e->getMessage()}", 0, $e);
        }

        $this->cache->put($cacheKey, ['jwks' => $jwks, 'fetched_at' => Carbon::now()->timestamp], self::KEYS_MAX_AGE);

        if (is_array($cached)) {
            $this->cache->put("$cacheKey.fetch", 'done', self::KEYS_REFRESH_INTERVAL);
        } else {
            $this->cache->forget("$cacheKey.fetch");
        }

        return $this->decodeWith($idToken, $kid, $keys)
            ?? throw new InvalidIdTokenException('No key of the provider verifies the signature.');
    }

    /**
     * @param array<string, Key> $keys
     *
     * @return array<string, mixed>|null Null when none of the keys verifies the signature.
     */
    protected function decodeWith(#[\SensitiveParameter] string $idToken, ?string $kid, array $keys): ?array
    {
        $previousLeeway = JWT::$leeway;
        JWT::$leeway = self::LEEWAY;

        try {
            foreach ($kid === null ? $keys : array_intersect_key($keys, [$kid => true]) as $key) {
                try {
                    return (array) json_decode((string) json_encode(JWT::decode($idToken, $key)), true);
                } catch (SignatureInvalidException) {
                    continue;
                }
            }
        } catch (Throwable $e) {
            throw new InvalidIdTokenException($e->getMessage(), 0, $e);
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        return null;
    }

    /**
     * Null when the token doesn't say: every key is tried then.
     */
    protected function keyId(#[\SensitiveParameter] string $idToken): ?string
    {
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $idToken)[0]), true);

        if (!is_array($header) || ($header['alg'] ?? null) !== 'RS256') {
            throw new InvalidIdTokenException('Not an RS256 token.');
        }

        $kid = $header['kid'] ?? null;

        if ($kid !== null && !is_string($kid)) {
            throw new InvalidIdTokenException('Invalid key ID.');
        }

        return $kid;
    }

    /**
     * @return array{keys: list<array<string, mixed>>}
     */
    protected function fetchKeys(string $jwksUri): array
    {
        $response = $this->http->request('GET', $jwksUri, [
            'headers'         => ['Accept' => 'application/json'],
            'connect_timeout' => 3,
            'timeout'         => 5,
            'allow_redirects' => false,
            'http_errors'     => true,
        ]);
        $document = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

        $keys = array_values(array_filter(
            (array) ($document['keys'] ?? []),
            fn ($key) => is_array($key)
                && ($key['kty'] ?? null) === 'RSA'
                && ($key['use'] ?? 'sig') === 'sig'
                && ($key['alg'] ?? 'RS256') === 'RS256'
        ));

        if ($keys === []) {
            throw new UnexpectedValueException('no RS256 signing key');
        }

        return ['keys' => $keys];
    }
}
