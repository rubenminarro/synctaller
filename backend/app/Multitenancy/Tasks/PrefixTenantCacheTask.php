<?php

namespace App\Multitenancy\Tasks;

use Spatie\Multitenancy\Contracts\IsTenant;
use Spatie\Multitenancy\Tasks\PrefixCacheTask;

/**
 * Prefijo de cache por taller con separador: `tenant:{id}:` (§3.6 de la especificación).
 *
 * El prefijo del paquete es `tenant_id_{id}` sin separador, así que la clave `0abc` del taller 1 y la clave `abc` del
 * taller 10 terminan siendo la misma (`tenant_id_10abc`). Pasa con cualquier clave que empiece con un dígito, como
 * los hashes hexadecimales del limitador de intentos.
 */
class PrefixTenantCacheTask extends PrefixCacheTask
{
    public function makeCurrent(IsTenant $tenant): void
    {
        $this->setCachePrefix("tenant:{$tenant->getKey()}:");
    }

    /**
     * Cambia el prefijo en el mismo store en lugar de crear uno nuevo (deuda #21, historial 2.131). Así lo toman también
     * los objetos que ya tenían el store resuelto, como el `RateLimiter`: con el método del paquete (4.2.3) seguían
     * con el prefijo del primer taller. Es la corrección de la 4.3.2 (PR #657 del paquete); se borra al actualizarlo.
     * Un store sin `setPrefix()` (como `array`) sigue con el reinicio del paquete.
     */
    protected function setCachePrefix(string $prefix): void
    {
        config()->set('cache.prefix', $prefix);

        $store = app('cache')->store($this->storeName)->getStore();

        if (method_exists($store, 'setPrefix')) {
            $store->setPrefix($prefix);

            return;
        }

        parent::setCachePrefix($prefix);
    }
}
