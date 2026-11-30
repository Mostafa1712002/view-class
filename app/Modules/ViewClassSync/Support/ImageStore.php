<?php

namespace App\Modules\ViewClassSync\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Copies a question image (source URL or inline data: URI) to the public disk.
 * Already-stored files are never fetched again.
 */
final class ImageStore
{
    public const DIR = 'bank-questions/viewclass';

    /** @return array{0: ?string, 1: string} stored path + stored|exists|planned|failed */
    public function store(string $src, bool $dryRun): array
    {
        $path = $this->pathFor($src);
        if (! $path) {
            return [null, 'failed'];
        }
        $disk = Storage::disk('public');
        if ($disk->exists($path)) {
            return [$path, 'exists'];
        }
        if ($dryRun) {
            return [$path, 'planned'];
        }

        try {
            if (str_starts_with($src, 'data:')) {
                $bytes = base64_decode(substr($src, strpos($src, ',') + 1), true);
            } else {
                $response = Http::connectTimeout(5)->timeout(30)->retry([500, 2000], 0, throw: false)->get($src);
                $bytes = $response->successful() && str_starts_with((string) $response->header('Content-Type'), 'image/')
                    ? $response->body() : false;
            }
        } catch (Throwable) {
            $bytes = false;
        }
        if ($bytes === false || $bytes === '') {
            return [null, 'failed'];
        }
        $disk->put($path, $bytes);

        return [$path, 'stored'];
    }

    /** Deterministic local path: keeps the source path under /uploads/, hashes inline images. */
    public function pathFor(string $src): ?string
    {
        if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $src, $m)) {
            return self::DIR.'/inline/'.md5($src).'.'.strtolower($m[1] === 'jpeg' ? 'jpg' : $m[1]);
        }
        if (! preg_match('#^https://[^/]+/uploads/(.+)$#', $src, $m)) {
            return null;
        }
        $rel = preg_replace('#[^A-Za-z0-9._/-]#', '_', urldecode(parse_url($m[1], PHP_URL_PATH) ?? ''));
        $rel = preg_replace('#\.\.+#', '.', $rel);

        return $rel ? self::DIR.'/'.ltrim($rel, '/') : null;
    }
}
