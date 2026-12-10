<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Question and answer text is either plain or HTML. HTML starts with MARK, so the format
 * travels with the string into exams, answers and copies; anything else is escaped.
 */
final class RichText
{
    public const MARK = '<!--rich-->';

    public static function isRich(?string $value): bool
    {
        return str_starts_with($value ?? '', self::MARK);
    }

    /** A literal marker in a plain submission must stay visible as text. */
    public static function fromPlain(?string $value): string
    {
        return self::isRich($value) ? ' '.$value : ($value ?? '');
    }

    /** Sanitize again because copied or imported strings can carry the marker. */
    public static function html(?string $value): string
    {
        return self::isRich($value)
            ? '<div class="rich-content">'.self::toEditor($value).'</div>'
            : nl2br(e($value ?? ''));
    }

    public static function plain(?string $value): string
    {
        return self::isRich($value) ? self::text(self::fragment(self::toEditor($value))) : ($value ?? '');
    }

    public static function excerpt(?string $value, int $limit): string
    {
        return Str::limit(self::normalize(self::plain($value)), $limit);
    }

    public static function firstImage(?string $value): ?string
    {
        return self::isRich($value)
            ? self::fragment(self::toEditor($value))->getElementsByTagName('img')->item(0)?->getAttribute('src')
            : null;
    }

    public static function toEditor(?string $value, ?string $imagePath = null): string
    {
        $image = $imagePath === null ? '' : '<p><img src="'.e(self::imageUrl($imagePath)).'"></p>';
        if (self::isRich($value)) {
            return $image.self::serialize(self::clean(substr($value, strlen(self::MARK))));
        }

        $body = preg_replace_callback('/ {2,}/', fn ($match) => str_repeat('&nbsp;', strlen($match[0])), e($value ?? ''));

        return $image.($body === '' ? '' : '<p>'.preg_replace('/\R/u', '<br>', $body).'</p>');
    }

    /** Keep plain storage when the editor only adds line breaks and paragraphs. */
    public static function fromEditor(?string $html, ?string $old = null, bool $rejectForeignImages = false): string
    {
        $root = self::clean($html, $rejectForeignImages);
        $text = self::text($root);
        if (self::normalize($text) === '' && ! $root->getElementsByTagName('img')->length
            && ! $root->getElementsByTagName('table')->length) {
            return $old !== null && self::normalize($old) === '' ? $old : '';
        }
        if (self::isSimple($root)) {
            return $old !== null && ! self::isRich($old) && self::normalize($old) === self::normalize($text)
                ? $old
                : self::fromPlain(trim($text));
        }

        return self::MARK.preg_replace_callback(
            '~(<pre\b[^>]*>.*?</pre>)|[\r\n]+~s',
            fn ($match) => $match[1] ?? ' ',
            self::serialize($root)
        );
    }

    /** Preserve the attachment representation used by the old form. */
    public static function splitLeadingImage(string $value): array
    {
        if (! self::isRich($value)) {
            return [$value, null];
        }

        $root = self::fragment(self::toEditor($value));
        $images = $root->getElementsByTagName('img');
        $image = $images->item(0);
        if ($images->length !== 1 || ! $image) {
            return [$value, null];
        }

        $first = $root->firstChild;
        while ($first instanceof DOMText && self::normalize($first->data) === '') {
            $first = $first->nextSibling;
        }
        if ($first !== $image && (! $first instanceof DOMElement || ! in_array($first->tagName, ['p', 'div'], true)
            || $first->hasAttributes() || $image->parentNode !== $first || self::normalize($first->textContent) !== ''
            || $first->getElementsByTagName('*')->length !== 1)) {
            return [$value, null];
        }

        $path = self::imagePath($image->getAttribute('src'));
        // Editors can add an empty alt. Keep meaningful alt text, including formulas.
        if ($image->getAttribute('alt') === '') {
            $image->removeAttribute('alt');
        }
        $attributes = array_map(fn ($attr) => $attr->name, iterator_to_array($image->attributes));
        if ($path === null || $image->getAttribute('alt') !== '' || array_diff($attributes, ['src', 'alt', 'width', 'height'])) {
            return [$value, null];
        }
        if ($image->hasAttribute('width') || $image->hasAttribute('height')) {
            $disk = Storage::disk('public');
            $size = $disk->exists($path) ? @getimagesizefromstring($disk->get($path)) : false;
            if (! $size || ($image->hasAttribute('width') && $image->getAttribute('width') !== (string) $size[0])
                || ($image->hasAttribute('height') && $image->getAttribute('height') !== (string) $size[1])) {
                return [$value, null];
            }
        }

        $root->removeChild($first);

        if (! self::isSimple($root)) {
            return [$value, null];
        }
        $text = self::text($root);

        return [self::normalize($text) === '' ? '' : self::fromPlain($text), $path];
    }

