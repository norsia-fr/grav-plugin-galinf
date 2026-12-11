<?php

declare(strict_types=1);

namespace Grav\Plugin;

use Composer\Autoload\ClassLoader;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Common\Plugin;
use Grav\Events\FlexRegisterEvent;
use Grav\Framework\Flex\Interfaces\FlexObjectInterface;
use Grav\Plugin\Galinf\Comments;
use Grav\Plugin\Galinf\DefaultLanguage;
use Grav\Plugin\Galinf\Feed;
use Grav\Plugin\Galinf\FormCaptcha;
use Grav\Plugin\Galinf\IndexDatabase;
use Grav\Plugin\Galinf\Indexer;
use Grav\Plugin\Galinf\Routes;
use RocketTheme\Toolbox\Event\Event;

/**
 * Galinf plugin — media index for the infinite gallery.
 *
 * Hooks into the save lifecycle of Flex pages (Admin2):
 *   - onAdminAfterSave   → (re)indexes the article (deferred to onShutdown)
 *   - onAdminAfterDelete → purges the article from the index (its comments
 *     are kept: see Comments::state)
 *
 * NB: onPageProcessed (read/render) is NOT used: it fires on every visitor
 * page view, not on save. Edits made outside the admin (direct file, CLI)
 * fire no event → covered by `bin/plugin galinf reindex`.
 */
class GalinfPlugin extends Plugin
{
    /**
     * Oldest Grav the plugin runs on (also in blueprints.yaml, for GPM). On an
     * older one — a copy installed without GPM — the plugin stays inert
     * rather than failing on core functions it calls (ImageFile memory
     * measures, 2.2.35; `cascade_unpublish`, 2.2.29).
     */
    public const MIN_GRAV_VERSION = '2.2.35';

    /**
     * Flags for ALL the plugin's JSON responses. JSON_INVALID_UTF8_SUBSTITUTE
     * is vital: without it, a single non-UTF-8 byte (binary EXIF such as
     * MakerNote in a .meta.yaml) makes json_encode return false → silently
     * empty body.
     */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    /** Comment submission refusals: code → fallback English text. */
    private const REFUSALS = [
        'invalid'             => 'Invalid request.',
        'login_required'      => 'You must be logged in to comment.',
        'empty'               => 'The comment is empty.',
        'too_long'            => 'The comment is too long.',
        'name_required'       => 'A nickname is required.',
        'name_too_long'       => 'The nickname is too long (30 characters at most).',
        'name_reserved'       => 'This nickname belongs to a member of the site.',
        'captcha'             => 'Wrong anti-bot answer — please try again.',
        'captcha_expired'     => 'This question has expired — answer the new one.',
        'captcha_failed'      => 'The anti-bot check failed — please try again.',
        'captcha_unavailable' => 'Comments are temporarily unavailable.',
        'unavailable'         => 'Temporarily unavailable — please try again later.',
        'unknown_page'        => 'Unknown page.',
        'unknown_image'       => 'Unknown image.',
        'rate_limited'        => 'Too many comments in a row — try again in a few minutes.',
        'daily_limit'         => 'The site has received all the comments it accepts today — try again tomorrow.',
        'server'              => 'The comment could not be saved on the server.',
    ];

    /**
     * TECHNICAL keys of .meta.yaml files (case-insensitive match), driven by
     * the sidebar's "EXIF data" option. Covers the mapped keys written by
     * Grav (php-exif: camera, aperture, focalLength…) AND the raw
     * exif_read_data tags (Make, ExposureTime, MakerNote…). Editorial keys,
     * even of EXIF origin (title, caption, author, keywords, copyright…),
     * follow the ".meta.yaml info" option.
     */
    private const EXIF_KEYS = [
        // php-exif (Grav's auto_metadata_exif)
        'aperture' => 1, 'camera' => 1, 'colorspace' => 1, 'creationdate' => 1,
        'exposure' => 1, 'filesize' => 1, 'focallength' => 1, 'focaldistance' => 1,
        'horizontalresolution' => 1, 'verticalresolution' => 1, 'iso' => 1,
        'mimetype' => 1, 'orientation' => 1, 'software' => 1, 'gps' => 1,
        // Raw exif_read_data / exiftool tags
        'make' => 1, 'model' => 1, 'exposuretime' => 1, 'fnumber' => 1,
        'exposureprogram' => 1, 'isospeedratings' => 1, 'exifversion' => 1,
        'datetime' => 1, 'datetimeoriginal' => 1, 'datetimedigitized' => 1,
        'componentsconfiguration' => 1, 'compressedbitsperpixel' => 1,
        'shutterspeedvalue' => 1, 'aperturevalue' => 1, 'brightnessvalue' => 1,
        'exposurebiasvalue' => 1, 'maxaperturevalue' => 1, 'subjectdistance' => 1,
        'meteringmode' => 1, 'lightsource' => 1, 'flash' => 1, 'makernote' => 1,
        'usercomment' => 1, 'flashpixversion' => 1, 'exifimagewidth' => 1,
        'exifimagelength' => 1, 'exifimageheight' => 1, 'interoperabilityindex' => 1,
        'filesource' => 1, 'scenetype' => 1, 'customrendered' => 1,
        'exposuremode' => 1, 'whitebalance' => 1, 'digitalzoomratio' => 1,
        'focallengthin35mmfilm' => 1, 'scenecapturetype' => 1, 'gaincontrol' => 1,
        'contrast' => 1, 'saturation' => 1, 'sharpness' => 1,
        'subjectdistancerange' => 1, 'xresolution' => 1, 'yresolution' => 1,
        'resolutionunit' => 1, 'ycbcrpositioning' => 1, 'sectionsfound' => 1,
        'computed' => 1, 'imagedescription' => 1, 'padding' => 1, 'offsetschema' => 1,
        'gpslatitude' => 1, 'gpslatituderef' => 1, 'gpslongitude' => 1,
        'gpslongituderef' => 1, 'gpsaltitude' => 1, 'gpsaltituderef' => 1,
        'gpsversion' => 1, 'gpsversionid' => 1, 'thumbnail' => 1,
    ];

    /** @var array<string,PageInterface> Articles flagged "to reindex" during the request. */
    private array $pendingReindex = [];

    /** @var string[] Routes flagged "to purge". */
    private array $pendingDelete = [];

    /** @var array<string,true> Subtrees to reindex (admin reordering). */
    private array $pendingSubtreeReindex = [];

    /** @var array<string,true> Subtrees to purge, thumbnails included (parent page deleted, moved or restricted). */
    private array $pendingSubtreeDelete = [];

    /** @var array<string,string> Comments to re-route (old route => new one). */
    private array $pendingCommentMove = [];

    /** @var array<string,array{0:string,1:string}> Images whose SQLite counter must be resynced. */
    private array $pendingCommentRecount = [];

    /** Whole index to update (the pages chosen in the settings changed). */
    private bool $pendingScopeReindex = false;

    /**
     * @var array<string,string> Multilingual site: page folders saved,
     * deleted or whose media changed (folder => route the event gave, in the
     * request's language), resolved in the default language after the
     * response (see resolveFolders).
     */
    private array $pendingFolders = [];

    private ?IndexDatabase $db = null;
    private ?Indexer $indexer = null;

    public static function checkRequirements(): bool
    {
        return \defined('GRAV_VERSION') && version_compare(GRAV_VERSION, self::MIN_GRAV_VERSION, '>=');
    }

