<?php

namespace ErnestDefoe\Herald\Emails;

use Closure;
use Illuminate\View\FileViewFinder;

/**
 * Flarum's view finder, with one change: an email view an admin redesigned
 * resolves to Herald's override view, and core's `mail::html` layout to
 * Herald's branded one when branding is on. The NAME is unchanged, so core's
 * mail composer still gives the view its mail translator, formatter and logo,
 * and the extension's own data (the notification, the recipient, the
 * unsubscribe link) arrives untouched.
 *
 * Only mail views are looked up in the override map: a name in `mail::` or
 * with "email" in it, the rule core uses. Everything else costs one
 * str_contains.
 */
class OverrideFinder extends FileViewFinder
{
    /** @var Closure(string): ?string|null */
    private ?Closure $override = null;

    public static function wrap(FileViewFinder $inner, Closure $override): self
    {
        $finder = new self($inner->getFilesystem(), $inner->getPaths(), $inner->getExtensions());

        foreach ($inner->getHints() as $namespace => $hints) {
            $finder->replaceNamespace($namespace, $hints);
        }

        $finder->override = $override;

        return $finder;
    }

    public function find($name)
    {
        if ($this->override && (str_starts_with($name, 'mail::') || str_contains($name, 'email')) && ($path = ($this->override)($name))) {
            return $path;
        }

        return parent::find($name);
    }

    /** Where the view really is, overridden or not. */
    public function original(string $name): string
    {
        return parent::find($name);
    }
}
