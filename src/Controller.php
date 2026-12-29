<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth;

use Flarum\Foundation\ValidationException;
use FoF\OAuth\Controllers\AbstractOAuthController;
use FoF\OAuth\Errors\AuthenticationException;
use GuzzleHttp\Exception\GuzzleException;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use League\OAuth2\Client\Provider\ResourceOwnerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

abstract class Controller extends AbstractOAuthController
{
    protected function getRouteName(): string
    {
        return 'fof-oauth';
    }

    protected function getIdentifier(ResourceOwnerInterface $user): string
    {
        return (string) $user->getId();
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        try {
            return parent::handle($request);
        } catch (AuthenticationException|GuzzleException|IdentityProviderException|ValidationException $e) {
            throw $this->authenticationFailure($e);
        }
    }
}
