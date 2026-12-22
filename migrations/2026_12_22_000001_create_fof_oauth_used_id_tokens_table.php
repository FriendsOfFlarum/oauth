<?php

/*
 * This file is part of fof/oauth.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

return Migration::createTable(
    'fof_oauth_used_id_tokens',
    function (Blueprint $table) {
        $table->string('hash', 64)->primary();
        $table->dateTime('expires_at')->index();
    }
);
