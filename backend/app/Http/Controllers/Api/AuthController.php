<?php

namespace App\Http\Controllers\Api;

use App\Enums\AuditEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\Permission;
use App\Services\AuditLogger;
use App\Services\LoginThrottleService;
use App\Services\UserPreferenceService;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthController extends Controller
{
    use ApiResponse;

    public function login(LoginRequest $request, AuditLogger $auditLogger, LoginThrottleService $throttle)
    {
        $email = (string) $request->validated('email');
        $ip = (string) $request->ip();

        // Bloqueado por intentos fallidos (C5, reglas 6.34): ni siquiera se prueba la contraseña.
        if (($seconds = $throttle->lockedFor($email, $ip)) !== null) {
            return $this->errorResponse(
                "Demasiados intentos de inicio de sesión. Intente de nuevo en {$seconds} segundos.",
                429,
                'TOO_MANY_REQUESTS'
            )->header('Retry-After', (string) $seconds);
        }

        if (! Auth::attempt($request->validated())) {
            $throttle->hit($email, $ip);

            // Sin usuario: se guarda el email intentado.
            $auditLogger->record(AuditEvent::LOGIN_FAILED, null, null, ['email' => $request->input('email')]);

            return $this->errorResponse(
                'Credenciales inválidas.',
                401,
                'UNAUTHENTICATED',
                [
                    'email' => ['Email incorrecto.'],
                ]
            );
        }

        $throttle->clear($email, $ip);

        $user = Auth::user();

        $token = $user->createToken('auth_token')->plainTextToken;

        $auditLogger->record(AuditEvent::LOGIN, $user, null, null, $user);

        return $this->successResponse(
            'Inicio de sesión exitoso.',
            [
                'token' => $token,
                'user' => new UserResource($user->load('roles')),
            ]
        );
    }

    public function me(Request $request, UserPreferenceService $userPreferenceService)
    {
        $user = $request->user();

        // El administrador pasa todo por Gate::before: se informan todos los permisos aunque su rol no los tenga.
        $permissions = $user->hasRole('administrador')
            ? Permission::where('guard_name', 'api')->pluck('name')
            : $user->getAllPermissions()->pluck('name');

        // Ficha de mecánico vinculada: sin mechanics.index, el mecánico la necesita para consultar sus comisiones.
        $mechanic = $user->mechanic;

        return $this->successResponse(
            'Usuario autenticado.',
            [
                'user' => new UserResource($user->load('roles')),
                'permissions' => $permissions->sort()->values(),
                'mechanic' => $mechanic ? [
                    'id' => $mechanic->id,
                    'employee_code' => $mechanic->employee_code,
                    'full_name' => $mechanic->fullName(),
                ] : null,
                // Preferencias visuales completas: el frontend las aplica al hidratar la sesión.
                'preferences' => $userPreferenceService->get($user),
            ]
        );
    }

    public function logout(Request $request, AuditLogger $auditLogger)
    {
        $auditLogger->record(AuditEvent::LOGOUT, $request->user());

        $request->user()->currentAccessToken()->delete();

        return $this->successResponse('Sesión cerrada correctamente.');
    }
}
