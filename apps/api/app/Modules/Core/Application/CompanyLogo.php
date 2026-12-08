<?php

declare(strict_types=1);

namespace App\Modules\Core\Application;

use GdImage;
use Illuminate\Validation\ValidationException;

/**
 * A company logo for documents (D-150): the uploaded file is accepted only as a real PNG or JPEG image (by its content,
 * not its name), decoded, trimmed of its plain margin (the corner colour: transparent or white), scaled to fit 900 × 300 px and written
 * again as PNG — so only pixels are kept: no metadata, no embedded payload, no oversized original.
 */
final class CompanyLogo
{
    public const int MAX_BYTES = 2 * 1024 * 1024;

    private const int MAX_PIXELS = 40_000_000;

    private const int MAX_WIDTH = 900;

    private const int MAX_HEIGHT = 300;

    /** Stored size limit (companies.logo_png CHECK is 512 KiB): a busy image is scaled down until it fits. */
    public const int MAX_STORED = 512 * 1024;

    /** @return array{png: string, width: int, height: int} */
    public static function fromUpload(string $bytes): array
    {
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['logo' => 'Choose a PNG or JPEG image of at most 2 MB.']);
        }
        $info = @getimagesizefromstring($bytes);
        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG], true)) {
            throw ValidationException::withMessages(['logo' => 'The file is not a PNG or JPEG image.']);
        }
        if ($info[0] < 16 || $info[1] < 16 || $info[0] * $info[1] > self::MAX_PIXELS) {
            throw ValidationException::withMessages(['logo' => 'The image must be at least 16 × 16 pixels and at most 40 megapixels.']);
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            throw ValidationException::withMessages(['logo' => 'The image could not be read. Save it again as PNG and retry.']);
        }
        imagepalettetotruecolor($image);
        imagesavealpha($image, true);
        $image = self::trim($image);

        $w = imagesx($image);
        $h = imagesy($image);
        $scale = min(1, self::MAX_WIDTH / $w, self::MAX_HEIGHT / $h);
        if ($scale < 1) {
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $scaled = imagecreatetruecolor($nw, $nh);
            imagealphablending($scaled, false);
            imagesavealpha($scaled, true);
            $clear = imagecolorallocatealpha($scaled, 0, 0, 0, 127);
            if ($clear === false) {
                throw ValidationException::withMessages(['logo' => 'The image could not be processed. Save it again as PNG and retry.']);
            }
            imagefill($scaled, 0, 0, $clear);
            imagecopyresampled($scaled, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $image = $scaled;
        }
        $png = self::png($image);
        // a high-entropy picture can still exceed the stored limit after scaling: shrink it in steps, never store it as is
        for ($i = 0; strlen($png) > self::MAX_STORED && $i < 6; $i++) {
            $image = self::scaled($image, 0.75);
            $png = self::png($image);
        }
        if (strlen($png) > self::MAX_STORED) {
            throw ValidationException::withMessages(['logo' => 'This image is too detailed to store as a logo. Use a simpler logo image (flat colours, few details).']);
        }

        return ['png' => $png, 'width' => imagesx($image), 'height' => imagesy($image)];
    }

    private static function png(GdImage $image): string
    {
        ob_start();
        imagepng($image, null, 9);

        return (string) ob_get_clean();
    }

    private static function scaled(GdImage $image, float $factor): GdImage
    {
        $nw = max(1, (int) round(imagesx($image) * $factor));
        $nh = max(1, (int) round(imagesy($image) * $factor));
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, imagesx($image), imagesy($image));

        return $out;
    }

    /**
     * Cuts the plain margin: the border that has the colour of the corners — transparent or white (a logo exported on a
     * large page). GD's IMG_CROP_TRANSPARENT leaves true-colour images untouched, so the corner rule is used.
     */
    private static function trim(GdImage $image): GdImage
    {
        $cut = imagecropauto($image, IMG_CROP_SIDES);

        return $cut instanceof GdImage && imagesx($cut) >= 8 && imagesy($cut) >= 8 ? $cut : $image;
    }
}
