<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Middleware;

use Flarum\Foundation\ValidationException;
use Flarum\Http\UrlGenerator;
use Flarum\Locale\TranslatorInterface;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\OAuth\Controllers\AbstractOAuthController;
use FoF\OAuth\Errors\AuthenticationException;
use FoF\OAuth\Errors\FailureDetail;
use FoF\OAuth\ReturnPath;
use Illuminate\Contracts\Cache\Store as CacheStore;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Laminas\Diactoros\Response\HtmlResponse;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;

class ErrorHandler implements MiddlewareInterface
{
    public function __construct(
        protected ViewFactory $view,
        protected TranslatorInterface $translator,
        protected UrlGenerator $url,
        protected CacheStore $cache,
        protected SettingsRepositoryInterface $settings,
        protected LoggerInterface $logger
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            return $handler->handle($request);
        } catch (AuthenticationException $exception) {
            $this->log($exception);

            $returnTo = $exception->returnTo === null
                ? $this->resolveReturnTo($request)
                : ReturnPath::resolve($exception->returnTo, ReturnPath::forumHome($this->url));

            $view = $this->view->make('fof-oauth::error')
                ->with('message', $this->getMessage($exception))
                ->with('returnUrl', $returnTo)
                ->with('backLabel', $this->translator->trans('fof-oauth.forum.error.back_button'));

            return new HtmlResponse($view->render(), 401, ['Referrer-Policy' => 'no-referrer']);
        }
    }

    /**
     * Attempt to retrieve the returnTo URL from the session cache so we can
     * offer the user a sensible "back to forum" link on the error page.
     */
    protected function resolveReturnTo(ServerRequestInterface $request): string
    {
        /** @var \Illuminate\Session\Store|null $session */
        $session = $request->getAttribute('session');

        $returnTo = $session
            ? $this->cache->get(AbstractOAuthController::SESSION_RETURN_TO.'_'.$session->getId())
            : null;

        return ReturnPath::resolve($returnTo, ReturnPath::forumHome($this->url));
    }

    protected function getMessage(AuthenticationException $exception): string
    {
        // Validation messages are written for the user.
        if ($exception->getPrevious() instanceof ValidationException) {
            return $exception->getMessage();
        }

        $code = $exception->getShortCode();

        $code = $this->isKnown($code) ? $code : 'unknown';

        return $this->translation($code) ?? $code;
    }

    /**
     * Whether a short code is one of ours or another extension's, rather than a raw provider message.
     */
    protected function isKnown(string $code): bool
    {
        return isset(AuthenticationException::MESSAGE_TYPES[$code]) || $this->translation($code) !== null;
    }

    protected function translation(string $code): ?string
    {
        $key = "fof-oauth.forum.error.$code";
        $translation = $this->translator->trans($key);

        return $translation === $key ? null : $translation;
    }

    /**
     * Log the error code and a short description, not the exception's message or trace.
     */
    protected function log(AuthenticationException $exception): void
    {
        if (!$exception->shouldBeReported() && !$this->settings->get('fof-oauth.log-oauth-errors')) {
            return;
        }

        $code = $exception->getShortCode();
        $known = $this->isKnown($code);
        $cause = $exception->getPrevious() ?? ($known ? null : $exception);
        $detail = $exception->detail ?? ($cause === null ? null : FailureDetail::describe($cause));

        $this->logger->error(
            '[OAuth]'.($exception->provider === null ? '' : "[$exception->provider]")
            .' Login failed: '.($known ? $code : 'oauth_error')
            .($detail === null ? '' : " ($detail)")
        );
    }
}
