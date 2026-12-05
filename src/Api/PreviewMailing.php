<?php

namespace ErnestDefoe\Herald\Api;

use Carbon\Carbon;
use ErnestDefoe\Herald\Builder\Blocks;
use ErnestDefoe\Herald\Locale;
use ErnestDefoe\Herald\Mail\Renderer;
use ErnestDefoe\Herald\Mailing;
use ErnestDefoe\Herald\Personaliser;
use ErnestDefoe\Herald\Tag\TagRegistry;
use Flarum\User\User;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The email exactly as it would arrive, filled in with the ADMIN's own
 * details — what Invision's preview does — or a chosen member's. Works on
 * unsaved content, so the editor and the builder preview before anything is
 * saved; the builder's live preview is this, on every change.
 */
class PreviewMailing extends Action
{
    public function __construct(
        TranslatorInterface $translator,
        Blocks $blocks,
        private Renderer $renderer,
        private TagRegistry $tags,
        private Personaliser $personaliser,
        private Locale $locale,
    ) {
        parent::__construct($translator, $blocks);
    }

    public function respond(ServerRequestInterface $request, User $actor): mixed
    {
        $body = $this->body($request);

        if (isset($body['id']) && ! array_key_exists('content', $body) && ! array_key_exists('blocks', $body)) {
            // A saved mailing previews from what is STORED, exactly as it
            // would be sent. Re-parsing its source would run it through
            // whichever editor the forum uses today — a mailing written in
            // Markdown, previewed after a switch to a rich editor, would show
            // its asterisks.
            $mailing = Mailing::query()->findOrFail((int) $body['id']);
        } else {
            $mailing = new Mailing();
            $mailing->id = 0;
            $mailing->updated_at = Carbon::now();
            $mailing->subject = trim((string) ($body['subject'] ?? ''));
            $mailing->type = in_array($body['type'] ?? null, [Mailing::EDITOR, Mailing::BUILDER], true) ? $body['type'] : Mailing::EDITOR;
            $mailing->blocks = isset($body['blocks']) ? $this->blocks->normalise($body['blocks']) : null;
            $mailing->preheader = mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', (string) ($body['preheader'] ?? ''))), 0, 255) ?: null;

            if (! $mailing->isBuilt()) {
                $mailing->setSource((string) ($body['content'] ?? ''), $actor);
            }
        }

        $as = isset($body['userId']) ? User::query()->find((int) $body['userId']) : null;
        $as ??= $actor;

        $template = $this->renderer->template($mailing, $this->locale->for($as), false, true);
        $values = $this->tags->values(collect([$as]))[$as->id] ?? [];

        // Previewing as someone else shows their details, never their own
        // unsubscribe link: that link works without signing in.
        if ($as->id !== $actor->id) {
            $values['unsubscribe_url'] = '#unsubscribe';
        }

        return [
            'subject' => $this->personaliser->text($template->subject, $values),
            'html' => $this->personaliser->html($template->html, $values, $this->tags->urlTags()),
            'text' => $this->personaliser->text($template->text, $values, $this->tags->urlTags()),
        ];
    }
}
