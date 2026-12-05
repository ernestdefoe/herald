<?php

namespace ErnestDefoe\Herald\Emails;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;

/**
 * @property int $id
 * @property string $view
 * @property Carbon $last_seen_at
 */
class EmailSeen extends AbstractModel
{
    protected $table = 'herald_email_seen';

    protected $fillable = ['view', 'last_seen_at'];

    protected $casts = ['last_seen_at' => 'datetime'];
}
