<?php

declare(strict_types=1);

namespace Grav\Plugin\Galinf;

use Grav\Common\Grav;
use RuntimeException;
use SQLite3;

/**
 * Access layer to the gallery index's SQLite file.
 *
 * In charge of the schema (migration), per-article upserts/deletions, and
 * stats reads. No business logic here: see Indexer.
 */
class IndexDatabase
{
    private string $path;
    private ?SQLite3 $db = null;

    /**
     * @param string $path the database file
     */
    public function __construct(string $path)
    {
        $this->path = $path;
    }

    /**
     * The gallery's database, always at the same place:
     * user/data/galinf/gallery.sqlite, next to the comments (a folder the
     * web server never serves, see PrivateFolder). Single entry point:
     * plugin, service, API and CLI.
     *
     * Up to 2.1.0 it was in user/data/gallery-index/; since 3.0 it is no
     * longer moved from there (a fresh index, rebuilt with "Run all").
     *
     * The old `db_path` option is no longer read: a path chosen in the
     * configuration could put the database where the web server serves it,
     * and "Delete the plugin data" deletes that file wherever it is.
     */
    public static function fromConfig(): self
    {
        $data = Grav::instance()['locator']->findResource('user-data://', true, true);
        if (!\is_string($data) || $data === '') {
            $data = (\defined('GRAV_ROOT') ? GRAV_ROOT : getcwd()) . '/user/data';
        }
        $data = rtrim($data, '/');

        return new self($data . '/galinf/gallery.sqlite');
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Said in grav.log when PHP has no SQLite3 (see available()). */
    public const MISSING_EXTENSION = 'Galinf: the "sqlite3" PHP extension is required but not enabled. '
        . 'Enable it for the CLI AND the web (e.g. Debian/Ubuntu: "apt install phpX.Y-sqlite3" '
        . 'then restart php-fpm; shared hosting: tick "sqlite3" in the PHP version selector).';

    /**
     * Can this PHP open the index at all? False when the sqlite3 extension
     * is missing — e.g. removed by a system update. Costs nothing: the
     * public endpoints ask before anything else, so they answer 503 instead
     * of failing on every request.
     */
    public static function available(): bool
    {
        return class_exists('SQLite3', false);
    }

    /**
     * Opens (and creates if needed) the database, then ensures the schema.
     */
    public function connect(): SQLite3
    {
        if ($this->db instanceof SQLite3) {
            return $this->db;
        }

        if (!self::available()) {
            throw new RuntimeException(self::MISSING_EXTENSION);
        }

        $dir = \dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create the index folder: {$dir}");
        }
        // Deny-all .htaccess in the private folder (sites still on Grav 1.7's
        // server rules would otherwise serve gallery.sqlite).
        PrivateFolder::protect($dir);

        $this->db = new SQLite3($this->path);
        $this->db->busyTimeout(5000);
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('PRAGMA foreign_keys = ON');

        // Deterministic random order for the `random` sort: stable hash of
        // (id, seed). Same seed → same permutation for the whole scroll
        // session (avoids the duplicates/gaps of a naive ORDER BY RANDOM()).
        $this->db->createFunction('gali_rand', static fn($id, $seed): int => crc32($id . ':' . $seed), 2);

        $this->migrate();

        return $this->db;
    }

    /**
     * Version of the schema this code writes, kept in the database itself
     * (`PRAGMA user_version`, 0 for a database that has none yet).
     *
     * 1 = schema of 2.1.x (createSchema). A database of 2.1.1 or 2.1.2 (the
     *     only ones found in user/data/galinf/) already has every column of
     *     it: it is only stamped 1.
     * 2 = 3.0.0: why an image has no thumbnail (thumb_issue, thumb_need,
     *     thumb_left, see Indexer::buildThumb).
     * 3 = 3.0.0: names of an article's selection that match no image.
     * 4 = 3.1: index for the "most / least commented" orders.
     *
     * To change the schema: raise this number and add a step
     * `if ($version < N) { ... }` at the end of upgradeSchema(). A new
     * database goes through every step too, so it ends up with exactly the
     * same structure as an upgraded one.
     */
    private const SCHEMA_VERSION = 4;