    public static function getSubscribedEvents(): array
    {
        if (!self::checkRequirements()) {
            return [];
        }

        return [
            'onPluginsInitialized'  => [['autoload', 100000], ['onPluginsInitialized', 0]],
            // Flex directory of comments (one object = one comment), declared
            // in Grav CORE; the flex-objects plugin (shipped with Grav 2) then
            // provides the list + CRUD in Admin Next.
            FlexRegisterEvent::class => [['onRegisterFlex', 0]],
            // Every write/deletion of a comment — ours (public POST) as well
            // as the admin's (moderation) — goes through Flex: the SINGLE
            // point where the SQLite counters are resynced.
            'onFlexObjectAfterSave'   => ['onFlexCommentChanged', 0],
            'onFlexObjectAfterDelete' => ['onFlexCommentChanged', 0],
            // Metadata endpoint (lightbox captions): read through Grav's
            // NATIVE media API (image.jpg.meta.yaml files), on demand, per
            // article — nothing is stored in the index. Intercepted here (and
            // not in onPluginsInitialized like the feed) because it needs the
            // pages.
            'onPagesInitialized'    => ['onPagesInitialized', 0],
            'onAdminAfterSave'      => ['onAdminAfterSave', 0],
            'onAdminAfterDelete'    => ['onAdminAfterDelete', 0],
            // Image added/removed WITHOUT a page save (Admin2 uploads through
            // a dedicated media endpoint) → these events cover the "images
            // added/removed" case of spec §5.
            'onAdminAfterAddMedia'  => ['onAdminMediaChanged', 0],
            'onAdminAfterDelMedia'  => ['onAdminMediaChanged', 0],
            // Editing an image's metadata in the admin (the api plugin's
            // `.meta.yaml` sidecar editor): hiding tags (see
            // Indexer::hiddenFlags) are resolved at INDEXING time, so without
            // this a tag added or removed would have no effect until a manual
            // reindex. The event carries the page for page media; for site
            // media, the handler simply returns.
            'onApiMediaMetadataUpdated' => ['onAdminMediaChanged', 0],
            'onApiMediaMetadataDeleted' => ['onAdminMediaChanged', 0],
            // Moving/renaming a page (Admin Next): neither onAdminAfterSave
            // nor onAdminAfterDelete covers this case → orphans otherwise.
            'onApiPageMoved'        => ['onApiPageMoved', 0],
            // Manual reordering (drag and drop in the admin): Grav renames the
            // folder PREFIXES (01., 02.…) without changing the routes → only
            // folder_sort ("manual order" sort) is affected. The subtree
            // concerned is reindexed, deferred.
            'onApiPagesReordered'   => ['onApiPagesReordered', 0],
            'onApiPagesReorganized' => ['onApiPagesReorganized', 0],
            // The plugin's settings saved in Admin Next: when they change
            // WHICH images are in the gallery, the index follows by itself.
            'onApiConfigUpdated'    => ['onApiConfigUpdated', 0],
            'onShutdown'            => ['onShutdown', 0],
            // Admin: maintenance and stats endpoints (called by the custom
            // fields of the options' Maintenance tab).
            'onApiRegisterRoutes'   => ['onApiRegisterRoutes', 0],
            // [galinf] / [galinf-article] shortcodes: render the gallery in any theme,
            // assets served from the plugin (standalone).
            'onShortcodeHandlers'   => ['onShortcodeHandlers', 0],
            // galinf() / galinf_article() Twig functions (native
            // alternative to the shortcode in a template).
            'onTwigInitialized'     => ['onTwigInitialized', 0],
            // Grav's Markdown export (`<route>.md`, Grav 2.2.38+; never fired
            // before): number of images of the page's galleries in the
            // frontmatter, the script-built galleries being absent from it.
            'onMarkdownOutputFrontmatter' => ['onMarkdownOutputFrontmatter', 0],
        ];
    }

    /**
     * Registers the plugin's PSR-4 autoloader (classes/).
     */
    public function autoload(): ClassLoader
    {
        return require __DIR__ . '/vendor/autoload.php';
    }

    /**
     * Declares the Flex directory of comments (bundled blueprint). Always
     * registered (even with comments disabled): the admin must be able to
     * browse/moderate what exists.
     */
    public function onRegisterFlex(FlexRegisterEvent $event): void
    {
        // NB: the blueprint's folder MUST stay a stream/relative path — the
        // core's resolvePath() prefixes GRAV_ROOT to non-stream paths, so an
        // absolute path would be doubled when reading objects. The storage
        // scan, on the other hand, is relative to the cwd: see the chdir() in
        // onShutdown.
        $event->flex->addDirectoryType(
            Comments::FLEX_TYPE,
            __DIR__ . '/blueprints/flex-objects/galinf-comments.yaml'
        );
    }

    /**
     * A comment was just created/edited/deleted (by the public POST or by
     * moderation in Admin Next): its image is flagged so the SQLite cache
     * (badge, "Commented" sort) gets resynced.
     */
    public function onFlexCommentChanged(Event $event): void
    {
        $object = $event['object'] ?? null;
        if (!$object instanceof FlexObjectInterface || $object->getFlexType() !== Comments::FLEX_TYPE) {
            return;
        }
        $route = (string) $object->getProperty('route');
        $file  = (string) $object->getProperty('file');
        if ($route !== '' && $file !== '') {
            $this->pendingCommentRecount[$route . '|' . $file] = [$route, $file];
        }
        // The article's cached panel content (comments) is out of date.
        $this->forgetMeta($route);
    }

    /**
     * Recomputes the SQLite counters of the flagged images, from the
     * refreshed Flex index (no object loaded). Called in onShutdown (admin)
     * and right before the public POST's response (which ends with exit).
     */
    private function flushCommentRecounts(): void
    {
        if (empty($this->pendingCommentRecount)) {
            return;
        }
        Comments::refresh();
        $db = $this->getDb();
        foreach ($this->pendingCommentRecount as [$route, $file]) {
            [$count, $last] = Comments::statsFor($route, $file);
            $db->updateCommentStats(ltrim($route, '/') . '/' . $file, $count, $last);
        }
        $this->pendingCommentRecount = [];
    }

    public function onPluginsInitialized(): void
    {
        // Choices of the "Included image extensions" field (`data-options@`
        // in blueprints.yaml): Grav only calls the providers declared safe.
        \Grav\Common\Data\Blueprint::addAllowedDynamicCallable('\\Grav\\Plugin\\Galinf\\ImageFormats::options');

        // Public feed: the dedicated route is intercepted as early as
        // possible, outside the API auth stack, for the shortest path
        // (spec §6).
        if ($this->matchesRoute($this->grav['uri'], Routes::get('feed_route'))) {
            $this->serveFeed();
        }
    }

    /**
     * Serves the public endpoints that need the pages: an article's metadata
     * and comments (GET, info panel), posting a comment (POST).
     */
    public function onPagesInitialized(): void
    {
        $uri = $this->grav['uri'];

        // Posting a comment (POST, if comments are visible).
        if (\Grav\Plugin\Galinf\Settings::commentsShown()
            && $this->matchesRoute($uri, Routes::get('comment_route'))
            && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $this->serveCommentAction();
        }

        // Metadata + comments (GET, if the panel is enabled).
        if ($this->config->get('plugins.galinf.show_info_sidebar', true)
            && $this->matchesRoute($uri, Routes::get('meta_route'))) {
            $this->serveMeta();
        }
    }

    /**
     * Markdown export of a page holding a gallery: `gallery: {images: N}` in
     * its frontmatter (see MarkdownExport). Nothing when the page has no
     * gallery, when it shows no image, or if anything fails: the export
     * must never break because of galinf.
     */
    public function onMarkdownOutputFrontmatter(Event $event): void
    {
        $page = $event['page'] ?? null;
        $frontmatter = $event['frontmatter'] ?? null;
        if (!$page instanceof PageInterface || !\is_array($frontmatter) || !IndexDatabase::available()) {
            return;
        }
        try {
            // Processed content (shortcodes run): Grav renders the page
            // right after anyway, from this same cached content.
            $images = \Grav\Plugin\Galinf\MarkdownExport::imageCount((string) $page->content());
        } catch (\Throwable $e) {
            $this->grav['log']->warning('galinf: Markdown export, image count skipped — ' . $e->getMessage());
            return;
        }
        if ($images > 0) {
            $frontmatter['gallery'] = ['images' => $images];
            $event['frontmatter'] = $frontmatter;
        }
    }

    /**
     * Does the request target this route (Grav splits the path from the
     * extension)?
     */
    private function matchesRoute($uri, string $route): bool
    {
        if ($route === '') {
            return false;
        }
        $ext       = (string) pathinfo($route, PATHINFO_EXTENSION);
        $routeOnly = $ext !== '' ? substr($route, 0, -(\strlen($ext) + 1)) : $route;

        return $uri->path() === $routeOnly && (string) $uri->extension() === $ext;
    }

