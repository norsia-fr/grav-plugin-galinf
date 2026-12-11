<?php

declare(strict_types=1);

namespace Grav\Plugin\Galinf;

use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Page\Media;

/**
 * Indexing business logic: turns a Grav page into image rows ready for the
 * index, and delegates writing to IndexDatabase.
 *
 * Single source of truth shared by the event handlers AND the CLI.
 */
class Indexer
{
    private IndexDatabase $db;

    /** @var string[] Templates considered as indexable articles. */
    private array $templates;

    /** @var int Target width of generated thumbnails (px). */
    private int $thumbWidth;

    /** @var string[] "Root" routes: their descendant pages are indexed. */
    private array $roots;

    /** @var string[] Included image extensions (allow list, lowercase). */
    private array $extensions;

    /** @var string `.meta.yaml` tag hiding the image from its article's gallery (empty = none). */
    private string $excludeTagArticle;

    /** @var string `.meta.yaml` tag hiding the image from the global gallery (empty = none). */
    private string $excludeTagGlobal;

    /** Thumbnails: reuse what exists, create what is missing (default). */
    public const THUMBS_MISSING = 'missing';
    /** Thumbnails: create none (index only); missing → the original is served. */
    public const THUMBS_NONE = 'none';
    /** Thumbnails: recreate everything, even what exists. */
    public const THUMBS_FORCE = 'force';

    private string $thumbMode = self::THUMBS_MISSING;

    /** Thumbnails written to galinf-thumbs/ by this instance (reports). */
    private int $thumbsCreated = 0;

    /**
     * Why the last buildThumb() call returned no thumbnail (all null: it
     * returned one, or none was tried). See IndexDatabase::upgradeSchema.
     *
     * @var array{thumb_issue:?string, thumb_need:?int, thumb_left:?int}
     */
    private array $thumbIssue = self::NO_ISSUE;

    private const NO_ISSUE = ['thumb_issue' => null, 'thumb_need' => null, 'thumb_left' => null];

    /** @var string[] Names of the last article's selection that match none of its images. */
    private array $selectionMissing = [];

    /**
     * @param string[] $templates   indexed templates (empty = any template)
     * @param string[] $roots        page/folder routes whose descendants are
     *                              indexed (empty = the whole hierarchy)
     * @param string[] $extensions  included image extensions (without dot)
     * @param string $excludeTagArticle tag hiding the image from its
     *                              article's gallery (empty = feature off)
     * @param string $excludeTagGlobal  tag hiding the image from the global
     *                              gallery (empty = feature off)
     */
    public function __construct(
        IndexDatabase $db,
        array $templates,
        int $thumbWidth = 500,
        array $roots = [],
        array $extensions = ['jpg', 'jpeg', 'png', 'webp', 'gif'],
        string $excludeTagArticle = '',
        string $excludeTagGlobal = ''
    ) {
        $this->db = $db;
        $this->excludeTagArticle = mb_strtolower(trim($excludeTagArticle));
        $this->excludeTagGlobal  = mb_strtolower(trim($excludeTagGlobal));
        // Spaces around a name would make it match nothing ("/blog "): a
        // configuration edited by hand, or saved by an older admin field.
        $this->templates = self::cleanList($templates);
        $this->thumbWidth = $thumbWidth;
        $this->roots = self::cleanList($roots);
        // Normalize (lowercase, no dot, no duplicate), without the refused
        // formats (SVG: see Settings::REFUSED_EXTENSIONS).
        $this->extensions = Settings::cleanExtensions($extensions);
        if ($this->extensions === []) {
            $this->extensions = Settings::DEFAULT_EXTENSIONS;
        }
    }

    /**
     * Indexer set up from the plugin configuration. Single entry point: an
     * option added here applies to live indexing, reindexing and the CLI.
     */
    public static function fromConfig(IndexDatabase $db): self
    {
        $config = Grav::instance()['config'];

        return new self(
            $db,
            (array) $config->get('plugins.galinf.templates', ['item']),
            Settings::int('thumb_width'),   // bounded like in the admin form
            (array) $config->get('plugins.galinf.roots', []),
            (array) $config->get('plugins.galinf.extensions', ['jpg', 'jpeg', 'png', 'webp', 'gif']),
            (string) $config->get('plugins.galinf.exclude_tag_article', 'nogal'),
            (string) $config->get('plugins.galinf.exclude_tag_global', 'nogalinf')
        );
    }

