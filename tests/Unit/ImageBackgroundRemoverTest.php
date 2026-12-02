<?php

namespace Tests\Unit;

use App\Support\ImageBackgroundRemover;
use GdImage;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Storage;

class ImageBackgroundRemoverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_white_background_is_removed_and_red_ink_and_original_are_preserved(): void
    {
        $path = 'schools/stamps/disc.png';
        $image = imagecreatetruecolor(64, 64);
        imagefill($image, 0, 0, 0xffffff);
        imagefilledellipse($image, 32, 32, 32, 32, 0xe82020);
        imagesetpixel($image, 32, 15, 0xffd7d7);
        $this->storePng($path, $image);
        $original = Storage::disk('public')->get($path);

        $processed = ImageBackgroundRemover::process($path);
        $this->assertSame($path . '.nobg.png', $processed);
        $this->assertTrue(ImageBackgroundRemover::isProcessed($processed));
        $this->assertSame($path, ImageBackgroundRemover::originalOf($processed));
        $this->assertSame($original, Storage::disk('public')->get($path));

        $result = $this->loadPng($processed);
        $this->assertSame(127, $this->pixel($result, 0, 0)['alpha']);
        $ink = $this->pixel($result, 32, 32);
        $this->assertSame(0, $ink['alpha']);
        $this->assertGreaterThan(200, $ink['red']);
        $this->assertLessThan(60, $ink['green']);
        $this->assertLessThan(60, $ink['blue']);

        $edge = $this->pixel($result, 32, 15);
        $this->assertGreaterThan(0, $edge['alpha']);
        $this->assertLessThan(127, $edge['alpha']);
        $this->assertSame(255, $edge['red']);
        $this->assertLessThan(190, $edge['green']);
        $this->assertLessThan(190, $edge['blue']);
    }

    public function test_both_checkerboard_tones_are_removed_and_blue_ink_stays_opaque(): void
    {
        $this->assertCheckerboardRemoved(imagecreatetruecolor(64, 64));
    }

    public function test_a_16_color_palette_checkerboard_is_handled(): void
    {
        $image = imagecreate(64, 64);
        for ($gray = 0; $gray < 13; $gray++) {
            imagecolorallocate($image, $gray, $gray, $gray);
        }

        $this->assertCheckerboardRemoved($image);
    }

    public function test_an_rgba_image_with_a_transparent_border_is_untouched(): void
    {
        $image = imagecreatetruecolor(64, 64);
        imagealphablending($image, false);
        imagefill($image, 0, 0, 0x7fffffff);
        imagefilledrectangle($image, 20, 20, 44, 44, 0x112244);

        $this->assertSkipped($image);
    }

    public function test_an_image_with_more_than_one_percent_transparency_inside_is_untouched(): void
    {
        $image = imagecreatetruecolor(64, 64);
        imagealphablending($image, false);
        imagefill($image, 0, 0, 0xffffff);
        imagefilledrectangle($image, 20, 20, 26, 26, 0x40ffffff);

        $this->assertSkipped($image);
    }

    public function test_a_dark_background_is_untouched(): void
    {
        $image = imagecreatetruecolor(64, 64);
        imagefill($image, 0, 0, 0x333333);

        $this->assertSkipped($image);
    }

    public function test_output_is_downscaled_to_a_longest_side_of_1600_pixels(): void
    {
        $path = 'wide.png';
        $image = imagecreatetruecolor(2000, 100);
        imagefill($image, 0, 0, 0xd3d3d3);
        $this->storePng($path, $image);

        $processed = ImageBackgroundRemover::process($path);
        $this->assertNotNull($processed);
        $result = $this->loadPng($processed);
        $this->assertSame(1600, imagesx($result));
        $this->assertSame(80, imagesy($result));
        $this->assertSame(127, $this->pixel($result, 0, 0)['alpha']);
    }

    private function assertCheckerboardRemoved(GdImage $image): void
    {
        $white = imagecolorallocate($image, 255, 255, 255);
        $gray = imagecolorallocate($image, 204, 204, 204);
        $blue = imagecolorallocate($image, 14, 32, 230);
        for ($y = 0; $y < 64; $y += 16) {
            for ($x = 0; $x < 64; $x += 16) {
                $color = intdiv($x + $y, 16) % 2 === 0 ? $white : $gray;
                imagefilledrectangle($image, $x, $y, $x + 15, $y + 15, $color);
            }
        }
        imagefilledrectangle($image, 20, 20, 42, 26, $blue);
        imagefilledrectangle($image, 28, 27, 34, 44, $blue);
        $path = 'checker.png';
        $this->storePng($path, $image);
        $this->assertSame(imageistruecolor($image), imageistruecolor($this->loadPng($path)));

        $processed = ImageBackgroundRemover::process($path);
        $this->assertNotNull($processed);
        $result = $this->loadPng($processed);
        $this->assertSame(127, $this->pixel($result, 8, 8)['alpha']);
        $this->assertSame(127, $this->pixel($result, 24, 8)['alpha']);
        $this->assertSame(['red' => 14, 'green' => 32, 'blue' => 230, 'alpha' => 0], $this->pixel($result, 30, 30));
    }

    private function assertSkipped(GdImage $image): void
    {
        $path = 'original.png';
        $this->storePng($path, $image);
        $storage = Storage::disk('public');
        $original = $storage->get($path);

        $this->assertNull(ImageBackgroundRemover::process($path));
        $this->assertSame($original, $storage->get($path));
        $storage->assertMissing($path . '.nobg.png');
    }

    private function storePng(string $path, GdImage $image): void
    {
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $this->assertTrue(Storage::disk('public')->put($path, ob_get_clean()));
    }

    private function loadPng(string $path): GdImage
    {
        return imagecreatefrompng(Storage::disk('public')->path($path));
    }

    private function pixel(GdImage $image, int $x, int $y): array
    {
        return imagecolorsforindex($image, imagecolorat($image, $x, $y));
    }
}