    /**
     * Metadata of ONE article's images, through Grav's native functions
     * (`$medium->metadata()` = content of the image.jpg.meta.yaml sidecar
     * file). Response: { "img.jpg": { key: value, … }, … } — the keys with a
     * non-empty scalar value, in YAML file order (nested structures are
     * ignored), filtered by the ".meta.yaml info" (editorial keys) and "EXIF
     * data" (technical keys, see EXIF_KEYS) options. Scope: indexable pages
     * only.
     */
    private function serveMeta(): void
    {
        if ($this->indexMissing()) {
            $this->unavailable();
        }

        $routeParam = $this->grav['uri']->query('route');
        $route = is_string($routeParam) ? '/' . ltrim($routeParam, '/') : '';

        // Comments visible to visitors (enabled AND panel reachable).
        $enabled  = \Grav\Plugin\Galinf\Settings::commentsShown();
        $moderate = $this->isModerator();
        $showMeta = (bool) $this->config->get('plugins.galinf.sidebar_show_meta', true);
        $showExif = (bool) $this->config->get('plugins.galinf.sidebar_show_exif', false);

        // Hiding tags (internal markers) never to expose: same values as the
        // ones read by the Indexer, normalized the same way.
        $hiddenTags = [];
        foreach ([
            $this->config->get('plugins.galinf.exclude_tag_article', 'nogal'),
            $this->config->get('plugins.galinf.exclude_tag_global', 'nogalinf'),
        ] as $tag) {
            $tag = mb_strtolower(trim((string) $tag));
            if ($tag !== '') {
                $hiddenTags[$tag] = true;
            }
        }

        $meta     = [];
        $comments = [];
        // The index holds routes of the default language (see DefaultLanguage).
        $page = $route !== '/' ? DefaultLanguage::pages()->find($route) : null;

        if ($page instanceof PageInterface && $this->getIndexer()->isServable($page)) {
            // Whether the page may be shown is decided on EVERY request (it
            // is cheap); what it shows — its images' metadata, its approved
            // comments — comes from a cache (see metaContent).
            [$meta, $comments] = $this->metaContent($page, $enabled, $showMeta, $showExif, $hiddenTags);
        }

        $authed = $this->isAuthenticated();
        $who    = (string) $this->config->get('plugins.galinf.comments_who', 'anonymous');
        $canComment = $enabled && (
            $who === 'anonymous'
            || ($who === 'members' && $authed)
            || ($who === 'admins' && $moderate)
        );
        // Daily cap already reached (moderators are not limited): the
        // lightbox says so instead of letting the visitor write a comment
        // that would be refused when sent.
        $dailyMax  = $moderate ? 0 : Comments::dailyMax();
        $dailyFull = $canComment && $dailyMax > 0 && $this->getDb()->commentsToday() >= $dailyMax;
        // Captcha: only for a visitor who is not logged in.
        $needCaptcha = $canComment && !$authed && !$dailyFull;

        $payload = [
            'meta'             => $meta,
            // Metadata shown in the panel at all (options): when it is and
            // an image has none, the panel says so.
            'meta_shown'       => $showMeta || $showExif,
            'comments'         => $comments,
            'comments_enabled' => $enabled,
            'can_comment'      => $canComment,
            'daily_full'       => $dailyFull,
            'need_name'        => (bool) $this->config->get('plugins.galinf.comments_require_name', false),
            'authed'           => $authed,
            'captcha'          => $needCaptcha ? $this->captchaPayload() : null,
            'max_len'          => Comments::maxLength(),
            'counter_always'   => (bool) $this->config->get('plugins.galinf.comments_counter_always', false),
        ];

        header('Content-Type: application/json; charset=utf-8');
        // With comments/session the response depends on the user → no shared
        // cache; otherwise a short public cache.
        header($enabled || $moderate
            ? 'Cache-Control: private, no-store'
            : 'Cache-Control: public, max-age=60');
        echo json_encode($payload, self::JSON_FLAGS);
        exit;
    }

    /** How long the shared part of an article's metadata response is kept (s). */
    private const META_TTL = 600;

    /**
     * The part of the metadata response that is the same for every visitor:
     * the article's image metadata and approved comments. Reading them means
     * scanning the article's folder (images and `.meta.yaml` files) and the
     * comments index, the most expensive public request of the plugin: the
     * result is kept in Grav's cache.
     *
     * Outdated right away by every change made through the admin, the site
     * or the command line (page saved, media added/removed/its metadata
     * edited, comment posted, approved, edited or deleted: see forgetMeta).
     * A change made outside (FTP, git) shows after META_TTL at most. The
     * settings that shape the answer are part of a signature: changing them
     * takes effect at once.
     *
     * Grav's cache is split by host name and between web and command line,
     * so deleting an entry would only reach one of them (an admin reached
     * at another address than the site would not update it). Instead, a
     * "generation" kept in the index database is part of the signature:
     * bumping it outdates every cached answer, wherever it is.
     *
     * @param array<string,true> $hiddenTags
     * @return array{0:array, 1:array} [meta, comments]
     */
    private function metaContent(PageInterface $page, bool $enabled, bool $showMeta, bool $showExif, array $hiddenTags): array
    {
        $route = (string) $page->route();
        $extensions = \Grav\Plugin\Galinf\Settings::extensions();
        $generation = (string) $this->getDb()->getMeta('meta_cache_gen');
        $signature = md5(json_encode([
            $generation,
            (string) $page->path(), $enabled, $showMeta, $showExif, array_keys($hiddenTags), $extensions,
            (string) $this->config->get('plugins.galinf.exclude_tag_article', 'nogal'),
            (string) $this->config->get('plugins.galinf.exclude_tag_global', 'nogalinf'),
        ]));

        $cache = $this->grav['cache'];
        $cached = $cache->fetch(self::metaCacheKey($route));
        if (\is_array($cached) && ($cached['sig'] ?? null) === $signature) {
            return [$cached['meta'], $cached['comments']];
        }

        // Something changed since this process last read the comments (the
        // generation moved): Flex's own cache of the comments is also split
        // by host name and between web and command line, so it may not have
        // seen the change yet → reread from disk, once per generation.
        if ($enabled && $cache->fetch('galinf-meta-flexgen') !== $generation) {
            Comments::refresh();
            $cache->save('galinf-meta-flexgen', $generation, self::META_TTL);
        }

        $meta = [];
        $comments = [];
        // Fresh Media (same reason as in the Indexer: the page's media
        // cache can be stale after an image is added). No need to read the
        // media if both kinds of info are hidden.
        $items = [];
        if ($showMeta || $showExif) {
            try {
                $media = new \Grav\Common\Page\Media($page->path());
                $items = $media->all();
            } catch (\Throwable $e) {
                // An unreadable .meta.yaml (raw non-UTF-8 bytes…) must not
                // kill the endpoint: answer without meta rather than a 500.
                $this->grav['log']->warning('galinf: unreadable metadata for ' . $route . ' — ' . $e->getMessage());
            }
        }
        foreach ($items as $filename => $medium) {
            // Only what the gallery can show: neither the folder's other
            // files (pdf, video…), nor an image hidden by tag in BOTH
            // galleries.
            if (!\in_array(strtolower((string) pathinfo((string) $filename, PATHINFO_EXTENSION)), $extensions, true)) {
                continue;
            }
            if ($this->getIndexer()->hiddenFlags($medium) === [1, 1]) {
                continue;
            }
            try {
                $m = (array) $medium->metadata();
            } catch (\Throwable $e) {
                $this->grav['log']->warning('galinf: unreadable meta.yaml (' . $filename . ') — ' . $e->getMessage());
                continue;
            }
            $entry = [];
            foreach ($m as $k => $v) {
                $key = (string) $k;
                $isExif = isset(self::EXIF_KEYS[strtolower($key)]);
                if ($isExif ? !$showExif : !$showMeta) {
                    continue;
                }
                // Hiding tags are INTERNAL markers
                // (Indexer::hiddenFlags): they drive the gallery, they have
                // no business in front of the visitor. They are stripped
                // from the `tags` key, the only one the Indexer reads.
                $strip = ($key === 'tags') ? $hiddenTags : [];
                if (is_scalar($v)) {
                    $v = trim((string) $v);
                    if ($strip !== [] && $v !== '') {
                        // Tolerates "tags: a, nogal" typed by hand.
                        $v = implode(', ', array_filter(
                            array_map('trim', explode(',', $v)),
                            static fn(string $p): bool => $p !== '' && !isset($strip[mb_strtolower($p)])
                        ));
                    }
                    if ($v !== '') {
                        $entry[$key] = $v;
                    }
                    continue;
                }
                // List (e.g. `prompts:` in YAML): kept as an array of
                // lines, rendered over several lines in the sidebar.
                // Non-scalar items (nested list, map) are ignored —
                // structure not meant for display.
                if (is_array($v)) {
                    $lines = [];
                    foreach ($v as $item) {
                        if (!is_scalar($item)) {
                            continue;
                        }
                        $item = trim((string) $item);
                        if ($item === '' || isset($strip[mb_strtolower($item)])) {
                            continue;
                        }
                        $lines[] = $item;
                    }
                    if ($lines !== []) {
                        $entry[$key] = $lines;
                    }
                }
            }
            if ($entry !== []) {
                $meta[(string) $filename] = $entry;
            }
        }

        // Comments: from the Flex directory (approved ones only —
        // moderation happens in Admin Next, no longer on the front end).
        if ($enabled) {
            $comments = Comments::forRoute($route, true);
        }

        $cache->save(self::metaCacheKey($route), ['sig' => $signature, 'meta' => $meta, 'comments' => $comments], self::META_TTL);

        return [$meta, $comments];
    }

    private static function metaCacheKey(string $route): string
    {
        return 'galinf-meta-' . md5($route);
    }