    /**
     * Brings the schema up to date. Called on every connection: once the
     * database is current, this costs one read of its version and nothing
     * else.
     */
    public function migrate(): void
    {
        $db = $this->db ?? $this->connect();
        // A newer version than this code (plugin downgraded): left alone.
        if ((int) $db->querySingle('PRAGMA user_version') >= self::SCHEMA_VERSION) {
            return;
        }

        // Several requests may arrive at once: the first one takes the write
        // lock, the others wait (busyTimeout), then read the version again
        // and find nothing left to do.
        $db->exec('BEGIN IMMEDIATE');
        try {
            $version = (int) $db->querySingle('PRAGMA user_version');
            if ($version < self::SCHEMA_VERSION) {
                $this->upgradeSchema($db, $version);
                $db->exec('PRAGMA user_version = ' . self::SCHEMA_VERSION);
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Steps from $version to SCHEMA_VERSION, inside migrate()'s transaction.
     */
    private function upgradeSchema(SQLite3 $db, int $version): void
    {
        if ($version < 1) {
            // New database, or one of 2.1.x (no version yet, every table
            // and column already there): IF NOT EXISTS makes this a no-op
            // for the latter.
            $this->createSchema($db);
        }
        if ($version < 2) {
            // Why an image has no thumbnail (NULL: it has one, or none was
            // tried, "index only" mode): 'pixels', 'scans', 'memory_refused',
            // 'memory_cap' or 'unknown'. For the memory reasons, the bytes
            // decoding takes and the bytes that could be had (see
            // Indexer::buildThumb and ImageMemory).
            $db->exec('ALTER TABLE images ADD COLUMN thumb_issue TEXT');
            $db->exec('ALTER TABLE images ADD COLUMN thumb_need INTEGER');
            $db->exec('ALTER TABLE images ADD COLUMN thumb_left INTEGER');
        }
        if ($version < 3) {
            // Names listed in an article's [galinf-article] selection that
            // match none of its images (JSON list, in the list's order): one
            // row per article that has some, written along with its images.
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS selection_missing (
                    article_route TEXT PRIMARY KEY,
                    names         TEXT NOT NULL
                )
            SQL);
        }
        if ($version < 4) {
            // "Most / least commented" orders (3.1): keyset on
            // (comments_count, id), like the other orders.
            $db->exec('CREATE INDEX IF NOT EXISTS idx_comments_count ON images(comments_count, id)');
        }
    }

    /**
     * The schema of version 1, the starting point of every database (every
     * statement IF NOT EXISTS). Never changed: later versions are steps of
     * upgradeSchema().
     */
    private function createSchema(SQLite3 $db): void
    {
        // Columns in the order a 2.1.x database has them (several were added
        // to it over time): same structure whatever the database's age.
        //  - folder_sort: "Admin manual order" sort key (normalized folder
        //    prefixes, see Indexer::folderSortKey);
        //  - comments_count, last_comment_at: comment cache (source of truth:
        //    the galinf-comments Flex directory): number of APPROVED
        //    comments + date of the last comment (even pending, for the
        //    moderation round);
        //  - hide_article, hide_global: per-image hiding, decided by a tag in
        //    the `.meta.yaml` (see Indexer::hiddenFlags), resolved at
        //    INDEXING time, never on the fly: the feed only reads the index;
        //  - publish_at, unpublish_at: scheduled publishing (the article's
        //    start and end dates), NULL = no date, filtered on EVERY request
        //    by live();
        //  - rnd: precomputed shuffle ("random" order, shared mode): a random
        //    key per image, indexed, so that a batch costs the same whatever
        //    the size of the gallery. Every image indexed gets its own key
        //    (replaceArticle), and reshuffle() draws them all again.
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS images (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                image_path      TEXT    NOT NULL,
                thumb_path      TEXT,
                width           INTEGER NOT NULL,
                height          INTEGER NOT NULL,
                article_route   TEXT    NOT NULL,
                article_title   TEXT,
                published_at    INTEGER NOT NULL,
                sort_in_article INTEGER DEFAULT 0,
                animated        INTEGER DEFAULT 0,
                folder_sort     TEXT    NOT NULL DEFAULT '',
                comments_count  INTEGER DEFAULT 0,
                last_comment_at INTEGER DEFAULT 0,
                hide_article    INTEGER DEFAULT 0,
                hide_global     INTEGER DEFAULT 0,
                publish_at      INTEGER,
                unpublish_at    INTEGER,
                rnd             INTEGER,
                UNIQUE(image_path)
            );
        SQL);

        $db->exec('CREATE INDEX IF NOT EXISTS idx_published_at  ON images(published_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_article_route ON images(article_route)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_folder_sort   ON images(folder_sort, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_last_comment  ON images(last_comment_at, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_rnd           ON images(rnd, id)');

        // Anti-burst safeguard for comment writes (per hashed IP).
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS comment_rate (
                ip_hash TEXT    NOT NULL,
                ts      INTEGER NOT NULL
            );
        SQL);

        // Comments posted from the site, per day (`comments_daily_max`
        // option): one row per day, only today's is read.
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS comment_daily (
                day TEXT    PRIMARY KEY,
                n   INTEGER NOT NULL
            );
        SQL);

