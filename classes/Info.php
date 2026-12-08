<?php

declare(strict_types=1);

namespace Grav\Plugin\Galinf;

use Grav\Common\Grav;

/**
 * Figures of the admin "Info" tab (GET /galinf/info): read only, cheap
 * (one pass over the index, the comments' Flex index, a few file sizes).
 * The integrity check, which reads the whole database, is separate
 * (GET /galinf/integrity) and only runs on request.
 */
final class Info
{
    /**
     * @return array<string, mixed>
     */
    public static function collect(): array
    {
        $config = Grav::instance()['config'];
        $result = [
            'settings' => [
                'thumb_width'       => Settings::int('thumb_width'),
                'target_row_height' => Settings::int('target_row_height'),
            ],
            'comments' => Comments::counts() + [
                'enabled' => (bool) $config->get('plugins.galinf.comments_enabled', false),
                'orphans' => Comments::orphanCounts(),
            ],
        ];

        // PHP without SQLite3: the comments are still worth showing; the
        // index blocks say what is missing.
        if (!IndexDatabase::available()) {
            return $result + ['sqlite_missing' => true];
        }

        $db = IndexDatabase::fromConfig();
        $db->migrate();
        $path = $db->path();

        return $result + [
            'gallery' => $db->infoCounts() + ['last_indexed_at' => $db->lastIndexedAt()],
            'index'   => [
                'file'   => self::shortPath($path),
                'size'   => self::size($path),
                'wal'    => self::size($path . '-wal'),
                'schema' => $db->schemaVersion(),
            ],
        ];
    }

    /**
     * @return array{ok:bool, errors:list<string>}|array{sqlite_missing:true}
     */
    public static function integrity(): array
    {
        if (!IndexDatabase::available()) {
            return ['sqlite_missing' => true];
        }
        $db = IndexDatabase::fromConfig();
        $db->migrate();

        return $db->integrityCheck();
    }

    private static function size(string $file): int
    {
        clearstatcache(true, $file);

        return is_file($file) ? (int) filesize($file) : 0;
    }

    /** Path relative to Grav's root when inside it (user/data/galinf/…). */
    private static function shortPath(string $path): string
    {
        $root = \defined('GRAV_ROOT') ? rtrim(GRAV_ROOT, '/') . '/' : '';

        return $root !== '' && str_starts_with($path, $root) ? substr($path, \strlen($root)) : basename($path);
    }
}
