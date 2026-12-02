<?php

namespace App\Modules\Certificates\Support;

final class CertificateLayout
{
    public const IMAGE_KEYS = ['school_logo', 'platform_logo', 'extra_logo', 'signature', 'stamp'];

    public const PLACEHOLDERS = ['student_name', 'school', 'grade', 'date', 'manager', 'agent', 'complex_manager', 'signer_name'];

    public static function presets(): array
    {
        $classic = [
            'header' => self::element(false, 68, 5, 25, 14, align: 'right'),
            'title' => self::element(true, 10, 21, 80, 42, '#20513e', bold: true),
            'intro' => self::element(true, 10, 36, 80, 19),
            'recipient' => self::element(true, 12, 44, 76, 31, '#20513e', bold: true),
            'body' => self::element(true, 10, 56, 80, 19),
            'closing' => self::element(true, 10, 72, 80, 17),
            'school_name' => self::element(false, 20, 16, 60, 16),
            'date' => self::element(false, 6, 92, 26, 13, align: 'left'),
            'signatories' => self::element(true, 12, 82, 76, 16),
            'school_logo' => self::element(true, 46, 4, 8),
            'platform_logo' => self::element(false, 57, 4, 8),
            'extra_logo' => self::element(false, 36, 4, 8),
            'signature' => self::element(false, 26, 76, 10),
            'stamp' => self::element(true, 46, 82, 8),
        ];

        $texts = [
            'header' => '',
            'intro' => 'يسر إدارة {school} أن تتقدم بالشكر والتقدير',
            'name_prefix' => 'للأستاذ /',
            'closing' => 'مع خالص الشكر والتقدير',
            'date_prefix' => 'حرر في',
        ];

        $manager = ['title' => 'مدير المدرسة', 'name' => '{manager}'];
        $agent = ['title' => 'وكيل المدرسة', 'name' => '{agent}'];

        return [
            'classic' => [
                'preset' => 'classic',
                'watermark' => false,
                'elements' => $classic,
                'texts' => $texts,
                'signatories' => [['title' => 'وكيل الشؤون التعليمية', 'name' => '{agent}'], $manager],
            ],
            'side_banner' => [
                'preset' => 'side_banner',
                'watermark' => false,
                'elements' => array_replace($classic, [
                    'school_logo' => self::element(true, 6, 5, 9),
                    'title' => self::element(true, 71, 12, 25, 36, '#ffffff', 'right', true),
                    'intro' => self::element(true, 5, 31, 63, 19),
                    'recipient' => self::element(true, 5, 41, 63, 30, '#a32126', bold: true),
                    'body' => self::element(true, 5, 53, 63, 18),
                    'closing' => self::element(true, 5, 72, 63, 17),
                    'signatories' => self::element(true, 5, 82, 63, 16),
                    'stamp' => self::element(false, 79, 76, 10),
                ]),
                'texts' => $texts,
                'signatories' => [$agent, $manager],
            ],
            'official' => [
                'preset' => 'official',
                'watermark' => false,
                'elements' => array_replace($classic, [
                    'header' => self::element(true, 67, 5, 28, 15, align: 'right'),
                    'school_logo' => self::element(true, 51, 5, 9),
                    'extra_logo' => self::element(true, 40, 5, 9),
                    'title' => self::element(true, 5, 8, 33, 36, '#20513e', bold: true),
                    'intro' => self::element(true, 13, 28, 74, 19),
                    'recipient' => self::element(true, 10, 38, 83, 28, '#20513e', 'right', true),
                    'body' => self::element(true, 10, 50, 83, 18, align: 'right'),
                    'closing' => self::element(true, 10, 69, 83, 17, align: 'right'),
                    'signatories' => self::element(true, 12, 80, 83, 15),
                    'stamp' => self::element(true, 5, 83, 7),
                ]),
                'texts' => array_replace($texts, [
                    'header' => "المملكة العربية السعودية\nوزارة التعليم\nالإدارة العامة للتعليم بمنطقة الرياض\nمكتب التعليم بالعزيزية",
                ]),
                'signatories' => [
                    ['title' => 'المشرف التربوي', 'name' => ''],
                    ['title' => 'قائد المدرسة', 'name' => '{manager}'],
                    ['title' => 'مدير المجمع', 'name' => '{complex_manager}'],
                    ['title' => 'مدير مكتب التعليم', 'name' => ''],
                    ['title' => 'المدير العام', 'name' => ''],
                ],
            ],
            'floral' => [
                'preset' => 'floral',
                'watermark' => false,
                'elements' => array_replace($classic, [
                    'school_logo' => self::element(true, 7, 7, 8),
                    'extra_logo' => self::element(true, 16, 7, 8),
                    'title' => self::element(true, 25, 13, 50, 41, '#713d60', bold: true),
                    'intro' => self::element(true, 10, 30, 80, 19),
                    'recipient' => self::element(true, 10, 39, 80, 28, '#713d60', bold: true),
                    'body' => self::element(true, 10, 51, 80, 18),
                    'closing' => self::element(true, 10, 68, 80, 17),
                    'signatories' => self::element(true, 11, 79, 78, 16),
                    'date' => self::element(true, 8, 91, 32, 13, align: 'left'),
                    'stamp' => self::element(false, 46, 84, 8),
                ]),
                'texts' => array_replace($texts, ['name_prefix' => 'لوالدة الطالبة : {student_name} من الصف : {grade}']),
                'signatories' => [
                    ['title' => 'الموجهة الطلابية', 'name' => ''],
                    ['title' => 'وكيلة القسم', 'name' => '{agent}'],
                    ['title' => 'مديرة المدرسة', 'name' => '{manager}'],
                ],
            ],
        ];
    }

