<?php

namespace ErnestDefoe\Herald\Emails;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;

/**
 * @property int $id
 * @property int $template_id
 * @property array<string, string>|null $texts
 * @property list<array<string, mixed>>|null $blocks
 * @property bool $enabled
 * @property int|null $user_id
 * @property Carbon $created_at
 */
class EmailRevision extends AbstractModel
{
    protected $table = 'herald_email_revisions';

    protected $fillable = ['template_id', 'texts', 'blocks', 'enabled', 'user_id', 'created_at'];

    protected $casts = [
        'texts' => 'array',
        'blocks' => 'array',
        'enabled' => 'boolean',
        'created_at' => 'datetime',
    ];
}
