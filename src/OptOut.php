<?php

namespace ErnestDefoe\Herald;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A member who turned Herald's mailings off. Members are opted in by default,
 * the way Invision Community does it, so only the exceptions are stored: no
 * row means subscribed. Kept in Herald's own table, not as a column on
 * Flarum's users table.
 *
 * @property int $user_id
 * @property Carbon $created_at
 */
class OptOut extends AbstractModel
{
    protected $table = 'herald_optouts';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = ['user_id', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public static function subscribed(int $userId): bool
    {
        return ! static::query()->whereKey($userId)->exists();
    }

    /** One INSERT or DELETE; a repeat does nothing. */
    public static function set(int $userId, bool $subscribed): void
    {
        if ($subscribed) {
            static::query()->whereKey($userId)->delete();
        } else {
            static::query()->insertOrIgnore(['user_id' => $userId, 'created_at' => Carbon::now()]);
        }
    }

    /**
     * Narrow a users query to members who did (or did not) opt out.
     *
     * @param Builder<\Flarum\User\User>|QueryBuilder $query
     */
    public static function constrain(Builder|QueryBuilder $query, bool $subscribed, string $userIdColumn = 'users.id'): void
    {
        $exists = fn ($sub) => $sub->select('herald_optouts.user_id')->from('herald_optouts')->whereColumn('herald_optouts.user_id', $userIdColumn);

        $subscribed ? $query->whereNotExists($exists) : $query->whereExists($exists);
    }
}
