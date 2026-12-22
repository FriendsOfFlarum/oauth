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

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource;
use Flarum\Api\Schema;
use Flarum\Extend;
use Flarum\Frontend\Document;
use Flarum\Search\Database\DatabaseSearchDriver;
use Flarum\User\Event\LoggedOut;
use Flarum\User\Event\RegisteringFromProvider;
use Flarum\User\Search\UserSearcher;
use FoF\OAuth\Events\OAuthLoginSuccessful;

return [
    (new Extend\Frontend('forum'))
        ->js(__DIR__.'/js/dist/forum.js')
        ->css(__DIR__.'/resources/less/forum.less')
        ->jsDirectory(__DIR__.'/js/dist/forum'),

    (new Extend\Frontend('admin'))
        ->js(__DIR__.'/js/dist/admin.js')
        ->css(__DIR__.'/resources/less/admin.less')
        ->content(function (Document $document) {
            $document->payload['fof-oauth'] = resolve('fof-oauth.providers.admin');
        }),

    new Extend\Locales(__DIR__.'/resources/locale'),

    (new Extend\View())->namespace('fof-oauth', __DIR__.'/resources/views'),

    (new Extend\Middleware('forum'))
        ->add(Middleware\ErrorHandler::class)
        ->add(Middleware\BindRequest::class)
        ->add(Middleware\RestrictPasswordReset::class),

    (new Extend\Middleware('api'))
        ->add(Middleware\BindRequest::class)
        ->add(Middleware\RestrictPasswordReset::class),

    // For native apps, which have no session to protect.
    (new Extend\Routes('api'))
        ->post('/fof/oauth/{provider}/token', 'fof-oauth.native-token', Controllers\NativeTokenController::class),

    (new Extend\Csrf())
        ->exemptRoute('fof-oauth.native-token'),

    (new Extend\ThrottleApi())
        ->set('fof-oauth-native-sign-in', NativeSignIn\NativeSignInThrottler::class),

    (new Extend\Auth())
        ->addPasswordChecker('fof-oauth.oauth_only', Auth\OAuthOnlyPasswordChecker::class),

    new Extend\ApiResource(Api\Resource\ProviderResource::class),

    (new Extend\ServiceProvider())
        ->register(OAuthServiceProvider::class),

    (new Extend\ApiResource(Resource\ForumResource::class))
        ->fields(Api\AddForumAttributes::class),
    (new Extend\ApiResource(Resource\UserResource::class))
        ->fields(Api\AddUserAttributes::class)
        ->endpoint(Endpoint\Create::class, function (Endpoint\Create $endpoint) {
            // The hook's class-string form is instantiated without the container, so resolve it here.
            return $endpoint->before(fn (Context $context) => resolve(Api\RequireRegistrationToken::class)($context));
        }),

    (new Extend\Settings())
        ->default('fof-oauth.only_icons', false)
        ->default('fof-oauth.update_email_from_provider', true)
        ->default('fof-oauth.oauth_only', false)
        ->serializeToForum('fof-oauth.only_icons', 'fof-oauth.only_icons', 'boolVal')
        ->default('fof-oauth.log-oauth-errors', false),

    (new Extend\Event())
        ->listen(RegisteringFromProvider::class, Listeners\AssignToUser::class)
        ->listen(OAuthLoginSuccessful::class, Listeners\UpdateEmailFromProvider::class)
        ->listen(LoggedOut::class, Listeners\HandleLogout::class)
        ->subscribe(Listeners\ClearOAuthCache::class),

    (new Extend\Conditional())
        ->whenExtensionEnabled('flarum-gdpr', fn () => [
            (new Extend\ApiResource(Resource\ForumResource::class))
                ->fields(fn () => [
                    Schema\Str::make('passwordlessSignUp')
                        ->get(fn ($model, Context $context) => !$context->getActor()->isGuest() && $context->getActor()->loginProviders()->count() > 0),
                ]),
        ]),
    (new Extend\SearchDriver(DatabaseSearchDriver::class))
        ->addFilter(UserSearcher::class, Query\SsoIdFilter::class),
];
