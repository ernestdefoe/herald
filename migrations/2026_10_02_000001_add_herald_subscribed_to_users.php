<?php

use Illuminate\Database\Schema\Builder;

/*
 * Herald 2.0 and earlier kept the members' newsletter switch as a column on
 * Flarum's users table. Since 2.1 it lives in Herald's own table
 * (herald_optouts, see 2026_12_06_000000_move_herald_subscribed_to_optouts),
 * so a new install has nothing to add here. Forums that ran this before keep
 * their column until that migration copies the opt-outs and drops it.
 */
return [
    'up' => function (Builder $schema) {
        // Nothing to do on a new install.
    },

    'down' => function (Builder $schema) {
        // Nothing was added.
    },
];
