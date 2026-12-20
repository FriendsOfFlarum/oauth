<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Tests\integration\api;

use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use FoF\OAuth\Extend\RegisterProvider;
use FoF\OAuth\Tests\fixtures\ThirdParty\LabelledThirdPartyProvider;
use Illuminate\Contracts\Cache\Repository;
use PHPUnit\Framework\Attributes\Test;

class ProviderLabelTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-oauth');
        $this->extend(new RegisterProvider(LabelledThirdPartyProvider::class));

        $this->prepareDatabase([
            'users' => [$this->normalUser()],
        ]);

        $this->setting('fof-oauth.github', 1);
        $this->setting('fof-oauth.labelled', 1);
    }

    protected function forumProviders(): array
    {
        $response = $this->send($this->request('GET', '/api'));

        $this->assertSame(200, $response->getStatusCode());

        $providers = json_decode((string) $response->getBody(), true)['data']['attributes']['fof-oauth'];

        return array_column($providers, null, 'name');
    }

    protected function linkedAccounts(): array
    {
        $response = $this->send(
            $this->request('GET', '/api/linked-accounts', ['authenticatedAs' => 2])
                ->withQueryParams(['filter' => ['userId' => 2]])
        );

        $this->assertSame(200, $response->getStatusCode());

        $accounts = array_column(json_decode((string) $response->getBody(), true)['data'], 'attributes');

        return array_column($accounts, null, 'name');
    }

    #[Test]
    public function forum_payload_includes_a_providers_label(): void
    {
        $this->setting('fof-oauth.labelled.button_title', 'Log in with Example');

        $providers = $this->forumProviders();

        $this->assertSame('Log in with Example', $providers['labelled']['label']);
        $this->assertNull($providers['github']['label']);
    }

    #[Test]
    public function an_empty_label_is_sent_as_null(): void
    {
        $this->assertNull($this->forumProviders()['labelled']['label']);
    }

    #[Test]
    public function a_label_that_is_zero_is_kept(): void
    {
        $this->setting('fof-oauth.labelled.button_title', '0');

        $this->assertSame('0', $this->forumProviders()['labelled']['label']);
    }

    #[Test]
    public function saving_the_label_setting_clears_the_cached_payload(): void
    {
        $this->config('debug', false);
        $this->setting('fof-oauth.labelled.button_title', 'Old label');

        $this->assertSame('Old label', $this->forumProviders()['labelled']['label']);

        /** @var Repository $cache */
        $cache = $this->app()->getContainer()->make(Repository::class);
        $cached = array_column($cache->get('fof-oauth.providers.forum'), null, 'name');
        $this->assertSame('Old label', $cached['labelled']['label']);

        $response = $this->send(
            $this->request('POST', '/api/settings', [
                'authenticatedAs' => 1,
                'json'            => ['fof-oauth.labelled.button_title' => 'New label'],
            ])
        );

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($cache->get('fof-oauth.providers.forum'));
    }

    #[Test]
    public function resetting_the_extensions_settings_clears_the_cached_payload(): void
    {
        $this->config('debug', false);
        $this->setting('fof-oauth.labelled.button_title', 'Old label');

        $this->assertSame('Old label', $this->forumProviders()['labelled']['label']);

        /** @var Repository $cache */
        $cache = $this->app()->getContainer()->make(Repository::class);
        $this->assertNotNull($cache->get('fof-oauth.providers.forum'));

        $response = $this->send(
            $this->request('DELETE', '/api/settings', [
                'authenticatedAs' => 1,
                'json'            => ['extensionId' => 'fof-oauth', 'keys' => ['fof-oauth.labelled.button_title']],
            ])
        );

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($cache->get('fof-oauth.providers.forum'));
    }

    #[Test]
    public function linked_accounts_include_a_providers_label(): void
    {
        $this->setting('fof-oauth.labelled.button_title', 'Log in with Example');

        $accounts = $this->linkedAccounts();

        $this->assertSame('Log in with Example', $accounts['labelled']['label']);
        $this->assertNull($accounts['github']['label']);
    }
}
