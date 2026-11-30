<?php

declare(strict_types=1);

namespace Grav\Plugin\Galinf;

use Grav\Common\Page\Medium\ImageFile;
use Grav\Common\Utils;

/**
 * Memory an image takes to be decoded, as the core counts it.
 *
 * Since Grav 2.2.35 the core refuses to resize an image that would not fit
 * in `memory_limit` (it serves the original: no thumbnail). Only with the GD
 * bundled with PHP, whose memory comes out of memory_limit; the system's
 * libgd and Imagick allocate outside it, and nothing is measured then.
 *
 * Every figure comes from the core (ImageFile::memoryLeft, decodeBytes,
 * canvasBytes, jpegScanCount): galinf never keeps its own copy of the rule.
 * With a core older than 2.2.35 these functions do not exist, and neither
 * does the refusal: nothing to do.
 */
final class ImageMemory
{
    /** Never raise memory_limit beyond this for a thumbnail. */
    public const CAP = 536870912;   // 512 MB

    /** Above what is measured: the core measures again a moment later. */
    private const SLACK = 16777216;  // 16 MB

    /** Margin kept when sizing a shrunk image (another indexing may use a bit more). */
    private const TARGET_MARGIN = 1.1;

    /** Bytes the core counts a pixel of the resized copy at (ImageFile::applyOperations). */
    private const RESIZE_BYTES = 12;

    /** Does the core measure memory at all (Grav 2.2.35 or later)? */
    public static function supported(): bool
    {
        return method_exists(ImageFile::class, 'memoryLeft')
            && method_exists(ImageFile::class, 'decodeBytes')
            && method_exists(ImageFile::class, 'canvasBytes');
    }

    /**
     * What decoding $file, then resizing it to $resizePixels, takes, and what
     * is left of memory_limit right now.
     *
     * @return array{need:int, left:int}|null null: nothing measured (older core,
     *         system libgd or Imagick, no memory_limit, unreadable file)
     */
    public static function measure(string $file, int $resizePixels): ?array
    {
        if (!self::supported()) {
            return null;
        }
        try {
            $left = ImageFile::open($file)->memoryLeft();
            $need = $left === null ? null : ImageFile::decodeBytes($file);
        } catch (\Throwable $e) {
            return null;
        }
        if ($left === null || $need === null) {
            return null;
        }

        return ['need' => $need + self::RESIZE_BYTES * max(0, $resizePixels), 'left' => $left];
    }

    /**
     * Raises memory_limit by what $file lacks, for the time of one
     * thumbnail. Never lowered, never lifted altogether, never above CAP.
     *
     * @return array{state:string, need:int, left:int, restore:?string}
     *         state: 'fits' (nothing to do), 'raised', 'refused' (the host
     *         does not let the limit be changed) or 'cap' (more than CAP);
     *         left, for the refusals: the most decoding could have had.
     *         restore: the limit to put back after the thumbnail (raised only).
     */
    public static function raiseFor(array $measure): array
    {
        ['need' => $need, 'left' => $left] = $measure;
        $out = ['state' => 'fits', 'need' => $need, 'left' => $left, 'restore' => null];
        if ($need <= $left) {
            return $out;
        }

        $current = trim((string) ini_get('memory_limit'));
        $limit   = Utils::parseSize($current);
        $wanted  = $limit + ($need - $left) + self::SLACK;
        if ($wanted > self::CAP) {
            // What decoding could have with the limit at CAP.
            return ['state' => 'cap', 'left' => $left + max(0, self::CAP - $limit)] + $out;
        }

        $old = \function_exists('ini_set') ? @ini_set('memory_limit', (string) $wanted) : false;
        if ($old === false || Utils::parseSize((string) ini_get('memory_limit')) < $wanted) {
            return ['state' => 'refused'] + $out;
        }

        return ['state' => 'raised', 'restore' => $current] + $out;
    }

    /** Puts back the limit raiseFor() changed (fails quietly if the request still holds more). */
    public static function restore(?string $limit): void
    {
        if ($limit !== null && \function_exists('ini_set')) {
            @ini_set('memory_limit', $limit);
        }
    }

    /** Does the core refuse this JPEG for having too many scans? (false: not a JPEG, or older core) */
    public static function tooManyScans(string $file): bool
    {
        if (!method_exists(ImageFile::class, 'jpegScanCount') || !\defined(ImageFile::class . '::MAX_JPEG_SCANS')) {
            return false;
        }
        $max = (int) ImageFile::MAX_JPEG_SCANS;

        return ImageFile::jpegScanCount($file, $max + 1) > $max;
    }

    /**
     * Most pixels a shrunk copy of a $width × $height image may keep for its
     * decoding to fit in $left bytes, its thumbnail ($thumbWidth wide)
     * included, with a 10 % margin. 0: none fits, or older core.
     *
     * The combination (canvas, plus the larger of a PNG/GIF read buffer and
     * a second canvas) is the one of ImageFile::decodeBytes, which only
     * takes a file: applied here to dimensions that do not exist yet.
     */
    public static function pixelsThatFit(int $width, int $height, bool $pngOrGif, int $left, int $thumbWidth): int
    {
        if (!self::supported() || $width <= 0 || $height <= 0 || $left <= 0) {
            return 0;
        }
        $budget = $left / self::TARGET_MARGIN;
        $needAt = static function (int $w) use ($width, $height, $pngOrGif, $thumbWidth): int {
            $h = max(1, (int) floor($height * $w / $width));
            $canvas = ImageFile::canvasBytes($w, $h);
            $buffer = $pngOrGif ? 4 * $w * $h : 0;
            $thumb = min($thumbWidth, $w);
            $thumbPixels = $thumb * max(1, (int) round($thumb * $height / $width));

            return $canvas + max($buffer, $canvas) + self::RESIZE_BYTES * $thumbPixels;
        };

        // Largest width that fits (the need grows with the width).
        $lo = 0;
        $hi = $width;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($needAt($mid) <= $budget) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        if ($lo <= 0) {
            return 0;
        }

        return $lo * max(1, (int) floor($height * $lo / $width));
    }
}
