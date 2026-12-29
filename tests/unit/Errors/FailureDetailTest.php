<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Tests\unit\Errors;

use Flarum\Testing\unit\TestCase;
use FoF\OAuth\Errors\FailureDetail;
use FoF\OAuth\Errors\ProviderVerificationException;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Throwable;

class FailureDetailTest extends TestCase
{
    #[Test]
    #[DataProvider('failures')]
    public function describes_the_failure(Throwable $e, string $expected): void
    {
        $this->assertSame($expected, FailureDetail::describe($e));
    }

    public static function failures(): array
    {
        $request = new Request('GET', 'https://provider.example/me');
        $closed = Utils::streamFor('sample');
        $closed->close();
        $provider = IdentityProviderException::class;

        return [
            'any exception'            => [$local = new RuntimeException('sample', 5), RuntimeException::class.' at FailureDetailTest.php:'.$local->getLine()],
            'our own check'            => [new ProviderVerificationException('The subject does not match.', 0, ['sample']), 'The subject does not match.'],
            'connection failure'       => [new ConnectException('sample', $request, null, ['errno' => 28]), ConnectException::class.', cURL error 28'],
            'HTTP error'               => [new ClientException('sample', $request, new Response(403)), ClientException::class.', HTTP 403'],
            'known error in an array'  => [new IdentityProviderException('sample', 0, ['error' => 'invalid_client']), "$provider, invalid_client"],
            'known error in JSON'      => [new IdentityProviderException('sample', 401, '{"error":"invalid_grant"}'), "$provider, code 401, invalid_grant"],
            'known error in response'  => [new IdentityProviderException('sample', 400, new Response(400, [], '{"error":"invalid_scope"}')), "$provider, code 400, invalid_scope"],
            'known error in a form'    => [new IdentityProviderException('sample', 200, 'error=redirect_uri_mismatch&error_description=sample'), "$provider, code 200, redirect_uri_mismatch"],
            'unknown error'            => [new IdentityProviderException('sample', 0, ['error' => 'sample']), $provider],
            'unreadable response'      => [new IdentityProviderException('sample', 500, new Response(500, [], $closed)), "$provider, code 500"],
            'structured error'         => [new IdentityProviderException('sample', 190, ['error' => ['message' => 'sample']]), "$provider, code 190"],
        ];
    }
}
