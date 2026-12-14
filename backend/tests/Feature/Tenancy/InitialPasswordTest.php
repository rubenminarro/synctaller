<?php

namespace Tests\Feature\Tenancy;

use App\Support\InitialPassword;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Historial 2.155: la contraseña inicial que muestran `tenants:create` y `tenants:seed` se ve en la consola tal como se
 * guardó, aunque tenga símbolos que la consola interpreta como formato. Sin escaparla, alrededor del 1,7 % de las
 * contraseñas de `Str::password(20)` se mostraban alteradas.
 */
class InitialPasswordTest extends TestCase
{
    protected function tearDown(): void
    {
        InitialPassword::fake(null);

        parent::tearDown();
    }

    public function test_the_console_shows_the_password_as_it_is(): void
    {
        $formatter = new OutputFormatter(false);
        $shown = fn (string $password) => $formatter->format('<comment>'.InitialPassword::forConsole($password).'</comment>');

        foreach (['Ab1</>x\<y<info>z9', 'a<bg=red>b', '\\\\<c', 'sin-símbolos'] as $password) {
            $this->assertSame($password, $shown($password));
        }

        for ($i = 0; $i < 2000; $i++) {
            $password = InitialPassword::generate();
            $this->assertSame($password, $shown($password));
        }
    }

    public function test_it_generates_a_random_password_unless_faked(): void
    {
        $this->assertSame(20, strlen(InitialPassword::generate()));
        $this->assertNotSame(InitialPassword::generate(), InitialPassword::generate());

        InitialPassword::fake(fn () => 'fija');
        $this->assertSame('fija', InitialPassword::generate());
    }
}