    public static function sanitize(mixed $input): ?array
    {
        if (! is_array($input)) {
            return null;
        }

        $presets = self::presets();
        $preset = $input['preset'] ?? null;
        if (! is_string($preset) || (! isset($presets[$preset]) && $preset !== 'custom')) {
            $preset = 'classic';
        }

        $layout = $presets[$preset] ?? $presets['classic'];
        $layout['preset'] = $preset;
        $layout['watermark'] = self::boolean($input['watermark'] ?? null, $layout['watermark']);
        $elements = is_array($input['elements'] ?? null) ? $input['elements'] : [];
        foreach ($layout['elements'] as $key => &$element) {
            $source = $elements[$key] ?? null;
            if (! is_array($source)) {
                continue;
            }

            foreach (['x', 'y', 'w', 'size'] as $field) {
                $number = $source[$field] ?? null;
                if (is_numeric($number) && is_finite((float) $number)) {
                    $element[$field] = max($field === 'size' ? 6 : 0, min($field === 'size' ? 96 : 100, $number + 0));
                }
            }
            foreach (['show', 'bold'] as $field) {
                $element[$field] = self::boolean($source[$field] ?? null, $element[$field]);
            }

            $color = $source['color'] ?? null;
            if (is_string($color) && preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) {
                $element['color'] = $color;
            }
            if (in_array($source['align'] ?? null, ['right', 'center', 'left'], true)) {
                $element['align'] = $source['align'];
            }
        }
        unset($element);

        $texts = is_array($input['texts'] ?? null) ? $input['texts'] : [];
        foreach ($layout['texts'] as $key => $default) {
            $layout['texts'][$key] = self::text($texts[$key] ?? null, 500, $default);
        }

        if (is_array($input['signatories'] ?? null)) {
            $layout['signatories'] = [];
            foreach (array_slice($input['signatories'], 0, 5) as $slot) {
                if (is_array($slot)) {
                    $layout['signatories'][] = [
                        'title' => self::text($slot['title'] ?? null, 120),
                        'name' => self::text($slot['name'] ?? null, 120),
                    ];
                }
            }
        }

        return $layout;
    }

    private static function element(bool $show, int $x, int $y, int $w, int $size = 18, string $color = '#222222', string $align = 'center', bool $bold = false): array
    {
        return compact('show', 'x', 'y', 'w', 'size', 'color', 'align', 'bold');
    }

    private static function boolean(mixed $value, bool $default): bool
    {
        return match ($value) {
            true, 1, '1' => true,
            false, 0, '0' => false,
            default => $default,
        };
    }

    private static function text(mixed $value, int $limit, string $default = ''): string
    {
        return is_string($value) ? mb_substr(strip_tags($value), 0, $limit) : $default;
    }
}
