<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rechaza con 422 VALIDATION_ERROR todo texto del query o del body que no sea UTF-8 válido (deuda #27).
 * La regla `string` no comprueba la codificación: un texto en Latin-1 se guardaba y después cada respuesta
 * que lo incluía fallaba al codificar el JSON (500). Corre en el grupo api después de autenticar
 * (bootstrap/app.php), así que un request sin token sigue respondiendo 401. Los archivos no se revisan.
 */
class RejectInvalidUtf8
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $errors = [];

        // input() junta el body (formulario o JSON) y el query.
        $this->collect($request->input(), '', $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $next($request);
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @param  array<string, string>  $errors
     */
    private function collect(array $values, string $prefix, array &$errors): void
    {
        foreach ($values as $key => $value) {
            // La clave también va en la respuesta: si no es UTF-8, se informa con sus bytes inválidos reemplazados.
            $field = $prefix.mb_scrub((string) $key, 'UTF-8');

            if (! mb_check_encoding((string) $key, 'UTF-8') || (is_string($value) && ! mb_check_encoding($value, 'UTF-8'))) {
                $errors[$field] = 'El campo contiene caracteres no válidos.';

                continue;
            }

            if (is_array($value)) {
                $this->collect($value, $field.'.', $errors);
            }
        }
    }
}
