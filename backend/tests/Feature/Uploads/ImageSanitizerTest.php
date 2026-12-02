<?php

namespace Tests\Feature\Uploads;

use App\Support\ImageSanitizer;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tests\Concerns\MakesImages;
use Tests\TestCase;

/**
 * Re-codificación de imágenes (C1, historial 2.118; reglas 6.36). Cada test falla si se quita la protección que cubre.
 */
class ImageSanitizerTest extends TestCase
{
    use MakesImages;

    public function test_a_jpeg_loses_its_exif_and_is_turned_upright(): void
    {
        $original = $this->jpegWithExif('foto.jpg', 40, 20, orientation: 6);
        $this->assertStringContainsString(self::EXIF_SECRET, $original->getContent(), 'El EXIF de prueba viaja en el archivo.');
        $this->assertSame(6, exif_read_data($original->getRealPath())['Orientation']);

        $clean = ImageSanitizer::sanitize($original);

        $this->assertStringNotContainsString(self::EXIF_SECRET, $clean->getContent());
        $this->assertStringNotContainsString('Exif', $clean->getContent());
        // Orientación 6: la cámara la guardó acostada; se gira 90° a la derecha y queda parada.
        $this->assertSame([20, 40, IMAGETYPE_JPEG], array_slice(getimagesize($clean->getRealPath()), 0, 3));
        $this->assertSame('foto.jpg', $clean->getClientOriginalName());
    }

    public function test_a_large_photo_is_scaled_down_to_the_maximum_side_before_turning_it(): void
    {
        $clean = ImageSanitizer::sanitize($this->jpegWithExif('foto.jpg', 3000, 1500, orientation: 6), ImageSanitizer::PHOTO_MAX_SIDE);

        $this->assertSame([1280, 2560], array_slice(getimagesize($clean->getRealPath()), 0, 2));

        // Una chica no se agranda.
        $small = ImageSanitizer::sanitize($this->jpegWithExif('chica.jpg', 300, 200), ImageSanitizer::PHOTO_MAX_SIDE);
        $this->assertSame([300, 200], array_slice(getimagesize($small->getRealPath()), 0, 2));
    }

    public function test_a_png_keeps_its_transparency_and_a_webp_stays_webp(): void
    {
        $image = imagecreatetruecolor(20, 20);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 5, 5, 14, 14, (int) imagecolorallocatealpha($image, 30, 120, 200, 0));
        ob_start();
        imagepng($image);
        $png = UploadedFile::fake()->createWithContent('logo.png', (string) ob_get_clean());

        $clean = imagecreatefromstring(ImageSanitizer::sanitize($png)->getContent());

        $this->assertSame(127, imagecolorat($clean, 0, 0) >> 24 & 0x7F, 'El fondo sigue transparente.');
        $this->assertSame(0, imagecolorat($clean, 10, 10) >> 24 & 0x7F, 'El centro sigue opaco.');

        $webp = ImageSanitizer::sanitize(UploadedFile::fake()->image('foto.webp', 30, 20));
        $this->assertSame(IMAGETYPE_WEBP, getimagesize($webp->getRealPath())[2]);
    }

    public function test_a_file_that_is_not_an_image_is_rejected_whatever_its_name(): void
    {
        $this->assertRejected(UploadedFile::fake()->createWithContent('foto.jpg', 'texto que dice ser una foto'),
            'El archivo no es una imagen JPG, PNG o WEBP válida.');

        $this->assertRejected(UploadedFile::fake()->image('foto.gif', 20, 20), 'El archivo no es una imagen JPG, PNG o WEBP válida.');
    }

    public function test_only_the_requested_types_are_accepted(): void
    {
        $this->assertRejected($this->jpegWithExif('favicon.png', 32, 32), 'El archivo no es una imagen PNG válida.', [IMAGETYPE_PNG]);
    }

    public function test_an_image_with_too_many_pixels_is_rejected_without_decoding_it(): void
    {
        // Solo la firma y el encabezado IHDR de un PNG de 10.000 × 10.000: decodificarlo ocuparía unos 400 MB.
        $ihdr = pack('NNCCCCC', 10000, 10000, 8, 6, 0, 0, 0);
        $content = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.$ihdr.pack('N', crc32('IHDR'.$ihdr));

        $this->assertRejected(UploadedFile::fake()->createWithContent('enorme.png', $content),
            'La imagen es demasiado grande: hasta 25 megapíxeles.');
    }

    public function test_a_damaged_image_is_rejected(): void
    {
        $this->assertRejected($this->corruptJpeg(), 'La imagen está dañada o incompleta y no se puede leer.');
    }

    /**
     * @param  list<int>  $types
     */
    private function assertRejected(UploadedFile $file, string $message, array $types = []): void
    {
        try {
            ImageSanitizer::sanitize($file, null, $types);
            $this->fail("Se aceptó {$file->getClientOriginalName()}.");
        } catch (InvalidArgumentException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