    /** @var bool the generation was already bumped during this request */
    private bool $metaForgotten = false;

    /**
     * Outdates the cached metadata responses (see metaContent). Every
     * article at once: such changes are rare next to the reads, and the
     * next visitor of each article rebuilds its entry.
     */
    private function forgetMeta(?string $route): void
    {
        if ($route === null || $route === '' || $this->metaForgotten) {
            return;
        }
        try {
            $this->getDb()->setMeta('meta_cache_gen', bin2hex(random_bytes(6)));
            $this->metaForgotten = true;
        } catch (\Throwable $e) {
            // at worst, the cached answers expire on their own
            $this->grav['log']->warning('galinf: could not outdate the metadata cache — ' . $e->getMessage());
        }
    }

    /**
     * POST /gallery-comment.json — adds a comment (public depending on the
     * options). Moderation (approval/deletion) happens in Admin Next through
     * the Flex directory — no admin action on the front end any more.
     * Light anti-CSRF: the custom X-Galinf header forces a CORS preflight on
     * any cross-origin attempt (refused by default).
     */
    private function serveCommentAction(): void
    {
        if ($this->indexMissing()) {
            $this->unavailable();
        }
        if (($_SERVER['HTTP_X_GALINF'] ?? '') !== '1') {
            $this->refuse('invalid', 400);
        }
        // Second barrier: if the browser declares the request's origin (it
        // does for every POST), it must be this site. Behind a proxy, the
        // public host may only appear in X-Forwarded-Host: accepting it is
        // safe here, since a third-party page cannot make its victim's
        // browser send that header.
        if (!$this->sameOrigin()) {
            $this->refuse('invalid', 403);
        }

        $body = json_decode((string) file_get_contents('php://input'), true);
        if (!\is_array($body)) {
            $this->refuse('invalid', 400);
        }

        // ORDER OF CHECKS: from cheapest to most expensive. Nothing touching
        // the pages or the disk (page lookup, reading its media folder) is
        // done before the captcha is validated: a burst of invalid requests
        // costs the server almost nothing.

        // Honeypot: hidden field filled in = bot → answer "success" without
        // saving anything (the bot thinks it succeeded and moves on).
        if (trim(self::str($body['website'] ?? '')) !== '') {
            $this->jsonOut(['ok' => true, 'pending' => false]);
        }

        $moderate = $this->isModerator();
        $authed   = $this->isAuthenticated();
        $who    = (string) $this->config->get('plugins.galinf.comments_who', 'anonymous');
        $can = $who === 'anonymous' || ($who === 'members' && $authed) || ($who === 'admins' && $moderate);
        if (!$can) {
            $this->refuse('login_required', 403);
        }

        // Text and nickname BEFORE the captcha: fixing an empty field must
        // not cost the visitor their token.
        $text = Comments::cleanText(self::str($body['text'] ?? ''));
        if ($text === '') {
            $this->refuse('empty', 400);
        }
        if (mb_strlen($text) > Comments::maxLength()) {
            $this->refuse('too_long', 400);
        }

        // Nickname: the account's for logged-in users; otherwise a free field
        // (required depending on the option).
        $account = '';
        if ($authed) {
            $user = $this->grav['user'];
            $name = (string) ($user->fullname ?: $user->username);
            $account = (string) $user->username;
        } else {
            $name = Comments::cleanName(self::str($body['name'] ?? ''));
            if ($name === '' && $this->config->get('plugins.galinf.comments_require_name', false)) {
                $this->refuse('name_required', 400);
            }
            if (mb_strlen($name) > Comments::MAX_VISITOR_NAME) {
                $this->refuse('name_too_long', 400);
            }
            // A visitor cannot sign with the name of an account of the site.
            if ($name !== '' && Comments::isReservedName($name)) {
                $this->refuse('name_reserved', 400);
            }
        }

        // Daily cap for the whole site (option), before any costly step.
        // Moderators are neither limited nor counted. This is only a quick
        // early refusal: the place is really taken (atomically) right before
        // saving, see reserveCommentToday below.
        $dailyMax = $moderate ? 0 : Comments::dailyMax();
        if ($dailyMax > 0 && $this->guarded(fn() => $this->getDb()->commentsToday(), $authed) >= $dailyMax) {
            $this->refuse('daily_limit', 429);
        }

        // Per-IP safeguard (hashed — no plain IP stored).
        // Address provided by Grav: behind a proxy or a CDN, it follows the
        // site's `system.http_x_forwarded` setting (proxy headers read only
        // if enabled there); without that setting, it is the address seen by
        // the server, as before. Reading those headers ourselves would let
        // anyone change address on every submission.
        $ipHash = hash('sha256', \Grav\Common\Uri::ip() . $this->captchaSalt());
        $rateCounted = false;

        // Captcha (visitors who are not logged in, unless set to none). The
        // token is consumed by the check, whatever the outcome: with the sum
        // question, every refusal from here on therefore returns a NEW
        // question ($retry), which the form shows instead of the old one;
        // the widgets (Cap, Turnstile, reCAPTCHA) get a new token in the
        // browser after each attempt.
        $retry = [];
        $provider = FormCaptcha::provider();
        if (!$authed && $provider !== 'none') {
            if ($provider === 'galinf') {
                $refusal = $this->guarded(
                    fn() => $this->captchaVerify(self::str($body['captcha'] ?? ''), self::str($body['token'] ?? '')),
                    $authed
                );
                $retry = ['captcha' => $this->captchaChallenge()];
                if ($refusal !== null) {
                    $this->refuse($refusal, 400, $retry);
                }
            } else {
                $issue = FormCaptcha::issue();
                if ($issue !== null) {
                    $this->grav['log']->error("galinf: comment captcha '{$provider}' unavailable ({$issue})");
                    $this->refuse('captcha_unavailable', 503);
                }
                // Turnstile and reCAPTCHA are checked over the network: the
                // attempt counts against the per-IP limit BEFORE that call, so
                // a flood of fake tokens cannot keep the server busy with
                // remote checks.
                if ($provider !== 'cap') {
                    if (!$this->guarded(fn() => $this->getDb()->rateLimitAllow($ipHash), $authed)) {
                        $this->refuse('rate_limited', 429);
                    }
                    $rateCounted = true;
                }
                if (!FormCaptcha::verify($provider, self::str($body['captcha'] ?? ''))) {
                    $this->refuse('captcha_failed', 400);
                }
            }
        }

        $route = '/' . ltrim(self::str($body['route'] ?? ''), '/');
        $file  = basename(self::str($body['file'] ?? ''));   // never a path

        // The index holds routes of the default language (see DefaultLanguage).
        $page = $route !== '/' ? DefaultLanguage::pages()->find($route) : null;
        if (!$page instanceof PageInterface || !$this->getIndexer()->isServable($page)) {
            $this->refuse('unknown_page', 404, $retry);
        }

        // The file must be an image medium of the page (allow list).
        $extensions = \Grav\Plugin\Galinf\Settings::extensions();
        $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
        $media = new \Grav\Common\Page\Media($page->path());
        if ($file === '' || !\in_array($ext, $extensions, true)
            || !\array_key_exists($file, $media->all())) {
            $this->refuse('unknown_image', 404, $retry);
        }

        if (!$rateCounted && !$this->guarded(fn() => $this->getDb()->rateLimitAllow($ipHash), $authed)) {
            $this->refuse('rate_limited', 429, $retry);
        }

        $approved = !$this->config->get('plugins.galinf.comments_moderation', false) || $moderate;

        // Takes one of today's places, last step before saving: requests
        // arriving at the same moment cannot all take the last one.
        $reserved = false;
        if ($dailyMax > 0) {
            if (!$this->guarded(fn() => $this->getDb()->reserveCommentToday($dailyMax), $authed)) {
                $this->refuse('daily_limit', 429, $retry);
            }
            $reserved = true;
        }

        $added = false;
        try {
            // Writes into the Flex directory; the onFlexObjectAfterSave event
            // flags the image, and the flush below resyncs the SQLite counter
            // BEFORE the response (jsonOut ends with exit, onShutdown would not
            // run).
            Comments::add((string) $page->route(), $file, $name, $text, $approved, $account);
            $added = true;
            if (!$moderate && !$reserved) {
                $this->getDb()->countCommentToday();   // "unlimited per day": counted all the same
            }
            $this->flushCommentRecounts();
        } catch (\Throwable $e) {
            $this->grav['log']->error('galinf: could not add comment — ' . $e->getMessage());
            if ($reserved && !$added) {
                try {
                    $this->getDb()->releaseCommentToday();   // the place was not used
                } catch (\Throwable $ignored) {
                }
            }
            $this->refuse('server', 500, $retry);
        }

        $this->jsonOut(['ok' => true, 'pending' => !$approved]);
    }

