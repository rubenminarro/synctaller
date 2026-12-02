<?php

namespace Tests\Concerns;

use Illuminate\Http\UploadedFile;

/**
 * Imágenes de prueba para la re-codificación (C1, historial 2.118): un JPEG con EXIF real (orientación y una
 * descripción que hace de dato privado, como el GPS de una foto de celular) y uno dañado.
 */
trait MakesImages
{
    /** Texto que viaja en el EXIF: si aparece en el archivo guardado, los metadatos no se quitaron. */
    protected const EXIF_SECRET = 'GPS-SECRETO-25.2637S-57.5759W';

    protected function jpegWithExif(string $name, int $width, int $height, int $orientation = 1): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->jpegWithExifContent($width, $height, $orientation));
    }

    protected function jpegWithExifContent(int $width, int $height, int $orientation = 1): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), $height, (int) imagecolorallocate($image, 200, 30, 30));
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();

        // TIFF little endian con dos entradas en el IFD0: Orientation (SHORT) e ImageDescription (ASCII, fuera del IFD).
        $description = self::EXIF_SECRET."\0";
        $tiff = 'II*'."\0".pack('V', 8)
            .pack('v', 2)
            .pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            .pack('vvVV', 0x010E, 2, strlen($description), 8 + 2 + 2 * 12 + 4)
            .pack('V', 0)
            .$description;
        $payload = "Exif\0\0".$tiff;
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        // Después del APP0 (JFIF) que escribe GD: SOI (2 bytes) + marcador (2) + su largo.
        $app0End = 4 + unpack('n', substr($jpeg, 4, 2))[1];

        return substr($jpeg, 0, $app0End).$app1.substr($jpeg, $app0End);
    }

    /**
     * Un JPEG con encabezado válido y el resto del contenido basura: `getimagesize` lo acepta, decodificarlo no.
     */
    protected function corruptJpeg(string $name = 'danada.jpg'): UploadedFile
    {
        $jpeg = $this->jpegWithExifContent(64, 64);

        return UploadedFile::fake()->createWithContent($name, substr($jpeg, 0, 400).str_repeat("\x00", 2000));
    }
}
