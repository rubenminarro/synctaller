<?php

namespace Tests\Feature\Http;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * El disco `local` no se sirve por HTTP (deuda #14, historial 2.130): con `serve` activo, Laravel registra
 * `GET` y `PUT storage/{path}` con URL firmada, sin permisos, taller ni auditoría.
 */
class LocalDiskNotServedTest extends TestCase
{
    public function test_local_disk_is_not_served(): void
    {
        $this->assertFalse(config('filesystems.disks.local.serve'));
        $this->assertFalse(Route::has('storage.local'));
        $this->assertFalse(Route::has('storage.local.upload'));
    }

    public function test_storage_paths_do_not_reach_the_local_disk(): void
    {
        // Con `serve` activo, estos pedidos llegarían a la ruta del disco y responderían 403 por la firma.
        $this->get('/storage/archivo.txt')->assertNotFound();
        $this->put('/storage/archivo.txt')->assertNotFound();
    }
}
