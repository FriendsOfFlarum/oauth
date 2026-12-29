<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Errors;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;
use UnexpectedValueException;

/**
 * A short, uniform description of why a request to a provider failed, built from the exception's type and codes, not its
 * message.
 */
class FailureDetail
{
    /**
     * The error codes to include: those of RFC 6749 and RFC 6750, and GitHub's and Google's own.
     */
    public const ERROR_CODES = [
        'access_denied',
        'bad_verification_code',
        'incorrect_client_credentials',
        'insufficient_scope',
        'invalid_client',
        'invalid_grant',
        'invalid_request',
        'invalid_scope',
        'invalid_token',
        'redirect_uri_mismatch',
        'server_error',
        'temporarily_unavailable',
        'unauthorized_client',
        'unsupported_grant_type',
        'unsupported_response_type',
        'unverified_user_email',
    ];

    public static function describe(Throwable $e): string
    {
        if ($e instanceof ProviderVerificationException) {
            return $e->getMessage();
        }

        if ($e instanceof AuthenticationException && $e->detail !== null) {
            return $e->detail;
        }

        $parts = [get_debug_type($e)];

        if (!$e instanceof GuzzleException && !$e instanceof IdentityProviderException) {
            $parts[0] .= ' at '.basename($e->getFile()).":{$e->getLine()}";
        }

        if ($e instanceof ConnectException || $e instanceof RequestException) {
            $errno = $e->getHandlerContext()['errno'] ?? 0;

            if (is_int($errno) && $errno !== 0) {
                $parts[] = "cURL error $errno";
            }
        }

        if ($e instanceof RequestException && $e->getResponse() !== null) {
            $parts[] = "HTTP {$e->getResponse()->getStatusCode()}";
        }

        if ($e instanceof IdentityProviderException) {
            if ($e->getCode() !== 0) {
                $parts[] = "code {$e->getCode()}";
            }

            $error = static::errorCode($e->getResponseBody());

            if ($error !== null) {
                $parts[] = $error;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Whether the provider couldn't answer, so trying again later may help.
     */
    public static function isTemporary(Throwable $e): bool
    {
        $status = match (true) {
            $e instanceof RequestException          => $e->getResponse()?->getStatusCode() ?? 500,
            $e instanceof IdentityProviderException => $e->getCode(),
            default                                 => 0,
        };

        // League's client throws UnexpectedValueException for an answer that isn't JSON, such as an error page.
        return $e instanceof ConnectException || $e instanceof UnexpectedValueException || ($status >= 500 && $status < 600);
    }

    protected static function errorCode(mixed $body): ?string
    {
        if ($body instanceof ResponseInterface) {
            try {
                $body = (string) $body->getBody();
            } catch (RuntimeException) {
                // The stream may be closed or detached.
                return null;
            }
        }

        if (is_string($body)) {
            $decoded = json_decode($body, true);

            // GitHub answers the token request with a form.
            if ($decoded === null) {
                parse_str($body, $decoded);
            }

            $body = $decoded;
        }

        $error = is_array($body) ? $body['error'] ?? null : null;

        return in_array($error, static::ERROR_CODES, true) ? $error : null;
    }
}