    /* ---- comment helpers ---- */

    /**
     * A request value as a string: text and numbers as they are, anything
     * else (array, object, null — `?sort[]=a`, `{"text": ["a"]}`) as ''. A
     * plain (string) cast on an array raises a warning, which Grav turns
     * into a 500.
     */
    private static function str($value): string
    {
        return \is_string($value) || \is_int($value) || \is_float($value) ? (string) $value : '';
    }

    private function isAuthenticated(): bool
    {
        $user = $this->grav['user'] ?? null;
        return $user && !empty($user->authenticated) && !empty($user->authorized);
    }

    /**
     * A user logged in ON THE SITE (Admin Next's login does not open a site
     * session) who may moderate: Grav 2 administrator (`api.super`), allowed
     * to edit gallery comments, or Grav 1.7 super administrator (migrated
     * accounts). `admin.login`, the old admin's mere right of entry, is NOT
     * enough: every migrated account holds it, limited editors included.
     */
    private function isModerator(): bool
    {
        $user = $this->grav['user'] ?? null;
        return $user && !empty($user->authenticated) && !empty($user->authorized)
            && ($user->authorize('api.super') || $user->authorize('admin.galinf-comments.update')
                || $user->authorize('admin.super'));
    }

    /**
     * Runs a check that reads or writes the SQLite index. A failure there
     * (database locked for more than its 5 s timeout, disk full…) must not
     * end in an HTML error page: the visitor gets a regular refusal, and a
     * new question since theirs may have been consumed.
     *
     * @return mixed what $check returns
     */
    private function guarded(callable $check, bool $authed)
    {
        try {
            return $check();
        } catch (\Throwable $e) {
            $this->grav['log']->error('galinf: comment check failed — ' . $e->getMessage());
            $retry = !$authed && FormCaptcha::provider() === 'galinf' ? ['captcha' => $this->captchaChallenge()] : [];
            $this->refuse('server', 503, $retry);
        }
    }

