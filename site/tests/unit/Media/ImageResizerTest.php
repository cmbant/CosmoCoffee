<?php
declare(strict_types=1);

namespace Cosmo\Tests\unit\Media;

use Cosmo\Media\ImageResizer;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('gd')]
final class ImageResizerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cc-img-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    private function image(int $w, int $h, string $type, bool $noisy = false): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefill($im, 0, 0, imagecolorallocate($im, 200, 220, 255));
        imagefilledrectangle($im, 0, 0, intdiv($w, 2), intdiv($h, 4), imagecolorallocate($im, 255, 0, 0)); // red top-left marker
        if ($noisy) {
            for ($i = 0; $i < 20000; $i++) {
                imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), random_int(0, 0xFFFFFF));
            }
        }
        $path = $this->dir . '/img.' . $type;
        match ($type) { 'png' => imagepng($im, $path), 'jpg' => imagejpeg($im, $path, 95), 'gif' => imagegif($im, $path), 'webp' => imagewebp($im, $path) };
        return $path;
    }

    public function testLargePngIsScaledToMaxEdgeKeepingAspect(): void
    {
        $p = $this->image(4000, 1000, 'png');
        $r = (new ImageResizer())->process($p, 'image/png');
        $this->assertTrue($r['changed']);
        $this->assertSame([2000, 500], array_slice(getimagesize($p), 0, 2));
        $this->assertSame('image/png', getimagesize($p)['mime']);
    }

    public function testSmallPngFigureIsKeptByteForByte(): void
    {
        $p = $this->image(800, 600, 'png');
        $before = md5_file($p);
        $r = (new ImageResizer())->process($p, 'image/png');
        $this->assertFalse($r['changed']);
        $this->assertSame($before, md5_file($p));
    }

    public function testJpegIsReencodedAndMetadataDropped(): void
    {
        $p = $this->image(3000, 2000, 'jpg');
        $this->addExifOrientation($p, 1);
        $this->assertStringContainsString('Exif', (string) file_get_contents($p));
        (new ImageResizer())->process($p, 'image/jpeg');
        clearstatcache();
        $this->assertSame([2000, 1333], array_slice(getimagesize($p), 0, 2));
        $this->assertStringNotContainsString('Exif', (string) file_get_contents($p));
    }

    public function testJpegExifOrientationIsApplied(): void
    {
        $p = $this->image(1200, 800, 'jpg');
        $this->addExifOrientation($p, 6); // camera rotated 90° clockwise
        $this->assertSame(6, ImageResizer::jpegOrientation($p));
        $r = (new ImageResizer())->process($p, 'image/jpeg');
        $this->assertSame([800, 1200], [$r['width'], $r['height']]);
        $this->assertSame([800, 1200], array_slice(getimagesize($p), 0, 2));
        // The red marker (originally top-left) is now at the top-right.
        $im = imagecreatefromjpeg($p);
        $green = static fn (int $x, int $y): int => (imagecolorat($im, $x, $y) >> 8) & 0xFF;
        $this->assertLessThan(60, $green(790, 10), 'red marker');
        $this->assertGreaterThan(180, $green(10, 10), 'background');
    }

    /** @return array<string, array{int, string, bool}> EXIF orientation => where the top-left marker ends up */
    public static function orientations(): array
    {
        return [
            '1 normal' => [1, 'TL', false], '2 mirror H' => [2, 'TR', false], '3 rot 180' => [3, 'BR', false],
            '4 mirror V' => [4, 'BL', false], '5 transpose' => [5, 'TL', true], '6 rot 90 CW' => [6, 'TR', true],
            '7 transverse' => [7, 'BR', true], '8 rot 90 CCW' => [8, 'BL', true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('orientations')]
    public function testAllExifOrientations(int $o, string $corner, bool $swapped): void
    {
        $p = $this->image(1200, 800, 'jpg'); // red marker: left half x top quarter (wide)
        $this->addExifOrientation($p, $o);
        $r = (new ImageResizer())->process($p, 'image/jpeg');
        [$w, $h] = $swapped ? [800, 1200] : [1200, 800];
        $this->assertSame([$w, $h], [$r['width'], $r['height']]);
        $im = imagecreatefromjpeg($p);
        $red = static function (int $x, int $y) use ($im): bool {
            $c = imagecolorat($im, $x, $y);
            return (($c >> 16) & 0xFF) > 200 && (($c >> 8) & 0xFF) < 90;
        };
        $x = str_ends_with($corner, 'L') ? 5 : $w - 6;
        $y = str_starts_with($corner, 'T') ? 5 : $h - 6;
        $this->assertTrue($red($x, $y), "marker corner $corner");
        // The marker is wide (w/2 x h/4) before orientation, so tall after a 90 degree turn.
        $inX = str_ends_with($corner, 'L') ? (int) ($w * 0.4) : $w - (int) ($w * 0.4);
        $inY = str_starts_with($corner, 'T') ? (int) ($h * 0.4) : $h - (int) ($h * 0.4);
        $this->assertSame($swapped, $red($x, $inY), 'marker extends along the vertical edge only when turned');
        $this->assertSame(!$swapped, $red($inX, $y), 'marker extends along the horizontal edge only when not turned');
    }

    public function testStaticGifIsConvertedToPngWhenScaled(): void
    {
        $p = $this->image(3000, 300, 'gif');
        $r = (new ImageResizer())->process($p, 'image/gif');
        $this->assertSame('image/png', $r['mime']);
        $this->assertSame('png', $r['ext']);
        $this->assertSame('image/png', getimagesize($p)['mime']);
        $this->assertSame(2000, getimagesize($p)[0]);
    }

    public function testAnimatedGifIsLeftAlone(): void
    {
        $p = $this->dir . '/anim.gif';
        // Minimal 2-frame animated GIF (3000 px wide header so it would otherwise be resized).
        $frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        file_put_contents($p, "GIF89a\xB8\x0B\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF" . $frame . $frame . "\x3B");
        $before = md5_file($p);
        $this->assertTrue(ImageResizer::isAnimatedGif($p));
        $r = (new ImageResizer())->process($p, 'image/gif');
        $this->assertFalse($r['changed']);
        $this->assertSame($before, md5_file($p));
    }

    public function testOversizedResultIsShrunkFurtherToFitByteLimit(): void
    {
        $p = $this->image(1800, 1800, 'png', true);
        $r = (new ImageResizer(2000, 200 * 1024))->process($p, 'image/png');
        clearstatcache();
        $this->assertLessThanOrEqual(200 * 1024, filesize($p));
        $this->assertLessThan(1800, $r['width']);
    }

    public function testGarbageIsRejected(): void
    {
        $p = $this->dir . '/bad.png';
        file_put_contents($p, "\x89PNG\r\n\x1a\nnot really");
        $this->expectException(\RuntimeException::class);
        (new ImageResizer())->process($p, 'image/png');
    }

    /** Insert a minimal big-endian EXIF APP1 segment with the given orientation after SOI. */
    private function addExifOrientation(string $path, int $orientation): void
    {
        $tiff = "MM\x00\x2A\x00\x00\x00\x08" . "\x00\x01" . "\x01\x12\x00\x03\x00\x00\x00\x01" . pack('n', $orientation) . "\x00\x00" . "\x00\x00\x00\x00";
        $app1 = "Exif\x00\x00" . $tiff;
        $d = (string) file_get_contents($path);
        file_put_contents($path, "\xFF\xD8\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1 . substr($d, 2));
    }
}
