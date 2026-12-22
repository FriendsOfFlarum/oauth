<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Tests\fixtures\NativeSignIn;

use Flarum\Forum\Auth\Registration;
use FoF\OAuth\NativeSignIn\NativeApp;
use FoF\OAuth\NativeSignIn\SupportsNativeSignIn;
use FoF\OAuth\Tests\fixtures\ThirdParty\ThirdPartyProvider;
use FoF\OAuth\Tests\fixtures\ThirdParty\ThirdPartyResourceOwner;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;

/**
 * A provider with a native app. Like many, it trusts every email address it is given.
 */
class NativeProvider extends ThirdPartyProvider implements SupportsNativeSignIn
{
    public const ISSUER = 'https://id.example';
    public const APP = 'the-app';

    public static bool $on = true;

    public static string $avatar = '';

    public static bool $checksEmail = true;

    public static ?\Throwable $refusal = null;

    public function name(): string
    {
        return 'native';
    }

    public function nativeApp(): ?NativeApp
    {
        return static::$on ? new NativeApp(self::ISSUER, self::ISSUER.'/jwks', [self::APP]) : null;
    }

    public function nativeResourceOwner(array $claims): ResourceOwnerInterface
    {
        if (static::$refusal) {
            throw static::$refusal;
        }

        return new ThirdPartyResourceOwner(['id' => $claims['sub'], ...$claims]);
    }

    public function suggestions(Registration $registration, mixed $user, string $token): void
    {
        $email = $user->getEmail();

        if (static::$checksEmail) {
            $this->verifyEmail($email);
        }

        if ($email !== null) {
            $registration->provideTrustedEmail($email);
        }

        if (static::$avatar !== '') {
            $registration->provideAvatar(static::$avatar);
        }

        $registration->suggestUsername('sug gested')->setPayload($user->toArray());
    }

    public function avatarUrl(mixed $user, string $token): ?string
    {
        return static::$avatar ?: null;
    }

    public function getProviderVerifiedEmail(mixed $user, string $token): ?string
    {
        return $user->getEmail();
    }
}
