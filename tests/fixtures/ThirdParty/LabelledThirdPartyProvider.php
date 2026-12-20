<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\OAuth\Tests\fixtures\ThirdParty;

/**
 * A provider whose button label is set by the admin, as fof/passport's is.
 */
class LabelledThirdPartyProvider extends ThirdPartyProvider
{
    public function name(): string
    {
        return 'labelled';
    }

    public function label(): ?string
    {
        return $this->getSetting('button_title');
    }
}
