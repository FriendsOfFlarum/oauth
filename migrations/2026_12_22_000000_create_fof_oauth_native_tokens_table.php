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
    'fof_oauth_native_tokens',
    function (Blueprint $table) {
        $table->unsignedInteger('access_token_id')->primary();
        $table->string('provider', 100)->index();

        $table->foreign('access_token_id')->references('id')->on('access_tokens')->cascadeOnDelete();
    }
);
