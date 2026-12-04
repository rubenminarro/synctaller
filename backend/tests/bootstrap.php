<?php

require __DIR__.'/../vendor/autoload.php';

/*
 * Con DB_CONNECTION=mysql (el job `backend-tests-mysql` de la CI, deuda #29) las bases las dan DB_DATABASE y
 * DB_CENTRAL_DATABASE del entorno, ya creadas y vacías: no hay archivos que preparar.
 */
if (getenv('DB_CONNECTION') !== 'sqlite') {
    return;
}

/*
 * Base de los tests en un archivo SQLite (ignorado por git). Con `:memory:` RefreshDatabase volvía a correr todas las
 * migraciones en cada test (~0,4 s); con un archivo migra una vez por ejecución y aísla cada test en una transacción.
 * La ruta se fija absoluta para que no dependa del directorio desde el que se lanza PHPUnit.
 */
$database = __DIR__.'/../database/testing.sqlite';

if (! file_exists($database)) {
    touch($database);
}

$database = realpath($database);
putenv("DB_DATABASE={$database}");
$_ENV['DB_DATABASE'] = $_SERVER['DB_DATABASE'] = $database;

/*
 * Base central de la línea T (historial 2.90 y 2.93), en otro archivo. La migra `Tests\TestCase` una vez por
 * ejecución, con el taller de prueba en el que corre todo test.
 */
$central = __DIR__.'/../database/testing-central.sqlite';

if (! file_exists($central)) {
    touch($central);
}

$central = realpath($central);
putenv("DB_CENTRAL_DATABASE={$central}");
$_ENV['DB_CENTRAL_DATABASE'] = $_SERVER['DB_CENTRAL_DATABASE'] = $central;