        // Captcha tokens already presented (their nonce; `sig` is the
        // historical column name): a token is only used ONCE, right or wrong
        // answer (no replay, no trying every sum).
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS captcha_used (
                sig TEXT    PRIMARY KEY,
                exp INTEGER NOT NULL
            );
        SQL);

        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS meta (
                key   TEXT PRIMARY KEY,
                value TEXT
            );
        SQL);
    }

    /** SQL expression drawing a random key (0 to 2^31 - 2). */
    private const RANDOM_KEY = 'abs(random() % 2147483647)';

    /**
     * Empties the whole index ("Rebuild from scratch", `reindex --clear`):
     * the images table is recreated from scratch. The `meta` table is kept,
     * except the last indexing date: it also holds the log of last runs shown
     * in the admin.
     */
    public function reset(): void
    {
        $db = $this->connect();
        $db->exec('DROP TABLE IF EXISTS images');
        $db->exec('DROP TABLE IF EXISTS selection_missing');
        $db->exec("DELETE FROM meta WHERE key = 'last_indexed_at'");
        // The table is recreated through every schema step, as for a new
        // database (the other tables are left as they are: IF NOT EXISTS).
        $db->exec('PRAGMA user_version = 0');
        $this->migrate();
    }

    /**
     * Replaces all of an article's rows with the given set, in one
     * transaction. Handles creation / modification / removal of images
     * symmetrically: delete, then reinsert.
     *
     * @param string   $route   Grav route of the article
     * @param array[]  $rows    Ready rows: image_path, width, height,
     *                          article_title, published_at, sort_in_article
     * @param string[] $missing names of its [galinf-article] selection that
     *                          match none of its images
     */
    public function replaceArticle(string $route, array $rows, array $missing = []): void
    {
        $db = $this->connect();
        $db->exec('BEGIN');

        try {
            $del = $db->prepare('DELETE FROM images WHERE article_route = :route');
            $del->bindValue(':route', $route, SQLITE3_TEXT);
            $del->execute();

            $del = $db->prepare('DELETE FROM selection_missing WHERE article_route = :route');
            $del->bindValue(':route', $route, SQLITE3_TEXT);
            $del->execute();
            if ($missing) {
                $sel = $db->prepare('INSERT INTO selection_missing (article_route, names) VALUES (:route, :names)');
                $sel->bindValue(':route', $route, SQLITE3_TEXT);
                $sel->bindValue(':names', json_encode(array_values($missing), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
                $sel->execute();
            }

            $ins = $db->prepare(<<<'SQL'
                INSERT INTO images
                    (image_path, thumb_path, width, height, article_route, article_title, published_at, sort_in_article, animated, folder_sort, comments_count, last_comment_at, hide_article, hide_global, publish_at, unpublish_at, rnd, thumb_issue, thumb_need, thumb_left)
                VALUES
                    (:image_path, :thumb_path, :width, :height, :route, :title, :published_at, :sort, :animated, :folder_sort, :ccount, :clast, :hide_article, :hide_global, :publish_at, :unpublish_at, abs(random() % 2147483647), :thumb_issue, :thumb_need, :thumb_left)
            SQL);

            foreach ($rows as $row) {
                $ins->bindValue(':image_path', $row['image_path'], SQLITE3_TEXT);
                $ins->bindValue(':thumb_path', $row['thumb_path'] ?? null, $row['thumb_path'] === null ? SQLITE3_NULL : SQLITE3_TEXT);
                $ins->bindValue(':width', $row['width'], SQLITE3_INTEGER);
                $ins->bindValue(':height', $row['height'], SQLITE3_INTEGER);
                $ins->bindValue(':route', $route, SQLITE3_TEXT);
                $ins->bindValue(':title', $row['article_title'], SQLITE3_TEXT);
                $ins->bindValue(':published_at', $row['published_at'], SQLITE3_INTEGER);
                $ins->bindValue(':sort', $row['sort_in_article'], SQLITE3_INTEGER);
                $ins->bindValue(':animated', !empty($row['animated']) ? 1 : 0, SQLITE3_INTEGER);
                $ins->bindValue(':folder_sort', (string) ($row['folder_sort'] ?? ''), SQLITE3_TEXT);
                $ins->bindValue(':ccount', (int) ($row['comments_count'] ?? 0), SQLITE3_INTEGER);
                $ins->bindValue(':clast', (int) ($row['last_comment_at'] ?? 0), SQLITE3_INTEGER);
                $ins->bindValue(':hide_article', !empty($row['hide_article']) ? 1 : 0, SQLITE3_INTEGER);
                $ins->bindValue(':hide_global', !empty($row['hide_global']) ? 1 : 0, SQLITE3_INTEGER);
                foreach (['publish_at', 'unpublish_at', 'thumb_need', 'thumb_left'] as $col) {
                    $v = $row[$col] ?? null;
                    $ins->bindValue(':' . $col, $v, $v === null ? SQLITE3_NULL : SQLITE3_INTEGER);
                }
                $issue = $row['thumb_issue'] ?? null;
                $ins->bindValue(':thumb_issue', $issue, $issue === null ? SQLITE3_NULL : SQLITE3_TEXT);
                $ins->execute();
                $ins->reset();
            }

            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        }

        $this->touch();
    }

    /**
     * Deletes all of an article's rows (page deletion).
     */
    public function deleteArticle(string $route): void
    {
        $db = $this->connect();
        foreach (['images', 'selection_missing'] as $table) {
            $stmt = $db->prepare("DELETE FROM {$table} WHERE article_route = :route");
            $stmt->bindValue(':route', $route, SQLITE3_TEXT);
            $stmt->execute();
        }
        $this->touch();
    }

    /**
     * Routes of every article in the index (cleanup of vanished articles at
     * the end of a reindex), those whose selection matched no image
     * included.
     *
     * @return string[]
     */
    public function articleRoutes(): array
    {
        $db = $this->connect();
        $res = $db->query('SELECT article_route FROM images UNION SELECT article_route FROM selection_missing');

        $routes = [];
        while ($row = $res->fetchArray(SQLITE3_NUM)) {
            $routes[] = (string) $row[0];
        }
        return $routes;
    }

    /**
     * Deletes the rows of an article AND of all its descendant pages (parent
     * page deleted, moved or now restricted: see Indexer::forgetSubtree,
     * which also removes the thumbnails).
     */
    public function deleteSubtree(string $route): void
    {
        $db = $this->connect();
        foreach (['images', 'selection_missing'] as $table) {
            $stmt = $db->prepare("DELETE FROM {$table} WHERE " . self::SUBTREE);
            self::bindSubtree($stmt, $route);
            $stmt->execute();
        }
        $this->touch();
    }

    /**
     * SQL condition "this route or one of its descendants". Exact prefix
     * comparison (not LIKE, which is case-insensitive in SQLite: `/Blog`
     * would take `/blog` with it). substr() counts characters, hence
     * mb_strlen() for a route with accents.
     */
    private const SUBTREE = '(article_route = :route OR substr(article_route, 1, :plen) = :prefix)';

    private static function bindSubtree(\SQLite3Stmt $stmt, string $route): void
    {
        $prefix = rtrim($route, '/') . '/';
        $stmt->bindValue(':route', $route, SQLITE3_TEXT);
        $stmt->bindValue(':prefix', $prefix, SQLITE3_TEXT);
        $stmt->bindValue(':plen', mb_strlen($prefix, 'UTF-8'), SQLITE3_INTEGER);
    }

    /**
     * Reads a batch of images for the public feed, sorted and paginated by
     * cursor.
     *
     * Cursor based on (published_at, id): stable total order even if images
     * are added/removed while scrolling (no skip/duplicate). $limit + 1 rows
     * are read to know whether another batch follows.
     *
     * @param string   $sort   'recent' (published_at DESC) | 'oldest' (ASC)
     * @param int|null $curPub published_at of the last item received (cursor)
     * @param int|null $curId  id of the last item received (cursor)
     * @param int      $limit  requested batch size
     * @return array[] Raw rows (one more if a next batch exists)
     */
    public function fetchFeed(string $sort, ?int $curPub, ?int $curId, int $limit, int $offset = 0): array
    {
        $db = $this->connect();

        $desc  = $sort !== 'oldest';        // 'recent' by default
        $order = $desc ? 'DESC' : 'ASC';
        $cmp   = $desc ? '<' : '>';

        // Hidden from the global gallery (.meta.yaml tag): never served.
        $where = 'WHERE hide_global = 0 AND ' . $this->live();
        if ($curPub !== null && $curId !== null) {
            // Lexicographic comparison on (published_at, id).
            $where .= " AND ((published_at {$cmp} :cp) OR (published_at = :cp AND id {$cmp} :ci))";
        }

        $sql = "SELECT id, image_path, thumb_path, animated, width, height, article_route, article_title, published_at, comments_count
                FROM images
                {$where}
                ORDER BY published_at {$order}, id {$order}
                LIMIT :lim OFFSET :off";

        $stmt = $db->prepare($sql);
        if ($curPub !== null && $curId !== null) {
            $stmt->bindValue(':cp', $curPub, SQLITE3_INTEGER);
            $stmt->bindValue(':ci', $curId, SQLITE3_INTEGER);
        }
        $stmt->bindValue(':lim', $limit + 1, SQLITE3_INTEGER);
        $stmt->bindValue(':off', $offset, SQLITE3_INTEGER);

        $res  = $stmt->execute();
        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Batch for the feed sorted by `folder_sort` (manual page order in the
     * admin), paginated by cursor (folder_sort, id) — same keyset mechanism
     * as fetchFeed, with a TEXT key.
     *
     * Rows indexed before v1.6.0 have folder_sort = '': they come grouped at
     * the start (ASC) / at the end (DESC) until a reindex has filled the
     * column.
     *
     * @param bool        $desc   direction
     * @param string|null $curKey folder_sort of the last item received (cursor)
     * @param int|null    $curId  id of the last item received (cursor)
     * @param int         $limit  requested batch size
     * @return array[] Raw rows (one more if a next batch exists)
     */
    public function fetchFeedByFolder(bool $desc, ?string $curKey, ?int $curId, int $limit, int $offset = 0): array
    {
        $db = $this->connect();

        $order = $desc ? 'DESC' : 'ASC';
        $cmp   = $desc ? '<' : '>';

        $where = 'WHERE hide_global = 0 AND ' . $this->live();
        if ($curKey !== null && $curId !== null) {
            $where .= " AND ((folder_sort {$cmp} :ck) OR (folder_sort = :ck AND id {$cmp} :ci))";
        }

        $sql = "SELECT id, image_path, thumb_path, animated, width, height,
                       article_route, article_title, published_at, folder_sort, comments_count
                FROM images
                {$where}
                ORDER BY folder_sort {$order}, id {$order}
                LIMIT :lim OFFSET :off";

        $stmt = $db->prepare($sql);
        if ($curKey !== null && $curId !== null) {
            $stmt->bindValue(':ck', $curKey, SQLITE3_TEXT);
            $stmt->bindValue(':ci', $curId, SQLITE3_INTEGER);
        }
        $stmt->bindValue(':lim', $limit + 1, SQLITE3_INTEGER);
        $stmt->bindValue(':off', $offset, SQLITE3_INTEGER);

        $res  = $stmt->execute();
        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Batch for the `random` sort, paginated by cursor (hash, id).
     *
     * The order is `gali_rand(id, seed)`: a stable permutation as long as the
     * same seed is passed. The cursor encodes (hash, id) of the last item
     * received.
     *
     * @param int      $seed    seed set on the client side for the whole session
     * @param int|null $curHash hash of the last item received (cursor)
     * @param int|null $curId   id of the last item received (cursor)
     * @param int      $limit   requested batch size
     * @return array[] Rows (with column `h` = hash); one more if a next batch exists.
     */
    public function fetchFeedRandom(int $seed, ?int $curHash, ?int $curId, int $limit, int $offset = 0): array
    {
        $db = $this->connect();

        $where = '';
        if ($curHash !== null && $curId !== null) {
            $where = 'WHERE (h > :ch) OR (h = :ch AND id > :ci)';
        }

        $sql = "SELECT * FROM (
                    SELECT id, image_path, thumb_path, animated, width, height,
                           article_route, article_title, published_at, comments_count,
                           gali_rand(id, :seed) AS h
                    FROM images
                    WHERE hide_global = 0 AND {$this->live()}
                )
                {$where}
                ORDER BY h ASC, id ASC
                LIMIT :lim OFFSET :off";

        $stmt = $db->prepare($sql);
        $stmt->bindValue(':seed', $seed, SQLITE3_INTEGER);
        if ($where !== '') {
            $stmt->bindValue(':ch', $curHash, SQLITE3_INTEGER);
            $stmt->bindValue(':ci', $curId, SQLITE3_INTEGER);
        }
        $stmt->bindValue(':lim', $limit + 1, SQLITE3_INTEGER);
        $stmt->bindValue(':off', $offset, SQLITE3_INTEGER);

        $res  = $stmt->execute();
        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Batch for the `random` sort in SHARED mode: the images in the order of
     * their precomputed key (`rnd`, indexed), starting from $start and
     * wrapping around to the beginning — one shuffled sequence for everyone,
     * each visit entering it at its own point. A batch reads only the rows
     * it returns, whatever the size of the gallery.
     *
     * Keyset cursor (rnd, id, lap): lap 0 = from $start to the end, lap 1 =
     * from the beginning back to $start.
     *
     * @return array[] Rows (with `rnd` and `lap`); one more if a next batch exists.
     */
    public function fetchFeedShuffled(int $start, ?int $curKey, ?int $curId, int $curLap, int $limit, int $offset = 0): array
    {
        $db   = $this->connect();
        $rows = [];

        // Starting further in (first batch only): skip within lap 0, or
        // past it into lap 1.
        $skip = [0, 0];
        if ($offset > 0) {
            $stmt = $db->prepare('SELECT COUNT(*) FROM images WHERE hide_global = 0 AND ' . $this->live() . ' AND rnd >= :start');
            $stmt->bindValue(':start', $start, SQLITE3_INTEGER);
            $inLap0 = (int) $stmt->execute()->fetchArray(SQLITE3_NUM)[0];
            if ($offset < $inLap0) {
                $skip[0] = $offset;
            } else {
                $curLap  = 1;
                $skip[1] = $offset - $inLap0;
            }
        }

        foreach ([0, 1] as $lap) {
            if ($lap < $curLap) {
                continue;
            }
            $where = 'WHERE hide_global = 0 AND ' . $this->live()
                . ($lap === 0 ? ' AND rnd >= :start' : ' AND rnd < :start');
            $after = $lap === $curLap && $curKey !== null && $curId !== null;
            if ($after) {
                $where .= ' AND ((rnd > :ck) OR (rnd = :ck AND id > :ci))';
            }
            $stmt = $db->prepare("SELECT id, image_path, thumb_path, animated, width, height,
                                         article_route, article_title, published_at, comments_count, rnd
                                  FROM images {$where}
                                  ORDER BY rnd ASC, id ASC
                                  LIMIT :lim OFFSET :off");
            $stmt->bindValue(':start', $start, SQLITE3_INTEGER);
            if ($after) {
                $stmt->bindValue(':ck', $curKey, SQLITE3_INTEGER);
                $stmt->bindValue(':ci', $curId, SQLITE3_INTEGER);
            }
            $stmt->bindValue(':lim', $limit + 1 - \count($rows), SQLITE3_INTEGER);
            $stmt->bindValue(':off', $skip[$lap], SQLITE3_INTEGER);
            $res = $stmt->execute();
            while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
                $row['lap'] = $lap;
                $rows[] = $row;
            }
            if (\count($rows) > $limit) {
                break;
            }
        }

        return $rows;
    }

    /**
     * Draws a new precomputed shuffle for every image (shared random mode).
     * About half a second for 50,000 images on a Raspberry Pi.
     */
    public function reshuffle(): void
    {
        $db = $this->connect();
        $db->exec('UPDATE images SET rnd = ' . self::RANDOM_KEY);
        $this->setMeta('shuffled_at', (string) time());
    }

    /**
     * Claims the automatic reshuffle when the last one is older than
     * $interval seconds: true for ONE request only (a single conditional
     * write), the one that then reshuffles.
     */
    public function claimReshuffle(int $interval): bool
    {
        return $this->claimPeriodic('shuffled_at', $interval);
    }

    /**
     * Claims a periodic task recorded under meta $key (a timestamp) when its
     * last run is older than $interval seconds: true for ONE request only.
     */
    public function claimPeriodic(string $key, int $interval): bool
    {
        $db  = $this->connect();
        $now = time();
        $stmt = $db->prepare("INSERT INTO meta (key, value) VALUES (:key, :now)
                              ON CONFLICT(key) DO UPDATE SET value = :now
                              WHERE CAST(value AS INTEGER) <= :limit");
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':now', (string) $now, SQLITE3_TEXT);
        $stmt->bindValue(':limit', $now - $interval, SQLITE3_INTEGER);
        $stmt->execute();

        return $db->changes() === 1;
    }

    /**
     * Batch of ONE article's images (article page), in upload order
     * (`sort_in_article`), paginated by cursor (sort_in_article, id).
     *
     * @param string   $route    Grav route of the article (exact filter)
     * @param int|null $curSort  sort_in_article of the last item received
     * @param int|null $curId    id of the last item received
     * @param int      $limit    requested batch size
     * @return array[] Rows; one more if a next batch exists.
     */
    public function fetchArticle(string $route, ?int $curSort, ?int $curId, int $limit): array
    {
        $db = $this->connect();

        // hide_article: hidden from ITS article's gallery (.meta.yaml tag).
        $where = 'WHERE article_route = :route AND hide_article = 0 AND ' . $this->live();
        if ($curSort !== null && $curId !== null) {
            $where .= ' AND ((sort_in_article > :cs) OR (sort_in_article = :cs AND id > :ci))';
        }

        $sql = "SELECT id, image_path, thumb_path, animated, width, height,
                       article_route, article_title, sort_in_article, comments_count
                FROM images
                {$where}
                ORDER BY sort_in_article ASC, id ASC
                LIMIT :lim";

        $stmt = $db->prepare($sql);
        $stmt->bindValue(':route', $route, SQLITE3_TEXT);
        if ($curSort !== null && $curId !== null) {
            $stmt->bindValue(':cs', $curSort, SQLITE3_INTEGER);
            $stmt->bindValue(':ci', $curId, SQLITE3_INTEGER);
        }
        $stmt->bindValue(':lim', $limit + 1, SQLITE3_INTEGER);

        $res  = $stmt->execute();
        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Commented orders: images with ≥ 1 approved comment.
     *   recent → last comment most recent first   (last_comment_at DESC)
     *   oldest → last comment oldest first        (last_comment_at ASC)
     *   most   → most comments first              (comments_count DESC)
     *   least  → fewest comments first            (comments_count ASC)
     * Keyset cursor (key, id), key = last_comment_at or comments_count.
     *
     * @return array[] Rows (with `k` = the key); one more if a next batch exists.
     */
    public function fetchFeedCommented(string $order, ?int $curKey, ?int $curId, int $limit, int $offset = 0): array
    {
        $db = $this->connect();

        $col  = \in_array($order, ['most', 'least'], true) ? 'comments_count' : 'last_comment_at';
        $desc = \in_array($order, ['recent', 'most'], true);
        $dir  = $desc ? 'DESC' : 'ASC';
        $cmp  = $desc ? '<' : '>';

        $where = 'WHERE comments_count > 0 AND hide_global = 0 AND ' . $this->live();
        if ($curKey !== null && $curId !== null) {
            $where .= " AND (({$col} {$cmp} :ck) OR ({$col} = :ck AND id {$cmp} :ci))";
        }

        $sql = "SELECT id, image_path, thumb_path, animated, width, height,
                       article_route, article_title, published_at, last_comment_at, comments_count,
                       {$col} AS k
                FROM images
                {$where}
                ORDER BY {$col} {$dir}, id {$dir}
                LIMIT :lim OFFSET :off";

        $stmt = $db->prepare($sql);
        if ($curKey !== null && $curId !== null) {
            $stmt->bindValue(':ck', $curKey, SQLITE3_INTEGER);
            $stmt->bindValue(':ci', $curId, SQLITE3_INTEGER);
        }
        $stmt->bindValue(':lim', $limit + 1, SQLITE3_INTEGER);
        $stmt->bindValue(':off', $offset, SQLITE3_INTEGER);

        $res  = $stmt->execute();
        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Number of images with at least one approved comment ("Commented" sort
     * total).
     */
    public function countCommented(): int
    {
        $db = $this->connect();
        return (int) $db->querySingle('SELECT COUNT(*) FROM images WHERE comments_count > 0 AND hide_global = 0 AND ' . $this->live());
    }

    /**
     * Updates an image's comment cache (recomputed from the galinf-comments
     * Flex directory, which is the source of truth).
     */
    public function updateCommentStats(string $imagePath, int $approvedCount, int $lastCommentAt): void
    {
        $db = $this->connect();
        $stmt = $db->prepare(
            'UPDATE images SET comments_count = :c, last_comment_at = :l WHERE image_path = :p'
        );
        $stmt->bindValue(':c', $approvedCount, SQLITE3_INTEGER);
        $stmt->bindValue(':l', $lastCommentAt, SQLITE3_INTEGER);
        $stmt->bindValue(':p', $imagePath, SQLITE3_TEXT);
        $stmt->execute();
    }

    /**
     * Write safeguard: at most $max writes per (hashed) IP over the $window
     * (s). Returns false if the limit is reached, otherwise records the write
     * and returns true.
     *
     * Count and record happen in ONE write transaction (BEGIN IMMEDIATE takes
     * the write lock first): requests arriving at the same moment are served
     * one after the other, so a burst cannot all see "4 of 5" and all pass.
     */
    public function rateLimitAllow(string $ipHash, int $max = 5, int $window = 600): bool
    {
        $db  = $this->connect();
        $now = time();

        $this->begin($db);
        try {
            $db->exec('DELETE FROM comment_rate WHERE ts < ' . ($now - $window));

            $stmt = $db->prepare('SELECT COUNT(*) AS n FROM comment_rate WHERE ip_hash = :h');
            $stmt->bindValue(':h', $ipHash, SQLITE3_TEXT);
            $n = (int) ($stmt->execute()->fetchArray(SQLITE3_ASSOC)['n'] ?? 0);

            $allowed = $n < $max;
            if ($allowed) {
                $ins = $db->prepare('INSERT INTO comment_rate (ip_hash, ts) VALUES (:h, :t)');
                $ins->bindValue(':h', $ipHash, SQLITE3_TEXT);
                $ins->bindValue(':t', $now, SQLITE3_INTEGER);
                $ins->execute();
            }
            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            @$db->exec('ROLLBACK');
            throw $e;
        }

        return $allowed;
    }

    /**
     * Opens a write transaction right away (waiting up to the busy timeout
     * for the lock). A failure must not let the caller go on unprotected.
     */
    private function begin(SQLite3 $db): void
    {
        if (!$db->exec('BEGIN IMMEDIATE')) {
            throw new RuntimeException('Could not lock the index database: ' . $db->lastErrorMsg());
        }
    }

    /**
     * Comments posted from the site today (server's date).
     */
    public function commentsToday(): int
    {
        $stmt = $this->connect()->prepare('SELECT n FROM comment_daily WHERE day = :d');
        $stmt->bindValue(':d', date('Y-m-d'), SQLITE3_TEXT);
        return (int) ($stmt->execute()->fetchArray(SQLITE3_ASSOC)['n'] ?? 0);
    }

    /**
     * Reserves one of today's places, if fewer than $max are taken: returns
     * true and counts it, otherwise false. A single statement (the counter
     * only grows while under the cap), so simultaneous requests cannot all
     * take the last place. The previous days are dropped.
     */
    public function reserveCommentToday(int $max): bool
    {
        $db  = $this->connect();
        $day = date('Y-m-d');

        $this->begin($db);
        try {
            $del = $db->prepare('DELETE FROM comment_daily WHERE day <> :d');
            $del->bindValue(':d', $day, SQLITE3_TEXT);
            $del->execute();

            $ins = $db->prepare('INSERT INTO comment_daily (day, n) VALUES (:d, 1)
                                 ON CONFLICT(day) DO UPDATE SET n = n + 1 WHERE n < :max');
            $ins->bindValue(':d', $day, SQLITE3_TEXT);
            $ins->bindValue(':max', $max, SQLITE3_INTEGER);
            $ins->execute();
            $taken = $db->changes() === 1;

            $db->exec('COMMIT');
        } catch (\Throwable $e) {
            @$db->exec('ROLLBACK');
            throw $e;
        }

        return $taken;
    }

    /**
     * Gives back a place reserved by reserveCommentToday() when the comment
     * could not be saved after all.
     */
    public function releaseCommentToday(): void
    {
        $stmt = $this->connect()->prepare('UPDATE comment_daily SET n = n - 1 WHERE day = :d AND n > 0');
        $stmt->bindValue(':d', date('Y-m-d'), SQLITE3_TEXT);
        $stmt->execute();
    }

    /**
     * Counts one more comment for today, without any cap (site set to
     * "unlimited per day"); the previous days are dropped.
     */
    public function countCommentToday(): void
    {
        $db  = $this->connect();
        $day = date('Y-m-d');

        $del = $db->prepare('DELETE FROM comment_daily WHERE day <> :d');
        $del->bindValue(':d', $day, SQLITE3_TEXT);
        $del->execute();

        $ins = $db->prepare('INSERT INTO comment_daily (day, n) VALUES (:d, 1)
                             ON CONFLICT(day) DO UPDATE SET n = n + 1');
        $ins->bindValue(':d', $day, SQLITE3_TEXT);
        $ins->execute();
    }

    /**
     * Thumbnails of an article (and of its descendants if $descendants),
     * without their ?v= token (paths relative to the site root).
     *
     * @return string[]
     */
    public function thumbPathsForRoute(string $route, bool $descendants = false): array
    {
        $db = $this->connect();
        if ($descendants) {
            $stmt = $db->prepare('SELECT thumb_path FROM images WHERE ' . self::SUBTREE . ' AND thumb_path IS NOT NULL');
            self::bindSubtree($stmt, $route);
        } else {
            $stmt = $db->prepare('SELECT thumb_path FROM images WHERE article_route = :route AND thumb_path IS NOT NULL');
            $stmt->bindValue(':route', $route, SQLITE3_TEXT);
        }
        $res = $stmt->execute();

        $paths = [];
        while ($row = $res->fetchArray(SQLITE3_NUM)) {
            $paths[] = (string) preg_replace('/\?.*$/', '', (string) $row[0]);
        }
        return $paths;
    }

    /**
     * Marks a captcha token (its unique nonce) as consumed. Returns false if
     * it already was (replay). Inserting on the primary key makes the operation atomic: two
     * simultaneous requests with the same token only let one through. Expired
     * rows are purged along the way (a token lives 15 minutes).
     */
    public function captchaConsume(string $sig, int $exp): bool
    {
        $db = $this->connect();
        $db->exec('DELETE FROM captcha_used WHERE exp < ' . time());

        $stmt = $db->prepare('INSERT OR IGNORE INTO captcha_used (sig, exp) VALUES (:sig, :exp)');
        $stmt->bindValue(':sig', $sig, SQLITE3_TEXT);
        $stmt->bindValue(':exp', $exp, SQLITE3_INTEGER);
        $stmt->execute();

        return $db->changes() === 1;
    }

    /**
     * Set of thumb_path values referenced by the index (key = path, for an
     * O(1) membership test). Used to purge orphan thumbnails.
     *
     * @return array<string,true>
     */
    public function allThumbPaths(): array
    {
        $db  = $this->connect();
        $set = [];
        $res = $db->query('SELECT DISTINCT thumb_path FROM images WHERE thumb_path IS NOT NULL');
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            // Stored paths carry a version token (`?v=<mtime>`, see
            // Indexer::thumbUrl): FILES on disk are compared here, so it must
            // be stripped — otherwise NO thumbnail would be recognized and the
            // purge would delete them all.
            $path = (string) $row['thumb_path'];
            $q = strpos($path, '?');
            $set[$q !== false ? substr($path, 0, $q) : $path] = true;
        }
        return $set;
    }

    /**
     * Number of images in an article (for the article page's progress).
     */
    public function countByRoute(string $route): int
    {
        $db = $this->connect();
        $stmt = $db->prepare('SELECT COUNT(*) AS n FROM images WHERE article_route = :route AND hide_article = 0 AND ' . $this->live());
        $stmt->bindValue(':route', $route, SQLITE3_TEXT);
        $res = $stmt->execute()->fetchArray(SQLITE3_ASSOC);
        return (int) ($res['n'] ?? 0);
    }

    /**
     * Number of images in the GLOBAL gallery (feed total → progress bar):
     * images hidden by tag are excluded, otherwise the progress would never
     * reach 100%.
     */
    public function countImages(): int
    {
        $db = $this->connect();
        return (int) $db->querySingle('SELECT COUNT(*) FROM images WHERE hide_global = 0 AND ' . $this->live());
    }

    /**
     * Total number of indexed rows, hidden ones included (admin and CLI
     * statistics: "N images indexed" must reflect the real index).
     */
    public function countAllImages(): int
    {
        $db = $this->connect();
        return (int) $db->querySingle('SELECT COUNT(*) FROM images');
    }

    /**
     * Why a non-animated image has no thumbnail, as an SQL expression: the
     * reason noted at indexing (thumb_issue), otherwise 'pixels' when it is
     * beyond `system.images.max_pixels` (rows indexed before 3.0.0, or a
     * limit lowered since), otherwise 'pending': not tried yet ("index only"
     * mode, or indexed before 3.0.0). Same test as the core: refused as soon
     * as height > intdiv(limit, width).
     */
    private static function issueSql(int $maxPixels): string
    {
        $pixels = $maxPixels > 0
            ? 'WHEN width > 0 AND height > ' . $maxPixels . ' / width THEN \'pixels\' '
            : '';

        return "CASE WHEN thumb_issue IS NOT NULL THEN thumb_issue {$pixels}ELSE 'pending' END";
    }

    /**
     * Images left WITHOUT a thumbnail (the gallery then serves the original
     * instead), counted by reason (see issueSql).
     *
     * @return array<string, int> reason => count
     */
    public function countMissingThumbs(int $maxPixels = 0): array
    {
        $db = $this->connect();
        $res = $db->query('SELECT ' . self::issueSql($maxPixels) . ' AS issue, COUNT(*) AS n
             FROM images WHERE thumb_path IS NULL AND animated = 0 GROUP BY issue');

        $counts = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $counts[(string) $row['issue']] = (int) $row['n'];
        }
        return $counts;
    }

    /**
     * Images without a thumbnail that have a reason ('pending' left out: they
     * are only counted), largest first.
     *
     * @return array<int, array{image_path:string, article_route:string, width:int, height:int, issue:string, need:?int, left:?int}>
     */
    public function missingThumbs(int $limit = 20, int $maxPixels = 0): array
    {
        $db = $this->connect();
        $issue = self::issueSql($maxPixels);
        $stmt = $db->prepare(
            "SELECT image_path, article_route, width, height, thumb_need, thumb_left, {$issue} AS issue
             FROM images
             WHERE thumb_path IS NULL AND animated = 0 AND {$issue} <> 'pending'
             ORDER BY width * height DESC, id ASC LIMIT :limit"
        );
        $stmt->bindValue(':limit', max(1, $limit), SQLITE3_INTEGER);
        $res = $stmt->execute();

        $rows = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $rows[] = [
                'image_path'    => (string) $row['image_path'],
                'article_route' => (string) $row['article_route'],
                'width'         => (int) $row['width'],
                'height'        => (int) $row['height'],
                'issue'         => (string) $row['issue'],
                'need'          => $row['thumb_need'] === null ? null : (int) $row['thumb_need'],
                'left'          => $row['thumb_left'] === null ? null : (int) $row['thumb_left'],
            ];
        }
        return $rows;
    }

    /**
     * @return array{image_path:string, article_route:string, width:int, height:int, animated:int, thumb_path:?string, thumb_issue:?string, thumb_need:?int, thumb_left:?int}|null
     */
    /**
     * Articles whose [galinf-article] selection names images they do not
     * have, by route: at most $limit of them, plus the total count.
     *
     * @return array{count:int, items:array<int, array{route:string, names:string[]}>}
     */
    public function selectionMissing(int $limit = 20): array
    {
        $db = $this->connect();
        $count = (int) $db->querySingle('SELECT COUNT(*) FROM selection_missing');
        $stmt = $db->prepare('SELECT article_route, names FROM selection_missing ORDER BY article_route LIMIT :limit');
        $stmt->bindValue(':limit', max(0, $limit), SQLITE3_INTEGER);
        $res = $stmt->execute();

        $items = [];
        while ($row = $res->fetchArray(SQLITE3_ASSOC)) {
            $names = json_decode((string) $row['names'], true);
            $items[] = ['route' => (string) $row['article_route'], 'names' => \is_array($names) ? array_map('strval', $names) : []];
        }
        return ['count' => $count, 'items' => $items];
    }

    public function findImage(string $imagePath): ?array
    {
        $db = $this->connect();
        $stmt = $db->prepare(
            'SELECT image_path, article_route, width, height, animated, thumb_path, thumb_issue, thumb_need, thumb_left
             FROM images WHERE image_path = :path LIMIT 1'
        );
        $stmt->bindValue(':path', $imagePath, SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(SQLITE3_ASSOC);

        return $row ?: null;
    }

    public function getMeta(string $key): ?string
    {
        $db = $this->connect();
        $stmt = $db->prepare('SELECT value FROM meta WHERE key = :key');
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $row = $stmt->execute()->fetchArray(SQLITE3_NUM);

        return $row ? (string) $row[0] : null;
    }

    /**
     * @return array<string, string> metas whose key starts with $prefix
     */
    public function metaByPrefix(string $prefix): array
    {
        $db = $this->connect();
        $stmt = $db->prepare("SELECT key, value FROM meta WHERE key LIKE :prefix ESCAPE '\\'");
        $stmt->bindValue(':prefix', addcslashes($prefix, '%_\\') . '%', SQLITE3_TEXT);
        $res = $stmt->execute();

        $out = [];
        while ($row = $res->fetchArray(SQLITE3_NUM)) {
            $out[(string) $row[0]] = (string) $row[1];
        }
        return $out;
    }

    public function deleteMeta(string $key): void
    {
        $db = $this->connect();
        $stmt = $db->prepare('DELETE FROM meta WHERE key = :key');
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $stmt->execute();
    }

    public function setMeta(string $key, string $value): void
    {
        $db = $this->connect();
        $stmt = $db->prepare(
            'INSERT INTO meta (key, value) VALUES (:key, :value)
             ON CONFLICT(key) DO UPDATE SET value = :value'
        );
        $stmt->bindValue(':key', $key, SQLITE3_TEXT);
        $stmt->bindValue(':value', $value, SQLITE3_TEXT);
        $stmt->execute();
    }

    /**
     * Counts for the admin "Info" tab, in one pass over the table.
     * `visible` = what the infinite gallery shows right now (same filter as
     * countImages()); `scheduled` / `expired` = outside their publication
     * dates right now (future start / past end).
     *
     * @return array{indexed:int, visible:int, hidden_global:int, hidden_article:int,
     *               scheduled:int, expired:int, animated:int, articles:int,
     *               thumbs:int, no_thumb:int}
     */
    public function infoCounts(): array
    {
        $db  = $this->connect();
        $now = time();
        $row = $db->querySingle(
            'SELECT COUNT(*) AS indexed,
                    SUM(hide_global = 0 AND ' . $this->live() . ') AS visible,
                    SUM(hide_global = 1) AS hidden_global,
                    SUM(hide_article = 1) AS hidden_article,
                    SUM(publish_at IS NOT NULL AND publish_at > ' . $now . ') AS scheduled,
                    SUM(unpublish_at IS NOT NULL AND unpublish_at <= ' . $now . ') AS expired,
                    SUM(animated = 1) AS animated,
                    COUNT(DISTINCT article_route) AS articles,
                    SUM(thumb_path IS NOT NULL) AS thumbs,
                    SUM(thumb_path IS NULL AND animated = 0) AS no_thumb
             FROM images',
            true
        );

        return array_map('intval', \is_array($row) ? $row : []);
    }

    /** Version of the database's schema (PRAGMA user_version). */
    public function schemaVersion(): int
    {
        return (int) $this->connect()->querySingle('PRAGMA user_version');
    }

    /**
     * SQLite's own check of the file ("Check integrity" in the Info tab).
     * Reads the whole database: on demand only.
     *
     * @return array{ok:bool, errors:list<string>} at most 20 errors
     */
    public function integrityCheck(): array
    {
        $res = $this->connect()->query('PRAGMA integrity_check(20)');
        $lines = [];
        while ($res && ($row = $res->fetchArray(SQLITE3_NUM))) {
            $lines[] = (string) $row[0];
        }
        $ok = $lines === ['ok'];

        return ['ok' => $ok, 'errors' => $ok ? [] : $lines];
    }

    public function lastIndexedAt(): ?int
    {
        $db = $this->connect();
        $val = $db->querySingle("SELECT value FROM meta WHERE key = 'last_indexed_at'");
        return $val !== null ? (int) $val : null;
    }

    /**
     * Updates the last indexing timestamp.
     */
    private function touch(): void
    {
        $db = $this->connect();
        $stmt = $db->prepare(
            "INSERT INTO meta (key, value) VALUES ('last_indexed_at', :ts)
             ON CONFLICT(key) DO UPDATE SET value = :ts"
        );
        $stmt->bindValue(':ts', (string) time(), SQLITE3_TEXT);
        $stmt->execute();
    }

    /**
     * SQL condition "the article is published right now": publishing start
     * in the past (or absent) AND publishing end in the future (or absent).
     * Evaluated on every request: a scheduled article appears and disappears
     * to the second, with no reindex or scheduled task. The timestamp is an
     * integer computed here, never request data.
     */
    private function live(): string
    {
        $now = time();

        return "(publish_at IS NULL OR publish_at <= {$now}) AND (unpublish_at IS NULL OR unpublish_at > {$now})";
    }

    public function close(): void
    {
        $this->db?->close();
        $this->db = null;
    }
}
