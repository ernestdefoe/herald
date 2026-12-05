<?php

namespace ErnestDefoe\Herald\Emails;

use Closure;
use Illuminate\View\ViewFinderInterface;

/**
 * Flarum's own view finder, wrapped: an email view an admin redesigned
 * resolves to Herald's override view, and core's `mail::html` layout to
 * Herald's branded one when branding is on. Everything else, and every other
 * method, goes to the finder Flarum built, untouched.
 *
 * Why a wrapper: no extender can choose which FILE a view name loads per
 * language at send time, and copying an extension's views over its own would
 * break on its next update. The NAME is unchanged, so core's mail composer
 * still gives the view its mail translator, formatter and logo, and the
 * extension's data (the notification, the recipient, the unsubscribe link)
 * arrives untouched.
 *
 * Only mail views are looked up in the override map: a name in `mail::` or
 * with "email" in it, the rule core's composer uses. Anything else costs one
 * str_contains. With nothing customised and branding off, the answer is
 * always the inner finder's.
 *
 * @mixin \Illuminate\View\FileViewFinder
 */
class OverrideFinder implements ViewFinderInterface
{
    /**
     * @param Closure(string): ?string $override
     */
    public function __construct(
        private ViewFinderInterface $inner,
        private Closure $override,
    ) {
    }

    public function find($view)
    {
        if ((str_starts_with($view, 'mail::') || str_contains($view, 'email')) && ($path = ($this->override)($view))) {
            return $path;
        }

        return $this->inner->find($view);
    }

    /** Where the view really is, overridden or not. */
    public function original(string $view): string
    {
        return $this->inner->find($view);
    }

    public function inner(): ViewFinderInterface
    {
        return $this->inner;
    }

    public function addLocation($location)
    {
        $this->inner->addLocation($location);
    }

    public function addNamespace($namespace, $hints)
    {
        $this->inner->addNamespace($namespace, $hints);
    }

    public function prependNamespace($namespace, $hints)
    {
        $this->inner->prependNamespace($namespace, $hints);
    }

    public function replaceNamespace($namespace, $hints)
    {
        $this->inner->replaceNamespace($namespace, $hints);
    }

    public function addExtension($extension)
    {
        $this->inner->addExtension($extension);
    }

    public function flush()
    {
        $this->inner->flush();
    }

    /** getHints(), getPaths(), getFilesystem()… of the finder Flarum built. */
    public function __call(string $method, array $arguments): mixed
    {
        return $this->inner->{$method}(...$arguments);
    }
}
