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

use Flarum\Http\UrlGenerator;

final class ReturnPath
{
    public static function forumHome(UrlGenerator $url): string
    {
        $path = parse_url($url->to('forum')->base(), PHP_URL_PATH);

        return rtrim((string) $path, '/').'/';
    }

    public static function resolve(mixed $returnTo, string $forumHome): string
    {
        if (!is_string($returnTo) || !self::isSafe($returnTo)) {
            return $forumHome;
        }

        $path = substr($returnTo, 0, strcspn($returnTo, '?#'));
        $decodedPath = rawurldecode($path);

        // Check the decoded route before the browser or web server can normalize it.
        if (!self::isSafe($decodedPath) || preg_match('~//|[?#]|%[0-9a-f]{2}|(?:^|/)\.{1,2}(?:/|$)~i', $decodedPath)) {
            return $forumHome;
        }

        if ($path === rtrim($forumHome, '/')) {
            return $returnTo;
        }

        $decodedHome = rawurldecode($forumHome);
        if (!str_starts_with($path, $forumHome) || !str_starts_with($decodedPath, $decodedHome)) {
            return $forumHome;
        }

        $route = substr($decodedPath, strlen($decodedHome));

        return $route === 'auth' || str_starts_with($route, 'auth/') ? $forumHome : $returnTo;
    }

    public static function isSafe(string $path): bool
    {
        // Browsers normalize slashes and strip whitespace, and malformed UTF-8 cannot safely reach Location.
        return str_starts_with($path, '/')
            && !str_starts_with($path, '//')
            && !str_contains($path, '://')
            && !str_contains($path, '\\')
            && !preg_match('/[\x00-\x1F\x7F]/', $path)
            && preg_match('//u', $path) === 1
            && rtrim($path) === $path;
    }
}
