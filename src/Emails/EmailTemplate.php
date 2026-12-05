<?php

namespace ErnestDefoe\Herald\Emails;

use Carbon\Carbon;
use Flarum\Database\AbstractModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An admin's version of one forum email in one language ('' = every language).
 *
 * @property int $id
 * @property string $email_key
 * @property string $locale
 * @property array<string, string>|null $texts translation key => wording
 * @property list<array<string, mixed>>|null $blocks a builder design, or null to keep the email's own layout
 * @property bool $enabled
 * @property string|null $original_hash
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class EmailTemplate extends AbstractModel
{
    /** Revisions kept per template. */
    public const HISTORY = 20;

    protected $table = 'herald_email_templates';

    public $timestamps = true;

    protected $casts = [
        'texts' => 'array',
        'blocks' => 'array',
        'enabled' => 'boolean',
        'updated_by' => 'integer',
    ];

    /** @return HasMany<EmailRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(EmailRevision::class, 'template_id')->orderByDesc('id');
    }

    /**
     * Keep a copy of how this template was before a change, then drop the
     * oldest past the limit. One insert and two small queries, on save only.
     */
    public function remember(?int $userId): void
    {
        if (! $this->exists) {
            return;
        }

        $before = $this->newInstance([], true)->setRawAttributes($this->getRawOriginal(), true);

        EmailRevision::query()->create([
            'template_id' => $this->id,
            'texts' => $before->texts,
            'blocks' => $before->blocks,
            'enabled' => $before->enabled,
            'user_id' => $userId,
            'created_at' => Carbon::now(),
        ]);

        $keep = EmailRevision::query()->where('template_id', $this->id)->orderByDesc('id')->limit(self::HISTORY)->pluck('id')->all();

        EmailRevision::query()->where('template_id', $this->id)->whereNotIn('id', $keep)->delete();
    }
}
