<?php

namespace App\Support;

class ResizedImage
{
    /**
     * Intrinsic dimensions cache for the current request.
     *
     * @var array<string, array{0:int,1:int}|null>
     */
    private static $dimensionsCache = [];

    /**
     * URL of a resized copy of an uploaded image (generated & cached on the server).
     */
    public static function url($path, $width = 800)
    {
        $path = ltrim((string) $path, '/');

        if ($path === '') {
            return asset('placeholder.webp');
        }

        return url('/system/image/' . $path) . '?w=' . $width;
    }

    /**
     * srcset attribute value for the given widths.
     */
    public static function srcset($path, $widths = [480, 800, 1200])
    {
        $path = ltrim((string) $path, '/');

        if ($path === '') {
            return '';
        }

        $parts = [];
        foreach ($widths as $width) {
            $parts[] = url('/system/image/' . $path) . '?w=' . $width . ' ' . $width . 'w';
        }

        return implode(', ', $parts);
    }

    /**
     * [width, height] of the original file, or null when unavailable.
     *
     * @return array{0:int,1:int}|null
     */
    public static function dimensions($path)
    {
        $path = ltrim((string) $path, '/');

        if ($path === '' || $path === 'uploads/meta_image/') {
            return null;
        }

        if (array_key_exists($path, self::$dimensionsCache)) {
            return self::$dimensionsCache[$path];
        }

        $full = public_path($path);
        $size = is_file($full) ? @getimagesize($full) : false;

        return self::$dimensionsCache[$path] = $size ? [$size[0], $size[1]] : null;
    }
}