    /**
     * Trimmed, non-empty, unique strings of a configured list.
     *
     * @param array<mixed> $list
     * @return string[]
     */
    private static function cleanList(array $list): array
    {
        $clean = [];
        foreach ($list as $item) {
            $item = \is_scalar($item) ? trim((string) $item) : '';
            if ($item !== '') {
                $clean[$item] = true;
            }
        }

        return array_map('strval', array_keys($clean));
    }

    public function setThumbMode(string $mode): void
    {
        $this->thumbMode = \in_array($mode, [self::THUMBS_NONE, self::THUMBS_FORCE], true)
            ? $mode
            : self::THUMBS_MISSING;
    }

    public function thumbsCreated(): int
    {
        return $this->thumbsCreated;
    }

    /**
     * Is a page an article to index?
     */
    /**
     * Has the site chosen which pages to index? With no template and no root
     * (the default after installing), nothing is indexed.
     */
    public function hasScope(): bool
    {
        return $this->templates !== [] || $this->roots !== [];
    }

    public function isIndexable(PageInterface $page): bool
    {
        if (!$this->hasScope()) {
            return false;
        }

        // Under an ancestor unpublished by hand whose `cascade_unpublish`
        // (Grav 2.2.29) hides everything below it.
        if (self::hiddenByAncestor($page)) {
            return false;
        }

        // Scheduled publishing: the article is indexed IN ADVANCE with its
        // dates, and the gallery only serves it during its publishing period
        // (IndexDatabase::live). Otherwise, Grav's published state.
        $schedule = self::schedule($page);
        if ($schedule === null) {
            if (!$page->published()) {
                return false;
            }
        } elseif ($schedule[1] !== null && $schedule[1] <= time()) {
            return false;   // publishing period already over
        }

        $route = (string) $page->route();
        if ($route === '') {
            return false;
        }

        // A folder with no page file (in this language): a translation only,
        // or a folder of images with no .md. Grav still builds an empty page
        // for it, which answers 404 along with its full-size images.
        if (!self::hasFile($page)) {
            return false;
        }

        // A page that cannot be reached by its address (routable: false, e.g.
        // a modular sub-page) has no place in a public gallery, and its
        // images would show up broken there.
        if (!self::reachable($page)) {
            return false;
        }

        // Only pages stored under user/pages/: plugins can register pages
        // from their own folder (e.g. the login plugin's /login), whose
        // files must never end up in a gallery.
        if (!self::underPagesFolder((string) $page->path())) {
            return false;
        }

        // Restricted page (`access:` rule on it or on an ancestor): never
        // indexed, with no exception or option. The gallery is public, and
        // thumbnails are COPIES served statically, outside any access
        // control: indexing a restricted page would expose its images to
        // those who are not allowed to see it.
        if (self::isProtected($page)) {
            return false;
        }

        // Template filter (empty list = any template, roots decide).
        if ($this->templates !== [] && !\in_array($page->template(), $this->templates, true)) {
            return false;
        }

        // Root filter (empty list = the whole site, templates decide).
        // Otherwise the page must be one of the roots or one of their
        // descendants.
        if ($this->roots !== [] && !$this->underRoots($route)) {
            return false;
        }

        return true;
    }

