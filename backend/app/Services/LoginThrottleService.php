<?php

namespace App\Services;

use App\Models\Tenant;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Límite de intentos fallidos del login (C5, historial 2.117; reglas 6.34). Dos contadores por taller: correo + IP y
 * IP sola. Un login correcto borra el de su correo e IP; el de la IP vence solo.
 *
 * Las claves llevan el id del taller: así el conteo de un taller nunca se mezcla con el de otro, aunque el `RateLimiter`
 * conserve el prefijo de cache con el que se resolvió (deuda #21). La cache es la `database` de la central.
 */
class LoginThrottleService
{
    public function __construct(
        private readonly RateLimiter $limiter,
    ) {}

    /**
     * Segundos que faltan para poder intentar de nuevo, o `null` si no está bloqueado.
     */
    public function lockedFor(string $email, string $ip): ?int
    {
        $locked = array_filter(
            $this->keys($email, $ip),
            fn (int $max, string $key) => $this->limiter->tooManyAttempts($key, $max),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($locked === []) {
            return null;
        }

        return max(1, ...array_map(fn (string $key) => $this->limiter->availableIn($key), array_keys($locked)));
    }

    /**
     * Cuenta un intento fallido. Deja un aviso en el log cuando ese intento bloquea.
     */
    public function hit(string $email, string $ip): void
    {
        $decay = (int) config('auth.login_throttle.decay_seconds');

        foreach ($this->keys($email, $ip) as $key => $max) {
            if ($this->limiter->hit($key, $decay) === $max) {
                Log::warning('Login bloqueado por intentos.', [
                    'tenant_id' => Tenant::current()?->getKey(),
                    'email' => $this->normalize($email),
                    'ip' => $ip,
                    'limit' => str_contains($key, ':user:') ? 'email_ip' : 'ip',
                ]);
            }
        }
    }

    public function clear(string $email, string $ip): void
    {
        $this->limiter->clear($this->userKey($email, $ip));
    }

    /**
     * @return array<string, int> clave => intentos permitidos
     */
    private function keys(string $email, string $ip): array
    {
        return [
            $this->userKey($email, $ip) => (int) config('auth.login_throttle.max_attempts'),
            $this->prefix().":ip:{$ip}" => (int) config('auth.login_throttle.max_attempts_per_ip'),
        ];
    }

    private function userKey(string $email, string $ip): string
    {
        return $this->prefix().':user:'.$this->normalize($email)."|{$ip}";
    }

    private function prefix(): string
    {
        return 'login:'.(Tenant::current()?->getKey() ?? 'none');
    }

    private function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }
}