    public static function append(string $value, string $suffix): string
    {
        return self::isRich($value) ? self::MARK.self::toEditor($value).'<p>'.e($suffix).'</p>' : $value.$suffix;
    }

    private static function clean(?string $html, bool $rejectForeignImages = false): DOMElement
    {
        $root = self::fragment(HtmlSanitizer::clean($html));
        foreach (iterator_to_array($root->getElementsByTagName('img')) as $image) {
            $path = self::imagePath($image->getAttribute('src'));
            if ($path !== null) {
                $image->setAttribute('src', self::imageUrl($path));
            } elseif ($rejectForeignImages) {
                throw new InvalidArgumentException('Invalid question image source.');
            } else {
                $image->parentNode->removeChild($image);
            }
        }

        return $root;
    }

    private static function imagePath(string $src): ?string
    {
        $url = parse_url($src);
        if ($url === false || isset($url['query']) || isset($url['fragment'])) {
            return null;
        }
        if ((isset($url['scheme']) || isset($url['host'])) && (! in_array(strtolower($url['scheme'] ?? ''), ['http', 'https'], true)
            || strcasecmp($url['host'] ?? '', (string) parse_url(config('app.url'), PHP_URL_HOST)) !== 0)) {
            return null;
        }
        $path = rawurldecode($url['path'] ?? '');

        return str_starts_with($path, '/storage/') && strlen($path) > 9 && ! str_contains($path, '..')
            && ! preg_match('/[\\\\\\x00-\\x1f\\x7f]/', $path) ? substr($path, 9) : null;
    }

    private static function imageUrl(string $path): string
    {
        return '/storage/'.implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    private static function fragment(string $html): DOMElement
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML('<?xml encoding="UTF-8"><div>'.$html.'</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);

        return $dom->documentElement;
    }

    private static function serialize(DOMElement $root): string
    {
        $html = '';
        foreach ($root->childNodes as $node) {
            $html .= $root->ownerDocument->saveHTML($node);
        }

        return $html;
    }

    private static function isSimple(DOMElement $root): bool
    {
        foreach ($root->getElementsByTagName('*') as $element) {
            if ($element->hasAttributes() || ! in_array($element->tagName, ['p', 'div', 'br'], true)) {
                return false;
            }
        }

        return true;
    }

    private static function text(DOMNode $node): string
    {
        $text = '';
        $separator = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                // The editor puts line breaks between tags; in HTML they are only spaces.
                $data = preg_replace('/[ \t]*[\r\n][ \t\r\n]*/', ' ', $child->data);
                if ($text === '' || $separator === "\n" || str_ends_with($text, "\n")) {
                    $data = ltrim($data, ' ');
                }
                if ($data === '') {
                    continue;
                }
                $text .= $separator.str_replace("\u{00a0}", ' ', $data);
                $separator = '';
            } elseif ($child instanceof DOMElement) {
                $tag = $child->tagName;
                $block = in_array($tag, ['p', 'div', 'li', 'ul', 'ol', 'blockquote', 'pre', 'hr', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'caption', 'figure', 'figcaption', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true);
                $text .= ($block && $text !== '' ? "\n" : $separator).($tag === 'br' ? "\n" : self::text($child));
                $separator = $block ? "\n" : (in_array($tag, ['td', 'th'], true) ? ' ' : '');
            }
        }

        return $text;
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text) ?? $text);
    }
}