    private function underRoots(string $route): bool
    {
        foreach ($this->roots as $root) {
            $root = '/' . trim((string) $root, '/');
            if ($root === '/') {
                return true; // site root → everything
            }
            if ($route === $root || str_starts_with($route, $root . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Visible NOW (info panel, comment posting): indexable and published at
     * this instant according to Grav. A scheduled article is indexed in
     * advance but must not expose anything before its date.
     */
    public function isServable(PageInterface $page): bool
    {
        return $this->isIndexable($page) && $page->published();
    }

    /**
     * Publishing period [start, end] (timestamps or null) during which the
     * page is visible, or null if no date applies: its own dates, narrowed
     * by those of every ancestor whose `cascade_unpublish` (Grav 2.2.29)
     * unpublishes the pages below it along with itself.
     *
     * @return array{0:?int, 1:?int}|null
     */
    public static function schedule(PageInterface $page): ?array
    {
        [$start, $end] = self::ownSchedule($page) ?? [null, null];

        foreach (self::cascadingAncestors($page) as $ancestor) {
            [$s, $e] = self::ownSchedule($ancestor) ?? [null, null];
            if ($s !== null && ($start === null || $s > $start)) {
                $start = $s;
            }
            if ($e !== null && ($end === null || $e < $end)) {
                $end = $e;
            }
        }

        return $start === null && $end === null ? null : [$start, $end];
    }

    /**
     * Is the page under an ancestor that is unpublished WITHOUT dates (by
     * `published: false`) and cascades? Ancestors unpublished by their dates
     * are handled by schedule().
     */
    public static function hiddenByAncestor(PageInterface $page): bool
    {
        foreach (self::cascadingAncestors($page) as $ancestor) {
            if (self::ownSchedule($ancestor) === null && !$ancestor->published()) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ancestors whose unpublishing also unpublishes the page
     * (`cascade_unpublish`).
     *
     * @return PageInterface[]
     */
    private static function cascadingAncestors(PageInterface $page): array
    {
        $found = [];
        for ($p = $page->parent(), $guard = 0; $p !== null && $guard < 50; $p = $p->parent(), $guard++) {
            if ($p->cascadesUnpublish()) {
                $found[] = $p;
            }
        }
        return $found;
    }

    /**
     * The page's own scheduled publishing dates [start, end] (timestamps or
     * null), or null if the dates do not apply. Same rule as Grav
     * (Page::setPublishState): `system.pages.publish_dates` setting on and no
     * explicit `published:` in the header — an explicit value takes
     * precedence over the dates.
     *
     * @return array{0:?int, 1:?int}|null
     */
    private static function ownSchedule(PageInterface $page): ?array
    {
        if (!Grav::instance()['config']->get('system.pages.publish_dates', true)) {
            return null;
        }
        $header = $page->header();
        $explicit = \is_object($header) ? isset($header->published) : isset($header['published']);
        if ($explicit) {
            return null;
        }
        $start = (int) $page->publishDate();
        $end   = (int) $page->unpublishDate();
        if ($start <= 0 && $end <= 0) {
            return null;
        }
        return [$start > 0 ? $start : null, $end > 0 ? $end : null];
    }

    /**
     * Does the page, or one of its ancestors, carry an access rule (`access:`
     * in its header, read by the login plugin)? Ancestors are checked in
     * every case, whether login's `parent_acl` option is on or not: when in
     * doubt, nothing is exposed.
     */
    /**
     * Is this folder inside the site's pages folder (`page://`, normally
     * user/pages/)? Compared on real paths, so neither `..` nor a symbolic
     * link pointing elsewhere can get around it.
     */
    private static function underPagesFolder(string $path): bool
    {
        static $root = null;
        if ($root === null) {
            $found = Grav::instance()['locator']->findResource('page://', true);
            $root  = \is_string($found) ? (string) realpath($found) : '';
        }
        $real = $path !== '' ? realpath($path) : false;

        return $root !== '' && \is_string($real)
            && ($real === $root || str_starts_with($real, $root . DIRECTORY_SEPARATOR));
    }

    /**
     * The page's own "routable" flag, as Grav sets it: the `routable` header,
     * otherwise false for a modular sub-page. NOT `$page->routable()`, which
     * also requires the page to be published right now: an article scheduled
     * for later would never be indexed in advance.
     */
    /**
     * Does the page have its own file (`item.md`, `item.fr.md`…) in the
     * language the pages were built for? The core builds a page for every
     * folder, file or not, and marks those without one non-routable — a
     * flag reachable() cannot read, since `$page->routable()` also requires
     * the page to be published right now.
     */
    public static function hasFile(PageInterface $page): bool
    {
        return $page->exists();
    }

    private static function reachable(PageInterface $page): bool
    {
        $header = $page->header();
        $flag = \is_object($header) ? ($header->routable ?? null) : ($header['routable'] ?? null);
        if ($flag !== null && $flag !== '') {
            return (bool) $flag;
        }
        return !$page->modularTwig();
    }

    public static function isProtected(PageInterface $page): bool
    {
        for ($p = $page, $guard = 0; $p !== null && $guard < 50; $p = $p->parent(), $guard++) {
            $header = $p->header();
            $access = \is_object($header) ? ($header->access ?? null) : ($header['access'] ?? null);
            if (!empty($access)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Removes an article from the index AND deletes its thumbnails from disk.
     * A page that became restricted or unpublished must not leave behind
     * thumbnails still reachable by their address.
     */
    public function forget(string $route): void
    {
        $this->unlinkThumbs($this->db->thumbPathsForRoute($route));
        $this->db->deleteArticle($route);
    }

    /**
     * Like forget(), for a page AND all its descendants. An admin operation
     * on a parent page (deletion, move, `access:` rule) only emits one event,
     * for that page alone: its articles must follow it.
     *
     * The site root has no "descendants" in terms of routes (the home page's
     * children are not under `/`): only the page itself is handled then,
     * rather than emptying the whole index.
     */
    public function forgetSubtree(string $route): void
    {
        if (trim($route, '/') === '') {
            $this->forget($route);
            return;
        }
        $this->unlinkThumbs($this->db->thumbPathsForRoute($route, true));
        $this->db->deleteSubtree($route);
    }

    /**
     * @param string[] $paths paths relative to the site root
     */
    private function unlinkThumbs(array $paths): void
    {
        $root = defined('GRAV_ROOT') ? GRAV_ROOT : getcwd();
        foreach ($paths as $rel) {
            if (str_starts_with($rel, 'galinf-thumbs/') && !str_contains($rel, '..')) {
                @unlink($root . '/' . $rel);
            }
        }
    }

    /**
     * (Re)indexes a page: reads its image media and replaces its rows.
     *
     * @return int Number of images indexed for this article.
     */
    public function reindexPage(PageInterface $page): int
    {
        $route = $page->route();
        if ($route === null) {
            return 0;
        }

        // Thumbnails the article had before: those the new rows no longer
        // reference (image removed from the page, thumbnail width changed)
        // are deleted right away. A removed image must not stay reachable
        // through its thumbnail until someone runs the orphan purge.
        $before = $this->db->thumbPathsForRoute($route);

        $rows = $this->buildRows($page);
        $this->db->replaceArticle($route, $rows, $this->selectionMissing);

        $kept = [];
        foreach ($rows as $row) {
            if ($row['thumb_path'] !== null) {
                $kept[(string) preg_replace('/\?.*$/', '', $row['thumb_path'])] = true;
            }
        }
        $this->unlinkThumbs(array_filter($before, static fn(string $path): bool => !isset($kept[$path])));

        return \count($rows);
    }

    /**
     * Builds a page's image rows from Grav's media API. Dimensions are read
     * through the medium (getimagesize cached by Grav), never recomputed on
     * the fly on the gallery side.
     *
     * @return array[]
     */
    private function buildRows(PageInterface $page): array
    {
        $route        = $page->route();
        $title        = (string) $page->title();
        $publishedAt  = (int) $page->date();
        $folderSort   = self::folderSortKey($page);
        [$publishAt, $unpublishAt] = self::schedule($page) ?? [null, null];
        $rows         = [];
        $sort         = 0;

        // Media are read through a fresh Media rather than $page->media():
        // the latter goes through a persistent cache that is not invalidated
        // when an image is added through the admin → the live path
        // (onAdminAfterSave) would see a stale list. new Media() scans the
        // folder directly.
        $media  = new Media($page->path());
        $config = Grav::instance()['config'];
        $dir    = $page->path();

        // Comment cache recomputed from the Flex directory (a single index
        // read per article, no object loaded).
        $commentStats = Comments::statsByFile($route);

        // [galinf-article] selection: only the images it names, in its order
        // (null: no selection, every image). The others are skipped before
        // anything is done for them: no row, no thumbnail.
        $selection = self::selection($page);
        $wanted    = $selection === null ? null : array_flip($selection);
        $matched   = [];

        // ->all() (not ->images()) because ->images() drops the formats Grav
        // does not process (gif); filtering on the allow list is done here.
        foreach ($media->all() as $filename => $medium) {
            if ($wanted !== null && !isset($wanted[(string) $filename])) {
                continue; // not in the article's selection
            }
            $ext = strtolower((string) pathinfo((string) $filename, PATHINFO_EXTENSION));
            if (!\in_array($ext, $this->extensions, true)) {
                continue; // not on the allow list (other media, svg, videos…)
            }

            // Grav type: 'image' (resizable) | 'animated' (gif) | 'vector'…
            $animated = ((string) $config->get('media.types.' . $ext . '.type', '') === 'animated');

            // Dimensions: through the medium, otherwise fallback to
            // getimagesize (gif case, whose dimensions Grav does not expose).
            $width  = (int) $medium->get('width');
            $height = (int) $medium->get('height');
            if ($width <= 0 || $height <= 0) {
                $sz = @getimagesize($dir . '/' . $filename);
                if ($sz !== false) {
                    $width  = (int) $sz[0];
                    $height = (int) $sz[1];
                }
            }
            if ($width <= 0 || $height <= 0) {
                continue; // dimensions not found → skipped
            }

            $imagePath = ltrim($route, '/') . '/' . $filename;

            [$commentsCount, $lastCommentAt] = $commentStats[(string) $filename] ?? [0, 0];
            [$hideArticle, $hideGlobal] = $this->hiddenFlags($medium);

            // Animated formats (gif): NO thumbnail (Grav does not resize
            // them) → the feed serves the original (which animates).
            // Others: pre-generated persistent thumbnail.
            $thumbPath = $animated ? null : $this->buildThumb($medium, $imagePath, $width, $height);
            $issue = $animated ? self::NO_ISSUE : $this->thumbIssue;

            $rows[] = $issue + [
                'image_path'      => $imagePath,
                'thumb_path'      => $thumbPath,
                'width'           => $width,
                'height'          => $height,
                'article_title'   => $title,
                'published_at'    => $publishedAt,
                // Selection: its order (gaps where a name is missing do not
                // matter, only the order does).
                'sort_in_article' => $wanted !== null ? $wanted[(string) $filename] : $sort++,
                'animated'        => $animated,
                'folder_sort'     => $folderSort,
                'comments_count'  => $commentsCount,
                'last_comment_at' => $lastCommentAt,
                'hide_article'    => $hideArticle,
                'hide_global'     => $hideGlobal,
                'publish_at'      => $publishAt,
                'unpublish_at'    => $unpublishAt,
            ];
            $matched[(string) $filename] = true;
        }

        $this->selectionMissing = [];
        if ($selection !== null) {
            // Rows inserted in the selection's order: the global gallery
            // breaks ties between images of one article by insertion order.
            usort($rows, static fn(array $a, array $b): int => $a['sort_in_article'] <=> $b['sort_in_article']);
            $this->selectionMissing = array_values(array_filter(
                $selection,
                static fn(string $name): bool => !isset($matched[$name])
            ));
        }

        return $rows;
    }

    /**
     * Names listed in the article's own `[galinf-article]…[/galinf-article]`
     * (or `[galinf src="article"]…[/galinf]`), in order, duplicates removed.
     * null: no such list, or an empty one (every image of the article).
     *
     * Read from the raw content of the page at indexing time, never when a
     * gallery is shown (as the hiding tags). The first list in the page
     * wins. Names are separated by spaces, commas or line breaks; a name
     * with a space goes between double quotes. A name is the file name
     * exactly (case included); a path is reduced to its file name.
     *
     * Markdown images and links count too, as Admin Next's editor writes
     * them when an image is dropped in (`![alt](file.jpg)`, a name with a
     * space between `<…>`, `% # ? < >` percent-encoded): only the target is
     * read, without its query (Grav's media actions, `?cropResize=…`) or
     * fragment, then decoded. Both ways can be mixed in one list.
     *
     * @return string[]|null
     */
    public static function selection(PageInterface $page): ?array
    {
        $raw = (string) $page->rawMarkdown();
        if ($raw === '' || stripos($raw, '[galinf') === false) {
            return null;
        }

        // The list may not hold another galinf tag: an opening tag with no
        // closing one is a gallery without a list, not the start of one.
        $body    = '((?:(?!\[/?galinf).)*?)';
        $content = null;
        $at      = PHP_INT_MAX;
        if (preg_match('~\[galinf-article\b[^\]]*\]' . $body . '\[/galinf-article\]~is', $raw, $m, PREG_OFFSET_CAPTURE)) {
            [$content, $at] = [$m[1][0], $m[0][1]];
        }
        if (preg_match_all('~\[galinf(?=[\s\]])([^\]]*)\]' . $body . '\[/galinf\]~is', $raw, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $m) {
                if ($m[0][1] < $at && preg_match('~\bsrc\s*=\s*(["\']?)(article|self|page)\1(?=[\s/]|$)~i', $m[1][0])) {
                    [$content, $at] = [$m[2][0], $m[0][1]];
                    break;
                }
            }
        }
        if ($content === null) {
            return null;
        }

        // In list order: a Markdown image or link (its target, between <…>
        // or bare, with an optional title), a name between double quotes,
        // or a bare name.
        $pattern = '~!?\[(?:[^\[\]\n]|\[[^\]\n]*\])*\]\(\s*(?:<(?<angle>[^>\n]*)>|(?<url>[^\s()<>]+))'
            . '(?:\s+(?:"[^"\n]*"|\'[^\'\n]*\'|\([^)\n]*\)))?\s*\)'
            . '|"(?<quoted>[^"]*)"|(?<bare>[^\s,"]+)~u';
        preg_match_all($pattern, $content, $tokens, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $names = [];
        foreach ($tokens as $t) {
            $target = $t['angle'] ?? $t['url'];
            if ($target !== null) {
                $name = rawurldecode((string) preg_replace('~[?#].*$~s', '', $target));
            } else {
                $name = $t['quoted'] ?? (string) $t['bare'];
            }
            $name = basename(trim($name));
            if ($name !== '' && $name !== '.' && $name !== '..' && !\in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names ?: null;
    }

    /**
     * Hiding derived from the TAGS of the image's `.meta.yaml` (`tags` key,
     * the one the admin's metadata editor writes with a "Tags" field).
     * Matched on the exact tag value, ignoring case and extra spaces —
     * `nogal` therefore cannot trigger `nogalinf`.
     *
     * No file read here: Grav already loads the sidecar when initializing
     * Media (addMetaFile), and the Indexer precisely builds a fresh Media per
     * article.
     *
     * @return array{0:int, 1:int} [hide from article, hide from global]
     */
    public function hiddenFlags($medium): array
    {
        if ($this->excludeTagArticle === '' && $this->excludeTagGlobal === '') {
            return [0, 0];
        }

        try {
            $meta = (array) $medium->metadata();
        } catch (\Throwable $e) {
            return [0, 0];   // unreadable sidecar: image visible (as before)
        }

        $tags = $meta['tags'] ?? null;
        if (!is_array($tags)) {
            // Also tolerates a manual "tags: a, b" entry (string).
            $tags = is_string($tags) && $tags !== '' ? explode(',', $tags) : [];
        }

        $set = [];
        foreach ($tags as $tag) {
            if (is_scalar($tag)) {
                $set[mb_strtolower(trim((string) $tag))] = true;
            }
        }

        return [
            ($this->excludeTagArticle !== '' && isset($set[$this->excludeTagArticle])) ? 1 : 0,
            ($this->excludeTagGlobal !== '' && isset($set[$this->excludeTagGlobal])) ? 1 : 0,
        ];
    }

    /**
     * "Admin manual order" sort key: the page's real folder path (WITH the
     * numeric prefixes `01.`, `02.`… that the route does not contain), made
     * comparable as TEXT by emulating Grav's NATURAL sort (`by: folder` =
     * SORT_NATURAL, or Collator NUMERIC_COLLATION with intl): EVERY digit
     * sequence of the name is compared by VALUE, whether it is an order
     * prefix (`2.x` before `10.x`) or not (`08` before `019` before `0124`) —
     * it is replaced by its value padded to a fixed width. A text sort on
     * this key thus reproduces the page tree order (depth-first), identical
     * to a blog sorted `by: folder`.
     */
    private static function folderSortKey(PageInterface $page): string
    {
        $pagesDir = (string) Grav::instance()['locator']->findResource('page://', true);
        $path     = (string) $page->path();

        $rel = ($pagesDir !== '' && str_starts_with($path, $pagesDir))
            ? trim(substr($path, \strlen($pagesDir)), '/')
            : trim($path, '/');

        $parts = [];
        foreach (explode('/', $rel) as $seg) {
            if ($seg === '') {
                continue;
            }
            $parts[] = preg_replace_callback(
                '/\d+/',
                static fn(array $m): string => str_pad(ltrim($m[0], '0') ?: '0', 20, '0', STR_PAD_LEFT),
                mb_strtolower($seg)
            );
        }

        return implode('/', $parts);
    }

    /**
     * Places (once) a long-cache .htaccess in galinf-thumbs/: file names are
     * hashes → immutable content for a given name, the browser can keep them
     * a year without revalidating. Without these headers, Apache only sends
     * ETag/Last-Modified and the browser requests the thumbnails again on
     * every visit (costly on a slow connection). Also called at the end of
     * an orphan purge, which puts it back if it is missing.
     */
    public static function ensureThumbsHtaccess(string $root): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        $dir = $root . '/galinf-thumbs';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $file = $dir . '/.htaccess';
        if (is_file($file)) {
            return;
        }

        @file_put_contents($file, <<<'HT'
# galinf thumbnails: hash-based names -> immutable content for a given name.
# Long browser cache, no revalidation.
<IfModule mod_headers.c>
    Header set Cache-Control "public, max-age=31536000, immutable"
</IfModule>
<IfModule mod_expires.c>
    ExpiresActive On
    ExpiresDefault "access plus 1 year"
</IfModule>
HT);
    }

    /**
     * Generates (write-time) the thumbnail and stores it in a PERSISTENT
     * folder of the site (`galinf-thumbs/`, outside Grav's cache) → it
     * survives any cache clear (Grav update, "Clear all"), with no reindex.
     *
     * Stable name = md5(image_path | width), sharded. If the thumbnail
     * already exists AND is not older than the source image, it is reused
     * (fast reindex). Otherwise it is (re)generated through Grav's media
     * pipeline (quality, EXIF orientation) then copied into
     * `galinf-thumbs/`. Returns the path relative to the root (without
     * base_url), or null on failure (the feed then falls back on the full
     * image); $this->thumbIssue then says why (see noThumb).
     *
     * Since Grav 2.2.35, with the GD bundled with PHP, the core refuses an
     * image that does not fit in memory_limit. memory_limit is then raised
     * for the time of this one thumbnail (ImageMemory::raiseFor), and put
     * back right after: the original is not touched.
     */
    private function buildThumb($medium, string $imagePath, int $width, int $height): ?string
    {
        $this->thumbIssue = self::NO_ISSUE;
        $root = defined('GRAV_ROOT') ? GRAV_ROOT : getcwd();

        $ext  = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION)) ?: 'jpg';
        $hash = md5($imagePath . '|' . $this->thumbWidth);
        $relDir   = 'galinf-thumbs/' . substr($hash, 0, 2) . '/' . substr($hash, 2, 2);
        $thumbRel = $relDir . '/' . $hash . '.' . $ext;
        $thumbAbs = $root . '/' . $thumbRel;

        self::ensureThumbsHtaccess($root);

        // Already generated (persistent) → reused, UNLESS the source image
        // has been replaced since (same name, different content: the hash key
        // only depends on the path and the width, so it does not change).
        // Without this date comparison, the gallery would serve the old
        // thumbnail forever with the new dimensions — wrong and distorted
        // image. Grav core fixed the same pitfall in its own derivative cache
        // in 2.0.8 (mtime + size in the key): the regeneration below does
        // get the new image.
        if ($this->thumbMode !== self::THUMBS_FORCE && is_file($thumbAbs)) {
            $srcAbs  = (string) $medium->path();
            $srcTime = ($srcAbs !== '' && is_file($srcAbs)) ? (int) filemtime($srcAbs) : 0;
            if ($srcTime === 0 || (int) filemtime($thumbAbs) >= $srcTime) {
                return self::thumbUrl($thumbRel, $thumbAbs);
            }
        }

        // Index only: nothing is created. A missing (or outdated, hence
        // wrong) thumbnail lets the feed serve the original meanwhile.
        if ($this->thumbMode === self::THUMBS_NONE) {
            return null;
        }

        // Refusal of the core known in advance (beyond max_pixels): memory
        // is not raised for it. The resize is still asked for: the core has
        // the last word. (Too many JPEG scans is only looked for after a
        // failure: counting them reads the whole file.)
        $srcAbs    = (string) $medium->path();
        $maxPixels = (int) Grav::instance()['config']->get('system.images.max_pixels', 25000000);
        $known = ($maxPixels > 0 && $width > 0 && $height > intdiv($maxPixels, $width)) ? 'pixels' : null;

        $memory = null;
        if ($known === null && $srcAbs !== '') {
            $thumbPixels = $width > 0
                ? min($this->thumbWidth, $width) * max(1, (int) round(min($this->thumbWidth, $width) * $height / $width))
                : 0;
            $measure = ImageMemory::measure($srcAbs, $thumbPixels);
            if ($measure !== null) {
                $memory = ImageMemory::raiseFor($measure);
            }
        }

        // Generation through Grav (cached under images/), then persistent
        // copy.
        try {
            $url = $medium->resize($this->thumbWidth)->url();
        } catch (\Throwable $e) {
            $url = '';
        } finally {
            ImageMemory::restore($memory['restore'] ?? null);
        }
        $pos = strpos($url, 'images/');
        if ($pos === false) {
            return $this->noThumb($known, $memory, $srcAbs);
        }
        $cacheAbs = $root . '/' . ltrim(substr($url, $pos), '/');
        if (!is_file($cacheAbs)) {
            return $this->noThumb($known, $memory, $srcAbs);
        }

        $absDir = $root . '/' . $relDir;
        if (!is_dir($absDir) && !@mkdir($absDir, 0775, true) && !is_dir($absDir)) {
            return $this->noThumb(null, null, '');
        }
        if (!@copy($cacheAbs, $thumbAbs)) {
            return $this->noThumb(null, null, '');
        }
        clearstatcache(true, $thumbAbs);
        $this->thumbsCreated++;

        return self::thumbUrl($thumbRel, $thumbAbs);
    }

    /**
     * Notes why no thumbnail was made, in the order the core checks: a
     * refusal known in advance ($known), a JPEG with too many scans, memory
     * that could not be had ($memory, from ImageMemory::raiseFor), or else
     * 'unknown'. Returns null for buildThumb.
     */
    private function noThumb(?string $known, ?array $memory, string $srcAbs): ?string
    {
        $state = $memory['state'] ?? null;
        if ($known === null && $srcAbs !== '' && ImageMemory::tooManyScans($srcAbs)) {
            $known = 'scans';
        }
        if ($known !== null) {
            $this->thumbIssue = ['thumb_issue' => $known] + self::NO_ISSUE;
        } elseif ($state === 'refused' || $state === 'cap') {
            $this->thumbIssue = [
                'thumb_issue' => 'memory_' . $state,
                'thumb_need'  => (int) $memory['need'],
                'thumb_left'  => (int) $memory['left'],
            ];
        } else {
            $this->thumbIssue = ['thumb_issue' => 'unknown'] + self::NO_ISSUE;
        }

        return null;
    }

    /**
     * Thumbnail path suffixed with a version token (`?v=<mtime>`).
     *
     * The file NAME only depends on the path and the width: an image replaced
     * under the same name therefore reuses the same thumbnail — yet
     * `galinf-thumbs/` is served with an "immutable" one-year browser cache
     * (see ensureThumbsHtaccess). Without this token, a visitor who had
     * already seen the old thumbnail would keep it for up to a year after the
     * replacement, without even revalidating. Feed::url() splits off and
     * keeps the query string, and IndexDatabase::allThumbPaths() strips it
     * before comparing with the disk.
     */
    private static function thumbUrl(string $rel, string $abs): string
    {
        $ts = @filemtime($abs);

        return $ts ? $rel . '?v=' . $ts : $rel;
    }
}
