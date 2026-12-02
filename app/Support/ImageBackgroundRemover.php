<?php

namespace App\Support;

use GdImage;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ImageBackgroundRemover
{
    private const SUFFIX = '.nobg.png';
    private const MAX_PIXELS = 12_000_000;
    private const MAX_SIDE = 1600;
    private const TRANSPARENT_DISTANCE = 28;
    private const OPAQUE_DISTANCE = 150;

    public static function process(string $diskRelativePath, string $disk = 'public'): ?string
    {
        $source = $input = $output = null;

        try {
            if ($diskRelativePath === '' || self::isProcessed($diskRelativePath)) {
                return null;
            }

            $storage = Storage::disk($disk);
            $source = $storage->readStream($diskRelativePath);
            $input = @tmpfile();
            if (! is_resource($source) || $input === false || @stream_copy_to_stream($source, $input) === false) {
                return null;
            }

            $sourcePath = stream_get_meta_data($input)['uri'];
            $size = @getimagesize($sourcePath);
            if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
                return null;
            }

            [$width, $height, $type] = $size;
            $decode = match ($type) {
                IMAGETYPE_PNG => 'imagecreatefrompng',
                IMAGETYPE_JPEG => 'imagecreatefromjpeg',
                IMAGETYPE_WEBP => 'imagecreatefromwebp',
                default => null,
            };
            if ($decode === null || ! function_exists($decode)) {
                return null;
            }

            $original = @$decode($sourcePath);
            if ($original === false || ! imagepalettetotruecolor($original)) {
                return null;
            }

            $image = $original;
            $scale = self::MAX_SIDE / max($width, $height);
            if ($scale < 1) {
                $image = imagescale($original, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
                if ($image === false) {
                    return null;
                }
            }

            if ($type !== IMAGETYPE_JPEG && self::hasTransparency($original)) {
                return null;
            }
            unset($original);

            $palette = self::backgroundPalette($image);
            if ($palette === []) {
                return null;
            }

            self::removeBackground($image, $palette);

            $output = @tmpfile();
            if ($output === false || ! @imagepng($image, $output) || ftell($output) === 0 || ! rewind($output)) {
                return null;
            }

            $processedPath = $diskRelativePath . self::SUFFIX;

            return $storage->put($processedPath, $output) ? $processedPath : null;
        } catch (Throwable) {
            return null;
        } finally {
            foreach ([$source, $input, $output] as $stream) {
                if (is_resource($stream)) {
                    @fclose($stream);
                }
            }
        }
    }

    public static function originalOf(string $path): string
    {
        return self::isProcessed($path) ? substr($path, 0, -strlen(self::SUFFIX)) : $path;
    }

    public static function isProcessed(string $path): bool
    {
        return str_ends_with($path, self::SUFFIX);
    }

    private static function hasTransparency(GdImage $image): bool
    {
        // Check the original pixels since resampling can erase isolated transparent pixels.
        $width = imagesx($image);
        $height = imagesy($image);
        $frame = self::frameThickness($width, $height);
        $transparentColor = imagecolortransparent($image);
        $limit = $width * $height * 0.01;
        $transparent = 0;

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorat($image, $x, $y);
                if (($pixel >> 24) === 0 && $pixel !== $transparentColor) {
                    continue;
                }

                if ($x < $frame || $x >= $width - $frame || $y < $frame || $y >= $height - $frame || ++$transparent > $limit) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function backgroundPalette(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $frame = self::frameThickness($width, $height);
        $borderPixels = $candidates = 0;
        $buckets = [];

        for ($y = 0; $y < $height; $y++) {
            $middleRow = $y >= $frame && $y < $height - $frame;
            for ($x = 0; $x < $width; $x++) {
                if ($middleRow && $x === $frame && $x < $width - $frame) {
                    $x = $width - $frame;
                }

                $borderPixels++;
                $pixel = imagecolorat($image, $x, $y);
                $r = ($pixel >> 16) & 255;
                $g = ($pixel >> 8) & 255;
                $b = $pixel & 255;
                $min = min($r, $g, $b);
                if ($min < 150 || max($r, $g, $b) - $min > 30) {
                    continue;
                }

                $candidates++;
                $bucket = $pixel & 0xf8f8f8;
                $buckets[$bucket] ??= [0, 0, 0, 0];
                $buckets[$bucket][0]++;
                $buckets[$bucket][1] += $r;
                $buckets[$bucket][2] += $g;
                $buckets[$bucket][3] += $b;
            }
        }

        if ($candidates / $borderPixels < 0.60) {
            return [];
        }

        usort($buckets, fn (array $a, array $b) => $b[0] <=> $a[0]);
        $palette = [[255, 255, 255]];
        foreach ($buckets as [$count, $red, $green, $blue]) {
            $r = (int) round($red / $count);
            $g = (int) round($green / $count);
            $b = (int) round($blue / $count);
            foreach ($palette as [$bgR, $bgG, $bgB]) {
                if (self::distanceSquared($r, $g, $b, $bgR, $bgG, $bgB) <= 12 ** 2) {
                    continue 2;
                }
            }

            $palette[] = [$r, $g, $b];
            if (count($palette) === 4) {
                break;
            }
        }

        return $palette;
    }

    private static function frameThickness(int $width, int $height): int
    {
        return max(2, (int) round(min($width, $height) * 0.02));
    }

    private static function removeBackground(GdImage $image, array $palette): void
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $width = imagesx($image);
        $height = imagesy($image);

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $pixel = imagecolorat($image, $x, $y);
                $r = ($pixel >> 16) & 255;
                $g = ($pixel >> 8) & 255;
                $b = $pixel & 255;
                $min = min($r, $g, $b);
                if ($min >= 235 && max($r, $g, $b) - $min <= 20) {
                    imagesetpixel($image, $x, $y, 127 << 24);
                    continue;
                }

                $distanceSquared = PHP_INT_MAX;
                foreach ($palette as [$red, $green, $blue]) {
                    $distance = self::distanceSquared($r, $g, $b, $red, $green, $blue);
                    if ($distance < $distanceSquared) {
                        $distanceSquared = $distance;
                        [$bgR, $bgG, $bgB] = [$red, $green, $blue];
                    }
                    if ($distanceSquared <= self::TRANSPARENT_DISTANCE ** 2) {
                        break;
                    }
                }

                if ($distanceSquared <= self::TRANSPARENT_DISTANCE ** 2) {
                    imagesetpixel($image, $x, $y, 127 << 24);
                } elseif ($distanceSquared < self::OPAQUE_DISTANCE ** 2) {
                    $opacity = (sqrt($distanceSquared) - self::TRANSPARENT_DISTANCE) / (self::OPAQUE_DISTANCE - self::TRANSPARENT_DISTANCE);
                    $alpha = max($pixel >> 24, (int) round(127 * (1 - $opacity)));
                    $r = self::unmix($r, $bgR, $opacity);
                    $g = self::unmix($g, $bgG, $opacity);
                    $b = self::unmix($b, $bgB, $opacity);
                    imagesetpixel($image, $x, $y, ($alpha << 24) | ($r << 16) | ($g << 8) | $b);
                }
            }
        }
    }

    private static function distanceSquared(int $r, int $g, int $b, int $bgR, int $bgG, int $bgB): int
    {
        return ($r - $bgR) ** 2 + ($g - $bgG) ** 2 + ($b - $bgB) ** 2;
    }

    private static function unmix(int $channel, int $background, float $opacity): int
    {
        return (int) round(max(0, min(255, $background + ($channel - $background) / $opacity)));
    }
}
