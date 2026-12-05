<?php

use Flarum\Database\Migration;
use Illuminate\Database\Schema\Blueprint;

/*
 * One row per forum email and language that an admin has changed. No row
 * means the email is sent exactly as its extension wrote it.
 *
 * locale '' is "every language"; a row for a language wins over it.
 */
return Migration::createTableIfNotExists('herald_email_templates', function (Blueprint $table) {
    $table->increments('id');
    $table->string('email_key', 190);
    $table->string('locale', 10)->default('');
    // translation key => the admin's wording
    $table->json('texts')->nullable();
    // a builder design that replaces the email's own layout, or null
    $table->json('blocks')->nullable();
    $table->boolean('enabled')->default(true);
    // what the original looked like when this was saved, to notice updates
    $table->string('original_hash', 40)->nullable();
    $table->unsignedInteger('updated_by')->nullable();
    $table->timestamps();

    $table->unique(['email_key', 'locale']);
    $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
});
