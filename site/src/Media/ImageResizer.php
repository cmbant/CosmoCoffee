<?php
declare(strict_types=1);

namespace Cosmo\Media;

/**
 * Normalises uploaded images (GD): scales down so the longest side is at most MAX_EDGE pixels,
 * applies the JPEG EXIF orientation and re-encodes JPEGs (which drops EXIF metadata such as GPS
 * positions). PNG/WebP/static GIF figures that are already small enough are kept byte-for-byte;
 * animated GIFs are never re-encoded. PDFs and other files are not touched by this class.
 */
final class ImageResizer
{
    public const MAX_EDGE = 2000;
    public const MAX_PIXELS = 25_000_000;   // refuse to decode anything bigger (~100 MB of GD memory)
    public const JPEG_QUALITY = 85;

    public function __construct(private int $maxEdge = self::MAX_EDGE, private int $maxBytes = 4 * 1024 * 1024)
    {
    }

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring');
    }

    /**
     * Process the image file at $path in place.
     * @return array{mime: string, ext: string, width: int, height: int, changed: bool}
     * @throws \RuntimeException with a user-facing message if the image cannot be used
     */
    public function process(string $path, string $mime): array
    {
        $info = @getimagesize($path);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            throw new \RuntimeException('That image could not be read.');
        }
        [$w, $h] = $info;
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mime] ?? null;
        if ($ext === null) {
            throw new \RuntimeException('Unsupported image type.');
        }
        $size = (int) filesize($path);
        $result = ['mime' => $mime, 'ext' => $ext, 'width' => $w, 'height' => $h, 'changed' => false];

        if ($mime === 'image/gif' && self::isAnimatedGif($path)) {
            if ($size > $this->maxBytes) {
                throw new \RuntimeException('Animated GIF too large (max ' . round($this->maxBytes / 1048576, 1) . ' MB).');
            }
            return $result;
        }
        $orientation = $mime === 'image/jpeg' ? self::jpegOrientation($path) : 1;
        $tooBig = max($w, $h) > $this->maxEdge;
        if (!$tooBig && $mime !== 'image/jpeg' && $size <= $this->maxBytes) {
            return $result; // small PNG/WebP/GIF figure: keep exactly as uploaded
        }
        if ($w * $h > self::MAX_PIXELS) {
            throw new \RuntimeException('Image too large (' . $w . '×' . $h . ' pixels); please scale it down first.');
        }
        if (!self::available()) {
            if ($tooBig || $size > $this->maxBytes) {
                throw new \RuntimeException('Image too large (max ' . $this->maxEdge . ' pixels on the longest side).');
            }
            return $result;
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if ($src === false) {
            throw new \RuntimeException('That image could not be read.');
        }
        $src = self::orient($src, $orientation);
        $w = imagesx($src);
        $h = imagesy($src);
        // A static GIF that needs re-encoding becomes a PNG (GIF output is palette-only).
        $outMime = $mime === 'image/gif' ? 'image/png' : $mime;
        $edge = min($this->maxEdge, max($w, $h));
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $scale = $edge / max($w, $h);
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $dst = $src;
            if ($nw !== $w || $nh !== $h) {
                $dst = imagecreatetruecolor($nw, $nh);
                if ($outMime !== 'image/jpeg') {
                    imagealphablending($dst, false);
                    imagesavealpha($dst, true);
                    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
                } else {
                    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
                }
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            } elseif ($outMime !== 'image/jpeg') {
                imagesavealpha($dst, true);
            }
            $bytes = self::encode($dst, $outMime);
            if ($dst !== $src) {
                imagedestroy($dst);
            }
            if (strlen($bytes) <= $this->maxBytes) {
                file_put_contents($path, $bytes);
                imagedestroy($src);
                return ['mime' => $outMime, 'ext' => $outMime === 'image/png' ? 'png' : $ext, 'width' => $nw, 'height' => $nh, 'changed' => true];
            }
            $edge = (int) floor($edge * 0.75);
        }
        imagedestroy($src);
        throw new \RuntimeException('Image too large even after scaling down.');
    }

    private static function encode(\GdImage $im, string $mime): string
    {
        ob_start();
        match ($mime) {
            'image/jpeg' => imagejpeg($im, null, self::JPEG_QUALITY),
            'image/webp' => imagewebp($im, null, 85),
            default => imagepng($im, null, 9),
        };
        return (string) ob_get_clean();
    }

    private static function orient(\GdImage $im, int $o): \GdImage
    {
        // EXIF: 2 mirror H, 3 rot 180, 4 mirror V, 5 transpose, 6 rot 90 CW, 7 transverse, 8 rot 90 CCW.
        // imagerotate() turns counter-clockwise, so "90 CW" is 270.
        if ($o === 2 || $o === 7) {
            imageflip($im, IMG_FLIP_HORIZONTAL);
        } elseif ($o === 4 || $o === 5) {
            imageflip($im, IMG_FLIP_VERTICAL);
        }
        $angle = match ($o) { 3 => 180, 5, 6, 7 => 270, 8 => 90, default => 0 };
        if ($angle !== 0) {
            $r = imagerotate($im, $angle, 0);
            if ($r !== false) {
                imagedestroy($im);
                $im = $r;
            }
        }
        return $im;
    }

    /** EXIF orientation (1-8) from a JPEG's APP1 segment, without needing ext-exif. */
    public static function jpegOrientation(string $path): int
    {
        $d = (string) file_get_contents($path, false, null, 0, 256 * 1024);
        if (!str_starts_with($d, "\xFF\xD8")) {
            return 1;
        }
        $pos = 2;
        $len = strlen($d);
        while ($pos + 4 <= $len && $d[$pos] === "\xFF") {
            $marker = ord($d[$pos + 1]);
            $segLen = unpack('n', substr($d, $pos + 2, 2))[1];
            if ($marker === 0xE1 && substr($d, $pos + 4, 6) === "Exif\0\0") {
                $tiff = $pos + 10;
                $le = substr($d, $tiff, 2) === 'II';
                $u16 = static fn (int $o): int => unpack($le ? 'v' : 'n', substr($d, $o, 2))[1] ?? 0;
                $u32 = static fn (int $o): int => unpack($le ? 'V' : 'N', substr($d, $o, 4))[1] ?? 0;
                if ($tiff + 8 > $len) {
                    return 1;
                }
                $ifd = $tiff + $u32($tiff + 4);
                if ($ifd + 2 > $len) {
                    return 1;
                }
                $n = $u16($ifd);
                for ($i = 0; $i < $n; $i++) {
                    $e = $ifd + 2 + 12 * $i;
                    if ($e + 12 > $len) {
                        break;
                    }
                    if ($u16($e) === 0x0112) {
                        $v = $u16($e + 8);
                        return $v >= 1 && $v <= 8 ? $v : 1;
                    }
                }
                return 1;
            }
            if ($marker === 0xDA || $segLen < 2) {
                break;
            }
            $pos += 2 + $segLen;
        }
        return 1;
    }

    public static function isAnimatedGif(string $path): bool
    {
        $d = (string) file_get_contents($path);
        // Count Graphic Control Extensions followed by an image/extension block: one per frame.
        return preg_match_all('#\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $d) > 1;
    }
}
