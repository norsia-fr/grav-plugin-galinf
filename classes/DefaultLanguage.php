<?php

declare(strict_types=1);

namespace Grav\Plugin\Galinf;

use Grav\Common\Grav;

/**
 * The gallery lives in the site's DEFAULT language.
 *
 * On a multilingual site, the index keeps one entry per article, under its
 * route in the default language: the front reaches the article, its
 * full-size images, the info panel and the comments without a language
 * prefix, that is, in the default language. Whatever writes to the index or
 * looks pages up for it therefore goes through the default language, even
 * when the request runs in another one (Admin Next saving a translation
 * sends `?lang=`, which makes that language active for the whole request).
 *
 * Switching languages is only safe in the order the core asks for
 * (`Language::resetFallbackPageExtensions()`): the list of page files to
 * prefer is memoized under a key that does not include the language, and
 * without the reset every page would bind to the first language's file.
 *
 * On a single-language site, or when the default language is already the
 * active one, nothing is switched.
 */
final class DefaultLanguage
{
    /** Are pages built for the default language (or is the site single-language)? */
    public static function isActive(): bool
    {
        $language = Grav::instance()['language'];
        if (!$language->enabled()) {
            return true;
        }
        $active = $language->getActive();

        // No active language (no prefix in the address): Grav falls back to
        // the default one.
        return $active === null || $active === '' || $active === false
            || (string) $active === (string) $language->getDefault();
    }

    /**
     * Pages built for the default language. If another language is active,
     * it is switched for the REST OF THE REQUEST: for the CLI, Maintenance
     * endpoints and work done after the response (onShutdown), where nothing
     * needs the other language afterwards. Elsewhere, use run().
     *
     * @param bool $rebuild scan the folders again even when no switch is needed
     *                      (folders changed on disk during this request)
     * @return \Grav\Common\Page\Pages
     */
    public static function pages(bool $rebuild = false)
    {
        $grav  = Grav::instance();
        $pages = $grav['pages'];
        if (method_exists($pages, 'enablePages')) {
            $pages->enablePages();
        }
        if (!self::isActive()) {
            self::switchTo((string) $grav['language']->getDefault());
            $rebuild = true;
        }
        if ($rebuild) {
            $pages->reset();
        } else {
            $pages->init();
        }

        return $pages;
    }

    /**
     * Runs $fn(pages) with the default language, then puts the request's
     * language back (pages rebuilt for it).
     *
     * @template T
     * @param callable(\Grav\Common\Page\Pages): T $fn
     * @return T
     */
    public static function run(callable $fn)
    {
        if (self::isActive()) {
            return $fn(self::pages());
        }

        $active = (string) Grav::instance()['language']->getActive();
        try {
            return $fn(self::pages());
        } finally {
            self::switchTo($active);
            Grav::instance()['pages']->reset();
        }
    }

    private static function switchTo(string $lang): void
    {
        $language = Grav::instance()['language'];
        $language->setActive($lang);
        $language->resetFallbackPageExtensions();
    }
}
