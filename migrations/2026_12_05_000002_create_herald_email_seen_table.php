<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

/*
 * Which email views have really been sent, and when last. Written at most
 * once a day per view (a cache key gates it), so a busy forum does not write
 * a row for every message.
 */
return Migration::createTableIfNotExists('herald_email_seen', function (Blueprint $table) {
    $table->increments('id');
    $table->string('view', 190)->unique();
    $table->dateTime('last_seen_at');
});
