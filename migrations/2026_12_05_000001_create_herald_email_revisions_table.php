<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

/*
 * Earlier versions of a template, newest kept, so a change can be undone.
 * Pruned to the last 20 per template on save.
 */
return Migration::createTableIfNotExists('herald_email_revisions', function (Blueprint $table) {
    $table->increments('id');
    $table->unsignedInteger('template_id');
    $table->json('texts')->nullable();
    $table->json('blocks')->nullable();
    $table->boolean('enabled')->default(true);
    $table->unsignedInteger('user_id')->nullable();
    $table->dateTime('created_at');

    $table->index(['template_id', 'id']);
    $table->foreign('template_id')->references('id')->on('herald_email_templates')->cascadeOnDelete();
    $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
});
