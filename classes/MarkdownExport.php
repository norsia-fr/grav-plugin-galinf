<?php

declare(strict_types=1);

namespace Grav\Plugin\Galinf;

/**
 * Grav's Markdown export (`<route>.md`, for AI agents): the galleries are
 * built by the script, so the export shows none of their images. The
 * frontmatter of a page holding a gallery gets `gallery: {images: N}`, the
 * number of images a visitor sees there.
 *
 * Only galleries in the page's CONTENT are found (shortcodes): Grav builds
 * the frontmatter before rendering the theme's templates, so a `galinf()`
 * call in a template is not seen.
 */
final class MarkdownExport
{
    /**
     * Number of images shown by the galleries of this HTML (the page's
     * processed content); 0 when there is none.
     *
     * A global gallery counts every visible image of the site; otherwise,
     * the images of each article shown (data-route), each article once.
     */
    public static function imageCount(string $html): int
    {
        if (!str_contains($html, 'galinf-gallery')
            || !preg_match_all('/<div class="galinf-gallery[^"]*"([^>]*)>/', $html, $matches)) {
            return 0;
        }

        $routes = [];
        $global = false;
        foreach ($matches[1] as $attrs) {
            if (preg_match('/\sdata-route="([^"]*)"/', $attrs, $m)) {
                $route = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
                if ($route !== '') {
                    $routes[$route] = true;
                }
            } else {
                $global = true;
            }
        }
        if (!$global && $routes === []) {
            return 0;
        }

        $db = IndexDatabase::fromConfig();
        if ($global) {
            return $db->countImages();
        }
        $count = 0;
        foreach (array_keys($routes) as $route) {
            $count += $db->countByRoute((string) $route);
        }

        return $count;
    }
}