    /**
     * Does the Origin header, if present, designate this site? Absent
     * (non-browser client) → accepted: the X-Galinf header is still required.
     *
     * The PORT is deliberately not compared (decision of 11/22/2026, audit
     * 2.0.2 point A6): behind a reverse proxy the browser sends
     * `https://site` (port implied) while PHP may see `site:8080` or an
     * X-Forwarded-Host without a port, and a strict comparison would refuse
     * legitimate comments. This is safe as long as the first barrier holds:
     * a page on another port is another origin, so the X-Galinf header
     * forces a CORS preflight, and this route answers none (OPTIONS → 404,
     * no Access-Control-* header). Tighten this (host AND port, default
     * port from the scheme, X-Forwarded-Proto/Port) if this route ever
     * answers preflights or stops requiring X-Galinf: cookies are not
     * isolated by port, so a page on `site:8080` could otherwise make a
     * logged-in visitor post a comment in their name, with no captcha.
     */
    private function sameOrigin(): bool
    {
        $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
        if ($origin === '') {
            return true;
        }
        $host = parse_url($origin, PHP_URL_HOST);
        if (!\is_string($host) || $host === '') {
            return false;   // "null" or unreadable value
        }
        $port = parse_url($origin, PHP_URL_PORT);
        $candidates = [strtolower($host), strtolower($host . ($port ? ':' . $port : ''))];

        foreach (['HTTP_HOST', 'HTTP_X_FORWARDED_HOST'] as $key) {
            foreach (explode(',', (string) ($_SERVER[$key] ?? '')) as $own) {
                $own = strtolower(trim($own));
                if ($own !== '' && (\in_array($own, $candidates, true) || explode(':', $own)[0] === $candidates[0])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Secret key of the captcha and of the IP address fingerprint.
     *
     * Grav 2 no longer keeps its secret in the configuration (`security.salt`
     * is always empty there since v2.0, GHSA-3f29-pqwf-v4j4): it lives in
     * `user/config/security-private.php`, read by `Security::getNonceKey()`.
     * A plugin-specific key is DERIVED from it (HMAC) rather than reusing
     * Grav's secret as is.
     *
     * The old code read `security.salt` and, for lack of a value, fell back on
     * md5(installation path): a guessable key, which made it possible to forge
     * valid captcha tokens without solving the question.
     */
    private function captchaSalt(): string
    {
        static $key = null;
        if ($key === null) {
            $key = hash_hmac('sha256', 'galinf-captcha', \Grav\Common\Security::getNonceKey());
        }
        return $key;
    }

    /**
     * Captcha part of the meta payload, for the provider chosen in the
     * options; 'unavailable' when it cannot work (the form is then replaced
     * by a notice); null with no check at all.
     */
    private function captchaPayload(): ?array
    {
        $provider = FormCaptcha::provider();
        if ($provider === 'none') {
            return null;
        }
        if ($provider === 'galinf') {
            return $this->captchaChallenge();
        }
        return FormCaptcha::issue() === null ? FormCaptcha::client($provider) : ['provider' => 'unavailable'];
    }

    /**
     * Arithmetic question + signed token, valid for 15 minutes and ONCE only
     * (the server only remembers the tokens already presented, see
     * captchaVerify).
     *
     * Token = `exp.nonce.mac.sig`:
     *  - nonce: random, so that two visitors never share a token (with only
     *    the sum and the expiry second, there were 27 possible tokens per
     *    second, the same for everyone: a token could be taken by someone
     *    else, or burnt in advance by a bot);
     *  - mac: proves the token comes from this server, WITHOUT knowing the
     *    answer — checked before anything is written;
     *  - sig: binds the expected answer to the token.
     */
    private function captchaChallenge(): array
    {
        $a = random_int(2, 15);
        $b = random_int(2, 15);
        $exp = time() + 900;   // valid for 15 min
        $nonce = bin2hex(random_bytes(8));
        $key = $this->captchaSalt();
        $mac = hash_hmac('sha256', 'token|' . $exp . '|' . $nonce, $key);
        $sig = hash_hmac('sha256', 'answer|' . ($a + $b) . '|' . $exp . '|' . $nonce, $key);

        // a and b: the browser words the question in the visitor's language;
        // q = English version for a client without translations.
        return [
            'provider' => 'galinf', 'a' => $a, 'b' => $b, 'q' => "What is {$a} + {$b}?",
            'token' => $exp . '.' . $nonce . '.' . $mac . '.' . $sig,
        ];
    }

    /**
     * @return string|null refusal code (see refuse()); null = passed
     */
    private function captchaVerify(string $answer, string $token): ?string
    {
        $wrong = 'captcha';
        $answer = trim($answer);
        $parts = \strlen($token) <= 200 ? explode('.', $token) : [];
        if (\count($parts) === 2) {
            // Token issued before 2.1.0 (no nonce): the form simply gets a
            // new question.
            return 'captcha_expired';
        }
        if ($answer === '' || !preg_match('/^\d{1,4}$/', $answer) || \count($parts) !== 4) {
            return $wrong;
        }
        [$exp, $nonce, $mac, $sig] = $parts;
        if (!ctype_digit($exp) || !preg_match('/^[0-9a-f]{16}$/', $nonce)
            || !preg_match('/^[0-9a-f]{64}$/', $mac) || !preg_match('/^[0-9a-f]{64}$/', $sig)) {
            return $wrong;
        }
        $key = $this->captchaSalt();
        // Authentic token? Checked BEFORE anything is written: a made-up
        // token costs no write in the database.
        if (!hash_equals(hash_hmac('sha256', 'token|' . $exp . '|' . $nonce, $key), $mac)) {
            return $wrong;
        }
        $exp = (int) $exp;
        $now = time();
        if ($exp < $now) {
            // Question left on screen for more than 15 minutes (the info panel
            // keeps it in memory for the whole visit): not the visitor's
            // mistake, so tell them.
            return 'captcha_expired';
        }
        if ($exp > $now + 900) {
            return $wrong;   // cannot happen with an authentic token
        }
        if ($exp - $now > 897) {
            return $wrong;   // time trap: submitted less than ~3 s after issue
        }
        // Single use, consumed BEFORE comparing the answer: a token already
        // presented is refused (no replay of a solved captcha), and a wrong
        // answer burns it too (impossible to try the 27 possible sums one by
        // one with the same token).
        if (!$this->getDb()->captchaConsume($nonce, $exp)) {
            return $wrong;
        }
        return hash_equals(hash_hmac('sha256', 'answer|' . ((int) $answer) . '|' . $exp . '|' . $nonce, $key), $sig)
            ? null
            : $wrong;
    }

    /**
     * The index cannot be opened: PHP has no SQLite3 (an extension a system
     * update can remove). Said in grav.log once an hour, without a stack
     * trace, instead of a crash on every request of every open gallery.
     */
    private function indexMissing(): bool
    {
        if (IndexDatabase::available()) {
            return false;
        }
        try {
            $flag = (string) $this->grav['locator']->findResource('cache://', true, true) . '/galinf-no-sqlite3';
            $last = @filemtime($flag);
            if ($last === false || time() - $last >= 3600) {
                @touch($flag);
                $this->grav['log']->critical(IndexDatabase::MISSING_EXTENSION);
            }
        } catch (\Throwable $e) {
            // nothing to log with: the 503 below still answers
        }
        return true;
    }

    /**
     * 503 for the public endpoints while the index cannot be opened. The
     * gallery shows "temporarily unavailable" and asks again every 5
     * minutes (Retry-After), the comment form shows the same words
     * (FRONT.ERR_UNAVAILABLE).
     */
    private function unavailable(): void
    {
        header('Retry-After: 300');
        $this->refuse('unavailable', 503);
    }

    /**
     * Refuses a comment submission. The browser shows the text of `code` in
     * the visitor's language (FRONT.ERR_<CODE> key); `error` is only the
     * English version, for a client without translations.
     */
    private function refuse(string $code, int $status, array $extra = []): void
    {
        $this->jsonOut(['ok' => false, 'code' => $code, 'error' => self::REFUSALS[$code] ?? 'Request refused.'] + $extra, $status);
    }

    private function jsonOut(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo json_encode($payload, self::JSON_FLAGS);
        exit;
    }

    /**
     * Registers the [galinf] / [galinf-article] shortcodes (if shortcode-core
     * is active).
     */
    public function onShortcodeHandlers(): void
    {
        $this->grav['shortcode']->registerAllShortcodes(__DIR__ . '/classes/shortcodes');
    }

    /**
     * Twig functions to insert the gallery in a template, without a
     * shortcode:
     *   {{ galinf() }}                  global gallery
     *   {{ galinf('/blog/my-page') }}   media of a given page
     *   {{ galinf({sort: 'asc'}) }}     global, initial order imposed
     *   {{ galinf_article() }}          media of the current page
     */
    public function onTwigInitialized(): void
    {
        $twig = $this->grav['twig']->twig();

        $twig->addFunction(new \Twig\TwigFunction('galinf', static function ($arg = null): string {
            if (is_array($arg)) {
                $opts = $arg;                       // {src: …, sort: …}
            } elseif (is_string($arg) && $arg !== '') {
                $opts = ['src' => $arg];            // shortcut: a route/keyword
            } else {
                $opts = [];
            }
            return \Grav\Plugin\Galinf\GalleryRenderer::render($opts);
        }, ['is_safe' => ['html']]));

        $twig->addFunction(new \Twig\TwigFunction('galinf_article', static function (): string {
            return \Grav\Plugin\Galinf\GalleryRenderer::render(['src' => 'article']);
        }, ['is_safe' => ['html']]));
    }

    /**
     * Registers the admin endpoints (they reuse ReindexService).
     */
    public function onApiRegisterRoutes(Event $event): void
    {
        $routes = $event['routes'];
        $controller = \Grav\Plugin\Galinf\Api\GalinfApiController::class;
        // Maintenance block: batched reindexing (progress) and purge.
        $routes->post('/galinf/reindex-batch', [$controller, 'reindexBatch']);
        $routes->post('/galinf/purge-thumbs', [$controller, 'purgeThumbs']);
        $routes->post('/galinf/remove-data', [$controller, 'removeData']);
        // Orphan comments (page or image gone).
        $routes->post('/galinf/purge-orphan-comments', [$controller, 'purgeOrphanComments']);
        $routes->get('/galinf/stats', [$controller, 'stats']);
        // What the server can do with each image format (note under the
        // "Included image extensions" setting).
        $routes->get('/galinf/formats', [$controller, 'formats']);
        // New precomputed shuffle for the "random" order.
        $routes->post('/galinf/shuffle', [$controller, 'shuffle']);
        // Images too large for Grav to resize (> max_pixels).
        $routes->get('/galinf/missing-thumbs', [$controller, 'missingThumbs']);
        $routes->post('/galinf/shrink', [$controller, 'shrink']);
        // Image preview for a comment's edit form.
        $routes->get('/galinf/comment-preview/{key}', [$controller, 'commentPreview']);
        // "Info" tab: figures (read only), and SQLite's integrity check on
        // request.
        $routes->get('/galinf/info', [$controller, 'info']);
        $routes->get('/galinf/integrity', [$controller, 'integrity']);
    }

    /**
     * Builds and emits the feed JSON, then ends the request.
     */
    private function serveFeed(): void
    {
        if ($this->indexMissing()) {
            $this->unavailable();
        }

        $uri    = $this->grav['uri'];
        $config = $this->config;

        $sort   = self::str($uri->query('sort')) ?: (string) $config->get('plugins.galinf.default_sort', 'desc');
        // Sort criterion: date | folder. Admin setting, overridable per
        // request (the JS sends back the one set by the renderer).
        $field  = self::str($uri->query('field')) ?: (string) $config->get('plugins.galinf.sort_field', 'date');
        $cursor = self::str($uri->query('cursor')) ?: null;
        $limit  = (int) (self::str($uri->query('limit')) ?: \Grav\Plugin\Galinf\Settings::int('batch_size'));
        // Ceiling of a batch, itself bounded: a value written by hand cannot
        // make one request read the whole index.
        $max    = max(10, min(500, (int) $config->get('plugins.galinf.max_batch_size', 200)));

        // Seed (random sort): positive integer provided by the client,
        // otherwise null → Feed generates one and returns it so the client
        // can replay it.
        $seedParam = $uri->query('seed');
        $seed = (is_string($seedParam) && ctype_digit($seedParam)) ? (int) $seedParam : null;

        // route: if provided, the images of THAT article are served (article
        // page).
        $routeParam = $uri->query('route');
        $route = (is_string($routeParam) && $routeParam !== '') ? $routeParam : null;

        // start: position of the first image (global gallery, first batch;
        // bounded by the total in Feed).
        $startParam = $uri->query('start');
        $start = (is_string($startParam) && ctype_digit($startParam) && \strlen($startParam) <= 9) ? max(1, (int) $startParam) : 1;

        $randomMode = (string) $config->get('plugins.galinf.random_mode', 'shared');
        $feed = new Feed($this->getDb(), (string) $this->grav['base_url'], $max, $randomMode,
            \Grav\Plugin\Galinf\Settings::commentsShown());
        $payload = $feed->build($sort, $cursor, $limit, $seed, $route, $field, $start);

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: public, max-age=0');
        echo json_encode($payload, self::JSON_FLAGS);

        $this->autoReshuffle($randomMode);
        $this->autoReindex();
        exit;
    }

    /**
     * Automatic index update (`auto_reindex` option: never | hourly |
     * daily), for sites changed outside the admin (FTP, git): pages made
     * private or unpublished by hand, images added or removed, hiding tags
     * typed in a `.meta.yaml`. Done by the first feed request once the delay
     * has passed, AFTER its response; only one request claims it. Missing
     * thumbnails are created along the way.
     */
    private function autoReindex(): void
    {
        $every = ['hourly' => 3600, 'daily' => 86400][(string) $this->config->get('plugins.galinf.auto_reindex', 'never')] ?? 0;
        if ($every === 0) {
            return;
        }
        try {
            $last = (int) $this->getDb()->getMeta('auto_indexed_at');
            if (time() - $last < $every || !$this->getDb()->claimPeriodic('auto_indexed_at', $every)) {
                return;
            }
            $this->finishResponse();
            $this->reindexInBackground(Indexer::THUMBS_MISSING, 'automatic');
        } catch (\Throwable $e) {
            $this->grav['log']->warning('galinf: automatic reindex failed — ' . $e->getMessage());
        }
    }

    /**
     * Sends the response now and frees the visitor (PHP-FPM), before slow
     * work. Grav keeps its own output buffers open: they are flushed first,
     * otherwise the response would only leave once the work is done.
     */
    private function finishResponse(): void
    {
        static $done = false;
        // The visitor may be gone by now: PHP must not stop the work below
        // when it notices (it would, at the first output after the
        // response — a second call to this method, for instance).
        ignore_user_abort(true);
        if ($done) {
            return;
        }
        $done = true;
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        flush();
        if (\function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
    }

    /**
     * Whole index updated after the response (automatic reindex, settings
     * changed). The cached panel content is outdated as well.
     */
    private function reindexInBackground(string $thumbs, string $why): void
    {
        @set_time_limit(0);
        if (\defined('GRAV_ROOT')) {
            @chdir(GRAV_ROOT);
        }
        $result = \Grav\Plugin\Galinf\ReindexService::run(false, null, $thumbs);
        $this->metaForgotten = false;
        $this->forgetMeta('/');
        $this->grav['log']->info(sprintf(
            'galinf: index updated (%s): %d article(s), %d image(s), %d removed',
            $why, $result['articles'], $result['images'], $result['pruned']
        ));
    }

    /**
     * Settings of the plugin saved in Admin Next. When the options that
     * decide WHICH images are in the gallery changed (templates, source
     * pages, formats, hiding tags), the whole index is updated after the
     * response, without creating thumbnails: articles that left the scope
     * leave the gallery (thumbnails included), those that entered it show
     * their originals until "Create missing thumbnails" runs.
     */
    public function onApiConfigUpdated(Event $event): void
    {
        if (($event['scope'] ?? '') !== 'plugins/galinf' || !\is_array($event['data'] ?? null)) {
            return;
        }
        $data = $event['data'];
        // The values just saved, for the rest of this request (the reindex
        // below reads them).
        $this->config->set('plugins.galinf', array_replace((array) $this->config->get('plugins.galinf', []), $data));

        $signature = self::scopeSignature($data);
        try {
            if ($this->getDb()->getMeta('scope_sig') !== $signature) {
                $this->getDb()->setMeta('scope_sig', $signature);
                $this->pendingScopeReindex = true;
            }
        } catch (\Throwable $e) {
            $this->grav['log']->warning('galinf: could not compare the settings — ' . $e->getMessage());
        }
    }

    /**
     * Fingerprint of the options that decide which images are indexed.
     */
    private static function scopeSignature(array $c): string
    {
        $list = static function ($v): array {
            $v = array_map(static fn($x) => strtolower(trim((string) $x)), array_filter((array) $v, 'is_scalar'));
            $v = array_values(array_unique(array_filter($v, static fn($x) => $x !== '')));
            sort($v);
            return $v;
        };

        return md5(json_encode([
            $list($c['templates'] ?? []), $list($c['roots'] ?? []), $list($c['extensions'] ?? []),
            strtolower(trim((string) ($c['exclude_tag_article'] ?? 'nogal'))),
            strtolower(trim((string) ($c['exclude_tag_global'] ?? 'nogalinf'))),
        ]));
    }

    /**
     * Automatic reshuffle of the precomputed random order (`random_reshuffle`
     * option: never | daily | weekly), done by the first feed request once
     * the delay has passed — AFTER its response is sent to the visitor.
     * Only one request claims it (IndexDatabase::claimReshuffle).
     */
    private function autoReshuffle(string $randomMode): void
    {
        $every = ['daily' => 86400, 'weekly' => 604800][(string) $this->config->get('plugins.galinf.random_reshuffle', 'daily')] ?? 0;
        if ($randomMode !== 'shared' || $every === 0) {
            return;
        }
        try {
            // A plain read first: the write (claim) only happens once a day
            // or a week, not on every batch.
            $last = (int) $this->getDb()->getMeta('shuffled_at');
            if (time() - $last < $every || !$this->getDb()->claimReshuffle($every)) {
                return;
            }
            $this->finishResponse();   // the visitor already has the batch
            $this->getDb()->reshuffle();
        } catch (\Throwable $e) {
            $this->grav['log']->warning('galinf: automatic reshuffle failed — ' . $e->getMessage());
        }
    }

    /**
     * A page saved through Admin2: the article is flagged, not indexed right
     * away (heavy work deferred to onShutdown).
     */
    public function onAdminAfterSave(Event $event): void
    {
        $object = $event['object'] ?? null;
        if (!$object instanceof PageInterface) {
            return; // the event is also fired by UserObject: filter it out.
        }

        $route = $object->route();
        if ($route === null) {
            return;
        }
        $this->forgetMeta($route);

        if ($this->deferToDefaultLanguage($object, $route)) {
            return;
        }

        if ($this->getIndexer()->isIndexable($object)) {
            $this->pendingReindex[$route] = $object;
        } elseif (Indexer::isProtected($object)) {
            // `access:` rule on the page or an ancestor: its descendant
            // articles are restricted too, but the admin only emits an event
            // for the saved page.
            $this->pendingSubtreeDelete[$route] = true;
        } else {
            // Article unpublished or template changed → removed from the
            // index.
            $this->pendingDelete[$route] = $route;
        }

        // `cascade_unpublish`: the state and dates of this page decide those
        // of every page below it, but the admin only emits an event for the
        // saved page → its subtree is examined again.
        if ($object->cascadesUnpublish()) {
            $this->pendingSubtreeReindex[$route] = true;
        }
    }

    /**
     * An image added to/removed from a page (Admin2/API media endpoint).
     * Does NOT fire onAdminAfterSave → the article is reindexed here.
     */
    public function onAdminMediaChanged(Event $event): void
    {
        $object = $event['page'] ?? $event['object'] ?? null;
        if (!$object instanceof PageInterface) {
            return;
        }

        $route = $object->route();
        if ($route === null) {
            return;
        }
        // Media or metadata changed: the article's cached panel content is
        // out of date.
        $this->forgetMeta($route);

        if ($this->deferToDefaultLanguage($object, $route)) {
            return;
        }

        if ($this->getIndexer()->isIndexable($object)) {
            $this->pendingReindex[$route] = $object;
        } else {
            $this->pendingDelete[$route] = $route;
        }
    }

    /**
     * A page moved/renamed (Admin Next). A single event is emitted, for the
     * moved page: its descendant articles follow it here (old route purged,
     * subtree reindexed at its new place).
     */
    public function onApiPageMoved(Event $event): void
    {
        // Since api 1.0.4x, a reorganization ALSO emits this event for each
        // moved page (method = reorganize). onApiPagesReorganized already
        // handles the whole subtree: without this filter, the page would be
        // reindexed twice.
        if (($event['method'] ?? '') === 'reorganize') {
            return;
        }

        $oldRoute = \is_string($event['old_route'] ?? null) ? $event['old_route'] : '';
        $page     = $event['page'] ?? null;
        $newRoute = $page instanceof PageInterface
            ? (string) $page->route()
            : (string) ($event['new_route'] ?? '');

        // Route changed: the old one no longer exists, neither for the page
        // nor for its descendants. Only the position changed (same route):
        // nothing to purge, the reindex replaces the rows and the thumbnails
        // remain valid.
        if ($oldRoute !== '' && $oldRoute !== $newRoute) {
            $this->pendingSubtreeDelete[$oldRoute] = true;
            // Comments follow the page (and its descendants).
            if ($newRoute !== '') {
                $this->pendingCommentMove[$oldRoute] = $newRoute;
            }
        }

        // The whole subtree must be reindexed: the descendants' routes
        // changed along with the page's, and so did their "manual order" sort
        // key (it contains the parent folders' prefixes).
        if ($newRoute !== '') {
            $this->pendingSubtreeReindex[$newRoute] = true;
        }
    }

    /**
     * A parent's children reordered (Admin Next drag and drop). Routes do not
     * change, but folder prefixes do → the folder_sort key of every article
     * in the subtree must be recomputed.
     */
    public function onApiPagesReordered(Event $event): void
    {
        $parent = $event['parent'] ?? null;
        if ($parent instanceof PageInterface) {
            $route = (string) $parent->route();
            $this->pendingSubtreeReindex[$route !== '' ? $route : '/'] = true;
        }
    }

    /**
     * Grouped reorganization (multiple moves and/or reorderings). For each
     * operation that really renames on disk: purge of the old route (if the
     * parent changes, the route changes) and reindex of both parents'
     * subtrees (their children are renumbered).
     */
    public function onApiPagesReorganized(Event $event): void
    {
        foreach ((array) ($event['operations'] ?? []) as $op) {
            if (empty($op['actuallyMoves'])) {
                continue;
            }

            $oldRoute  = (string) ($op['route'] ?? '');
            $oldParent = (string) ($op['currentParentRoute'] ?? '');
            $newParent = (string) ($op['newParentRoute'] ?? '');

            if ($oldRoute !== '' && $newParent !== $oldParent) {
                $this->pendingSubtreeDelete[$oldRoute] = true;
                // New route = same slug under the new parent → the subtree's
                // comments move along.
                $slug = substr($oldRoute, (int) strrpos($oldRoute, '/'));
                $this->pendingCommentMove[$oldRoute] = rtrim($newParent, '/') . $slug;
            }
            $this->pendingSubtreeReindex[$oldParent !== '' ? $oldParent : '/'] = true;
            $this->pendingSubtreeReindex[$newParent !== '' ? $newParent : '/'] = true;
        }
    }

    /**
     * A page deleted: purge flagged for onShutdown.
     */
    public function onAdminAfterDelete(Event $event): void
    {
        $object = $event['object'] ?? null;
        if ($object instanceof PageInterface && ($route = $object->route()) !== null) {
            // Multilingual site: the object is the page in the language that
            // was deleted (its file is already gone), possibly under a
            // translated route. What is left is looked at in the default
            // language instead.
            if ($this->deferToDefaultLanguage($object, $route)) {
                return;
            }
            // The whole folder is gone, subpages included, but the admin only
            // emits an event for the deleted page: its descendant articles
            // leave the index with it.
            if (!is_dir((string) $object->path())) {
                $this->pendingSubtreeDelete[$route] = true;
            } elseif ($this->getIndexer()->isIndexable($object)) {
                // Folder still there = a single translation was deleted: the
                // page lives on in its other languages and stays indexed.
                $this->pendingReindex[$route] = $object;
            } else {
                $this->pendingDelete[$route] = $route;
            }
            // The COMMENTS are never purged here: a deletion can be undone,
            // only one translation may be gone, and the home page's route
            // (`/`) is a prefix of every other one. Comments of a vanished
            // page are served nowhere; the admin deletes them when they want
            // (comments list, or the Maintenance tab).
        }
    }

    /**
     * Heavy work (getimagesize × N + SQLite writes) run after the response
     * is sent → does not block Admin2's "Save" UI.
     */
    public function onShutdown(): void
    {
        if (empty($this->pendingReindex) && empty($this->pendingDelete)
            && empty($this->pendingSubtreeReindex) && empty($this->pendingSubtreeDelete)
            && empty($this->pendingCommentMove) && empty($this->pendingCommentRecount)
            && empty($this->pendingFolders) && !$this->pendingScopeReindex) {
            return;
        }

        // No SQLite3: nothing can be written. The index is rebuilt with "Run
        // all" once the extension is back (the Maintenance tab says so).
        if ($this->indexMissing()) {
            return;
        }

        if ($this->pendingScopeReindex) {
            // Everything is reread: the finer pending work below would be
            // redone by it.
            $this->pendingScopeReindex = false;
            try {
                $this->reindexInBackground(Indexer::THUMBS_NONE, 'settings changed');
            } catch (\Throwable $e) {
                $this->grav['log']->error('galinf: reindex after a settings change failed — ' . $e->getMessage());
            }
        }

        // The work runs AFTER the HTTP response. On a large article
        // (generating hundreds of thumbnails), PHP's max_execution_time would
        // cut the indexing short → missing thumbnails. The limit is lifted.
        @set_time_limit(0);

        // Under Apache mod_php, the CURRENT DIRECTORY changes in shutdown
        // functions (documented PHP gotcha): any relative path (Flex
        // storage…) would break. Move back to Grav's root.
        if (\defined('GRAV_ROOT')) {
            @chdir(GRAV_ROOT);
        }

        $indexer = $this->getIndexer();

        // Comments first: re-routing (moves), then the Flex index is
        // refreshed so that the reindexes below (statsByFile) see the
        // up-to-date routes.
        foreach ($this->pendingCommentMove as $old => $new) {
            Comments::changeRoute($old, $new);
        }
        if ($this->pendingCommentMove) {
            Comments::refresh();
        }
        $this->pendingCommentMove = [];

        foreach ($this->pendingDelete as $route) {
            $indexer->forget($route);   // index rows + thumbnails
        }

        foreach ($this->pendingSubtreeDelete as $route => $_) {
            $indexer->forgetSubtree($route);   // rows + thumbnails, descendants included
        }

        foreach ($this->pendingReindex as $page) {
            $indexer->reindexPage($page);
        }

        // Pages read again from disk (folders saved, deleted, moved or
        // renamed during this request), in the default language.
        if ($this->pendingFolders || $this->pendingSubtreeReindex) {
            $pages = DefaultLanguage::pages(true);
            $this->resolveFolders($indexer, $pages);
            $this->reindexSubtrees($indexer, $pages);
        }

        // SQLite counters of the images touched (admin moderation,
        // re-routings).
        $this->flushCommentRecounts();

        $this->pendingReindex = [];
        $this->pendingDelete = [];
        $this->pendingSubtreeReindex = [];
        $this->pendingSubtreeDelete = [];
    }

    /**
     * Multilingual site: the work for a page saved, deleted or whose media
     * changed waits for onShutdown, where the page is looked at again in the
     * default language — the one the gallery lives in (see DefaultLanguage).
     * The event's page may be another translation (another title, publishing
     * state or slug), or the translation that was just deleted.
     *
     * @return bool true: deferred (single-language site: false, nothing done)
     */
    private function deferToDefaultLanguage(PageInterface $page, string $route): bool
    {
        if (!$this->grav['language']->enabled()) {
            return false;
        }
        $folder = (string) $page->path();
        if ($folder === '') {
            return false;
        }
        $this->pendingFolders[$folder] = $route;

        return true;
    }

    /**
     * Resolves pendingFolders in the default language ($pages built for it):
     * the page is reindexed under its default route, or removed from the
     * index. A route the event gave in another language (translated slug)
     * holds no row of its own: removed if no page of the default language
     * has it.
     *
     * A page gone from the default language (folder deleted, or its default
     * translation deleted) has rows under a route that can no longer be
     * worked out: every indexed route that no longer leads to a page with a
     * file is removed then (pruneUnreachable).
     */
    private function resolveFolders(Indexer $indexer, $pages): void
    {
        if (empty($this->pendingFolders)) {
            return;
        }

        $prune = false;
        foreach ($this->pendingFolders as $folder => $eventRoute) {
            $page = is_dir($folder) ? $pages->get($folder) : null;
            if (!$page instanceof PageInterface || !Indexer::hasFile($page)) {
                $prune = true;
                continue;
            }

            $route = (string) $page->route();
            if ($route === '') {
                continue;
            }
            $this->forgetMeta($route);
            if ($eventRoute !== $route && $pages->find($eventRoute, true) === null) {
                $indexer->forget($eventRoute);
            }

            if ($indexer->isIndexable($page)) {
                $indexer->reindexPage($page);
            } elseif (Indexer::isProtected($page)) {
                $indexer->forgetSubtree($route);
            } else {
                $indexer->forget($route);
            }

            // `cascade_unpublish` (see onAdminAfterSave), as the default
            // language's file says.
            if ($page->cascadesUnpublish()) {
                $this->pendingSubtreeReindex[$route] = true;
            }
        }
        $this->pendingFolders = [];

        if ($prune) {
            $this->pruneUnreachable($indexer, $pages);
        }
    }

    /**
     * Removes from the index every article whose route no longer leads to a
     * page with a file in the default language (subpages of a deleted
     * folder included). A lookup per indexed article in the pages already
     * in memory. Safeguard: nothing when no page could be listed.
     */
    private function pruneUnreachable(Indexer $indexer, $pages): void
    {
        if (!$pages->routes()) {
            return;
        }
        foreach ($this->getDb()->articleRoutes() as $route) {
            $page = $pages->find($route, true);
            if (!$page instanceof PageInterface || !Indexer::hasFile($page)) {
                $indexer->forget($route);
            }
        }
    }

    /**
     * Reindexes every indexable article under the flagged subtrees (admin
     * reordering/reorganization, cascading parent saved), and removes those
     * that no longer are (hidden by an unpublished parent). The thumbnails
     * already exist (stable key) → actual cost: media re-scan + SQLite
     * writes.
     */
    private function reindexSubtrees(Indexer $indexer, $pages): void
    {
        if (empty($this->pendingSubtreeReindex)) {
            return;
        }

        // $pages was scanned again by the caller: the folders were just
        // RENAMED on disk, and the request's Pages instance still knew the
        // old paths (the folder_sort keys are recomputed from the new ones).
        $roots = array_keys($this->pendingSubtreeReindex);

        foreach ($pages->instances() as $page) {
            if (!$page instanceof PageInterface) {
                continue;
            }
            $route = (string) $page->route();
            if ($route === '' || !self::underAny($roots, $route)) {
                continue;
            }
            if ($indexer->isIndexable($page)) {
                $indexer->reindexPage($page);
            } else {
                $indexer->forget($route);
            }
        }
    }

    /**
     * Is the route one of the roots or one of their descendants?
     */
    private static function underAny(array $roots, string $route): bool
    {
        foreach ($roots as $root) {
            if ($root === '/' || $route === $root || str_starts_with($route, $root . '/')) {
                return true;
            }
        }
        return false;
    }

    private function getDb(): IndexDatabase
    {
        return $this->db ??= IndexDatabase::fromConfig();
    }

    private function getIndexer(): Indexer
    {
        return $this->indexer ??= Indexer::fromConfig($this->getDb());
    }
}
