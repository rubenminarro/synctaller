<?php

namespace App\Support;

use GdImage;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Re-codificación de las imágenes subidas (C1, historial 2.118; reglas 6.36): de la imagen se conservan solo los
 * píxeles. Se descartan el EXIF (con el GPS de las fotos del celular), los comentarios y cualquier contenido escondido
 * detrás de una imagen válida. Con GD y `exif`, sin dependencias.
 *
 * 1. `getimagesize` antes de decodificar: solo JPEG, PNG o WEBP de verdad (sin importar la extensión) y hasta
 *    MAX_PIXELS, para que una imagen chica en bytes no ocupe gigas de memoria al decodificarla.
 * 2. Decodifica; si no puede, la rechaza.
 * 3. Achica al lado máximo pedido (fotos) y, en un JPEG, aplica la orientación del EXIF: sin esto, las fotos del
 *    celular quedarían giradas. Se achica antes de rotar, para rotar la imagen chica.
 * 4. Codifica de nuevo en el mismo formato: JPEG y WEBP con calidad 85, PNG con su transparencia.
 */
final class ImageSanitizer
{
    /** Megapíxeles máximos: cualquier cámara de celular actual, y dos copias entran en los 256 MB de PHP-FPM. */
    public const MAX_PIXELS = 25_000_000;

    /** Lado máximo de las fotos de recepción y de diagnóstico: alcanza para ver un detalle con zoom. */
    public const PHOTO_MAX_SIDE = 2560;

    private const QUALITY = 85;

    /** @var array<int, array{extension: string, mime: string}> */
    private const TYPES = [
        IMAGETYPE_JPEG => ['extension' => 'jpg', 'mime' => 'image/jpeg'],
        IMAGETYPE_PNG => ['extension' => 'png', 'mime' => 'image/png'],
        IMAGETYPE_WEBP => ['extension' => 'webp', 'mime' => 'image/webp'],
    ];

    /**
     * La imagen re-codificada como un archivo nuevo, con el mismo nombre original. El archivo temporal se borra al
     * terminar el request.
     *
     * @param  list<int>  $types  tipos aceptados (IMAGETYPE_*); vacío, los tres
     *
     * @throws InvalidArgumentException con el motivo, en español
     */
    public static function sanitize(UploadedFile $file, ?int $maxSide = null, array $types = []): UploadedFile
    {
        ['content' => $content, 'mime' => $mime] = self::recode((string) $file->getRealPath(), $maxSide, $types);

        $path = (string) tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $content);
        app()->terminating(fn () => is_file($path) && @unlink($path));

        return new UploadedFile($path, $file->getClientOriginalName(), $mime, UPLOAD_ERR_OK, true);
    }

    /**
     * @param  list<int>  $types
     * @return array{content: string, mime: string, extension: string}
     *
     * @throws InvalidArgumentException
     */
    public static function recode(string $path, ?int $maxSide = null, array $types = []): array
    {
        $info = @getimagesize($path);
        $accepted = $types === [] ? array_keys(self::TYPES) : $types;

        if ($info === false || ! in_array($info[2], $accepted, true)) {
            throw new InvalidArgumentException('El archivo no es una imagen '.self::names($accepted).' válida.');
        }

        [$width, $height, $type] = $info;

        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            throw new InvalidArgumentException('La imagen es demasiado grande: hasta '.(self::MAX_PIXELS / 1_000_000)
                .' megapíxeles.');
        }

        $image = @imagecreatefromstring((string) file_get_contents($path));

        if (! $image instanceof GdImage) {
            throw new InvalidArgumentException('La imagen está dañada o incompleta y no se puede leer.');
        }

        if ($maxSide !== null) {
            $image = self::limitSize($image, $maxSide);
        }

        if ($type === IMAGETYPE_JPEG) {
            $image = self::orient($image, $path);
        }

        return ['content' => self::encode($image, $type)] + self::TYPES[$type];
    }

    private static function limitSize(GdImage $image, int $maxSide): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);

        if (max($width, $height) <= $maxSide) {
            return $image;
        }

        $scale = $maxSide / max($width, $height);
        $resized = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC);

        return $resized instanceof GdImage ? $resized : $image;
    }

    /**
     * Aplica el `Orientation` del EXIF (1 a 8): las cámaras guardan la foto sin girar y anotan cómo mostrarla.
     */
    private static function orient(GdImage $image, string $path): GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private static function encode(GdImage $image, int $type): string
    {
        ob_start();

        match ($type) {
            IMAGETYPE_JPEG => imagejpeg($image, null, self::QUALITY),
            IMAGETYPE_PNG => self::png($image),
            IMAGETYPE_WEBP => imagewebp($image, null, self::QUALITY),
        };

        return (string) ob_get_clean();
    }

    private static function png(GdImage $image): bool
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return imagepng($image, null, 6);
    }

    /**
     * @param  list<int>  $types
     */
    private static function names(array $types): string
    {
        $names = array_map(fn (int $type) => strtoupper(self::TYPES[$type]['extension']), $types);

        return count($names) === 1 ? $names[0] : implode(', ', array_slice($names, 0, -1)).' o '.end($names);
    }
}
