<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Str;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Contraseña inicial que los comandos de taller (`tenants:create`, `tenants:seed`) generan y muestran una sola vez
 * (historial 2.155). `Str::password()` usa símbolos como `<`, `>` y `\`, que la consola interpreta como formato
 * (`</>`, `<info>`, `\<`): sin escaparla, a veces se mostraba una contraseña distinta de la guardada.
 */
final class InitialPassword
{
    private static ?Closure $factory = null;

    public static function generate(): string
    {
        return self::$factory !== null ? (self::$factory)() : Str::password(20);
    }

    /**
     * Para `warn()`/`info()`/`line()` de un comando: la consola la muestra tal como es.
     */
    public static function forConsole(string $password): string
    {
        return OutputFormatter::escape($password);
    }

    /**
     * Solo para tests: fija la contraseña generada (`null` vuelve a la aleatoria).
     */
    public static function fake(?Closure $factory): void
    {
        self::$factory = $factory;
    }
}
