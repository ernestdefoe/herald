<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/*
 * Members' "no thanks" moves from a column on Flarum's users table to
 * Herald's own table, which holds only the members who opted out (everyone
 * else is subscribed, as before). The opt-outs are copied across before the
 * column is dropped, and down() puts them back.
 */
return [
    'up' => function (Builder $schema) {
        if (! $schema->hasTable('herald_optouts')) {
            $schema->create('herald_optouts', function (Blueprint $table) {
                $table->unsignedInteger('user_id')->primary();
                $table->dateTime('created_at')->nullable();

                $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        if ($schema->hasColumn('users', 'herald_subscribed')) {
            $db = $schema->getConnection();

            $db->table('users')->where('herald_subscribed', false)->select('id')->orderBy('id')->chunk(1000, function ($users) use ($db) {
                $db->table('herald_optouts')->insertOrIgnore($users->map(fn ($user) => ['user_id' => $user->id, 'created_at' => null])->all());
            });

            $schema->table('users', function (Blueprint $table) {
                $table->dropColumn('herald_subscribed');
            });
        }
    },

    'down' => function (Builder $schema) {
        if (! $schema->hasColumn('users', 'herald_subscribed')) {
            $schema->table('users', function (Blueprint $table) {
                $table->boolean('herald_subscribed')->default(true);
            });
        }

        if ($schema->hasTable('herald_optouts')) {
            $db = $schema->getConnection();

            $db->table('herald_optouts')->select('user_id')->orderBy('user_id')->chunk(1000, function ($rows) use ($db) {
                $db->table('users')->whereIn('id', $rows->pluck('user_id')->all())->update(['herald_subscribed' => false]);
            });

            $schema->drop('herald_optouts');
        }
    },
];
