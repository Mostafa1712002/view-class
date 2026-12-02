<?php

namespace Tests\Unit;

use App\Modules\Certificates\Support\CertificateLayout;
use PHPUnit\Framework\TestCase;

class CertificateLayoutTest extends TestCase
{
    public function test_it_keeps_only_supported_layout_keys_and_values(): void
    {
        $layout = CertificateLayout::sanitize([
            'preset' => 'official',
            'watermark' => true,
            'unexpected' => 'ignored',
            'elements' => [
                'unlisted' => ['show' => true],
                'title' => [
                    'x' => -5,
                    'y' => '101.5',
                    'w' => 250,
                    'size' => 2,
                    'color' => 'red;}body{',
                    'align' => 'justify',
                    'bold' => false,
                    'style' => 'ignored',
                ],
                'recipient' => ['size' => 120, 'color' => '#aBc123'],
            ],
            'texts' => ['header' => '<b>ترويسة</b>', 'intro' => str_repeat('أ', 510), 'unexpected' => 'ignored'],
            'signatories' => array_fill(0, 6, ['title' => '<i>مدير</i>', 'name' => str_repeat('أ', 121), 'extra' => 'ignored']),
        ]);

        $defaults = CertificateLayout::presets()['official'];
        $this->assertTrue($layout['watermark']);
        $this->assertArrayNotHasKey('unexpected', $layout);
        $this->assertArrayNotHasKey('unlisted', $layout['elements']);
        $this->assertSame(array_replace($defaults['elements']['title'], [
            'x' => 0, 'y' => 100, 'w' => 100, 'size' => 6, 'bold' => false,
        ]), $layout['elements']['title']);
        $this->assertSame(96, $layout['elements']['recipient']['size']);
        $this->assertSame('#aBc123', $layout['elements']['recipient']['color']);
        $this->assertSame($defaults['elements']['header'], $layout['elements']['header']);
        $this->assertSame('ترويسة', $layout['texts']['header']);
        $this->assertSame(str_repeat('أ', 500), $layout['texts']['intro']);
        $this->assertArrayNotHasKey('unexpected', $layout['texts']);
        $this->assertSame(array_fill(0, 5, ['title' => 'مدير', 'name' => str_repeat('أ', 120)]), $layout['signatories']);
    }

    public function test_every_preset_passes_through_unchanged(): void
    {
        $presets = CertificateLayout::presets();
        $this->assertSame(['classic', 'side_banner', 'official', 'floral'], array_keys($presets));

        foreach ($presets as $name => $preset) {
            $this->assertSame($preset, CertificateLayout::sanitize($preset), $name);
        }
    }

    public function test_invalid_input_and_custom_layout_defaults(): void
    {
        $this->assertNull(CertificateLayout::sanitize(null));
        $this->assertNull(CertificateLayout::sanitize('classic'));
        $this->assertSame('classic', CertificateLayout::sanitize(['preset' => ['invalid']])['preset']);
        $custom = CertificateLayout::sanitize(['preset' => 'custom', 'signatories' => []]);
        $this->assertSame('custom', $custom['preset']);
        $this->assertSame([], $custom['signatories']);
    }
}
