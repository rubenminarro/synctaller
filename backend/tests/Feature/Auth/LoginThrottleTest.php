<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Límite de intentos del login (C5, historial 2.117; reglas 6.34): 5 fallidos por correo e IP y 20 por IP en un
 * minuto. Cada test falla si se quita la protección que cubre. El caso entre talleres está en LoginThrottleTenantsTest.
 */
class LoginThrottleTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'admin@test.local';

    private const PASSWORD = 'secreto123';

    protected function setUp(): void
    {
        parent::setUp();

        config(['auth.login_throttle' => ['max_attempts' => 5, 'max_attempts_per_ip' => 20, 'decay_seconds' => 60]]);

        User::create([
            'name' => 'admin_test',
            'first_name' => 'Admin',
            'last_name' => 'Test',
            'email' => self::EMAIL,
            'password' => bcrypt(self::PASSWORD),
        ])->assignRole('administrador');
    }

    public function test_five_failures_lock_the_email_and_ip_even_for_the_right_password(): void
    {
        Log::spy();

        foreach (range(1, 5) as $attempt) {
            $this->login(self::EMAIL, 'incorrecta')->assertUnauthorized();
        }

        $response = $this->login(self::EMAIL, self::PASSWORD)
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertJsonPath('error_code', 'TOO_MANY_REQUESTS')
            ->assertJsonPath('data', null);

        $this->assertMatchesRegularExpression('/^Demasiados intentos de inicio de sesión\. Intente de nuevo en \d+ segundos\.$/', $response->json('message'));
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertLessThanOrEqual(60, (int) $response->headers->get('Retry-After'));

        // Mayúsculas y espacios no esquivan el límite.
        $this->login(' ADMIN@test.local', self::PASSWORD)->assertStatus(429);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []) => $message === 'Login bloqueado por intentos.'
                && $context['email'] === self::EMAIL && $context['limit'] === 'email_ip')
            ->once();
    }

    public function test_another_ip_is_not_locked_by_the_failures_of_one(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->login(self::EMAIL, 'incorrecta')->assertUnauthorized();
        }

        $this->login(self::EMAIL, self::PASSWORD, '10.0.0.2')->assertOk();
    }

    public function test_a_successful_login_clears_the_failures_of_its_email_and_ip(): void
    {
        foreach (range(1, 4) as $attempt) {
            $this->login(self::EMAIL, 'incorrecta')->assertUnauthorized();
        }

        $this->login(self::EMAIL, self::PASSWORD)->assertOk();

        foreach (range(1, 4) as $attempt) {
            $this->login(self::EMAIL, 'incorrecta')->assertUnauthorized();
        }

        $this->login(self::EMAIL, self::PASSWORD)->assertOk();
    }

    public function test_the_ip_limit_stops_trying_many_emails_from_the_same_ip(): void
    {
        foreach (range(1, 20) as $attempt) {
            $this->login("nadie{$attempt}@test.local", 'incorrecta')->assertUnauthorized();
        }

        $this->login(self::EMAIL, self::PASSWORD)->assertStatus(429)->assertJsonPath('error_code', 'TOO_MANY_REQUESTS');
        $this->login(self::EMAIL, self::PASSWORD, '10.0.0.2')->assertOk();
    }

    public function test_the_lock_ends_when_the_window_passes(): void
    {
        foreach (range(1, 5) as $attempt) {
            $this->login(self::EMAIL, 'incorrecta')->assertUnauthorized();
        }

        $this->login(self::EMAIL, self::PASSWORD)->assertStatus(429);

        $this->travel(61)->seconds();

        $this->login(self::EMAIL, self::PASSWORD)->assertOk();
    }

    private function login(string $email, string $password, string $ip = '10.0.0.1'): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/login', ['email' => $email, 'password' => $password]);
    }
}
