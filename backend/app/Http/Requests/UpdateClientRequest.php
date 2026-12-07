<?php

namespace App\Http\Requests;

use App\Enums\ClientKind;
use App\Models\Client;
use App\Support\Ruc;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class UpdateClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {

        $clientId = $this->route('client');

        // Tipo después de editar: el enviado o el actual. Al cambiar de tipo, los campos del nuevo son obligatorios
        // (ClientService vacía los del anterior; el cambio se bloquea si el cliente tiene recepciones o facturas).
        $current = $clientId instanceof Client ? $clientId->kind : ClientKind::PERSON;
        $kind = ClientKind::tryFrom((string) $this->input('kind')) ?? $current;
        $isCompany = $kind === ClientKind::COMPANY;
        $kindChanges = $kind !== $current;

        return [
            'kind' => [
                'sometimes',
                Rule::enum(ClientKind::class),
            ],
            'business_name' => [
                $isCompany && $kindChanges ? 'required' : 'sometimes',
                Rule::prohibitedIf(! $isCompany),
                'string',
                'min:2',
                'max:150',
                'regex:/^[\pL\pN\s.,\-&()\']+$/u',
            ],
            'address' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
                'regex:/^[\pL\pN\s.,#\-\/°º&()\']+$/u',
            ],
            'document_number' => [
                'sometimes',
                'string',
                'min:5',
                'max:20',
                Rule::unique('clients', 'document_number')->ignore($clientId),
                'regex:/^[a-zA-Z0-9-]+$/',
                // V10: el dígito verificador del RUC se exige solo si el documento cambia, para que los
                // clientes cargados antes de la regla se sigan editando.
                function (string $attribute, mixed $value, Closure $fail) use ($clientId) {
                    $unchanged = $clientId instanceof Client && $value === $clientId->document_number;

                    if (is_string($value) && ! $unchanged && ! Ruc::isValid($value)) {
                        $fail('El dígito verificador del RUC no es correcto.');
                    }
                },
            ],
            'first_name' => [
                ! $isCompany && $kindChanges ? 'required' : 'sometimes',
                Rule::prohibitedIf($isCompany),
                'string',
                'min:2',
                'max:100',
                'regex:/^[a-zA-Z\sñÑáéíóúÁÉÍÓÚ]+$/u',
            ],
            'last_name' => [
                ! $isCompany && $kindChanges ? 'required' : 'sometimes',
                Rule::prohibitedIf($isCompany),
                'string',
                'min:2',
                'max:100',
                'regex:/^[a-zA-Z\sñÑáéíóúÁÉÍÓÚ]+$/u',
            ],
            'email' => [
                'sometimes',
                config('validation.email_dns') ? 'email:rfc,dns' : 'email:rfc',
                'max:50',
                'lowercase',
                Rule::unique('clients', 'email')->ignore($clientId),
            ],
            'phone' => [
                'sometimes',
                'regex:/^\+?[1-9]\d{7,14}$/',
            ],
            'notifications_enabled' => [
                'sometimes',
                'boolean',
            ],
            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:1000',
                'regex:/^[\pL\pN\s.,;:()\-#@!?]*$/u',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'kind' => [
                Enum::class => 'El tipo de cliente debe ser person (persona) o company (empresa).',
            ],
            'business_name' => [
                'required' => 'La razón social es obligatoria para una empresa.',
                'prohibited' => 'La razón social solo corresponde a una empresa.',
                'string' => 'La razón social debe tener el formato correcto.',
                'min' => 'La razón social debe tener al menos 2 caracteres.',
                'max' => 'La razón social no debe tener más de 150 caracteres.',
                'regex' => 'La razón social contiene caracteres no permitidos.',
            ],
            'address' => [
                'string' => 'La dirección debe tener el formato correcto.',
                'max' => 'La dirección no debe tener más de 255 caracteres.',
                'regex' => 'La dirección contiene caracteres no permitidos.',
            ],
            'document_number' => [
                'string' => 'El número de documento debe tener el formato correcto.',
                'min' => 'El número de documento debe tener al menos 5 caracteres.',
                'max' => 'El número de documento no debe tener más de 20 caracteres.',
                'unique' => 'Este número de documento ya está en uso.',
                'regex' => 'El número de documento solo puede contener letras, números y guiones.',
            ],
            'first_name' => [
                'required' => 'El nombre es obligatorio para una persona.',
                'prohibited' => 'Una empresa no lleva nombre: use la razón social.',
                'string' => 'El nombre debe tener el formato correcto.',
                'min' => 'El nombre debe tener al menos 2 caracteres.',
                'max' => 'El nombre no debe tener más de 100 caracteres.',
                'regex' => 'El nombre solo puede contener letras y espacios.',
            ],
            'last_name' => [
                'required' => 'El apellido es obligatorio para una persona.',
                'prohibited' => 'Una empresa no lleva apellido: use la razón social.',
                'string' => 'El apellido debe tener el formato correcto.',
                'min' => 'El apellido debe tener al menos 2 caracteres.',
                'max' => 'El apellido no debe tener más de 100 caracteres.',
                'regex' => 'El apellido solo puede contener letras y espacios.',
            ],
            'email' => [
                'email' => 'El correo debe tener el formato correcto.',
                'max' => 'El correo no debe tener más de 50 caracteres.',
                'lowercase' => 'El correo debe estar en minúsculas.',
                'unique' => 'Este correo ya está en uso.',
            ],
            'phone' => [
                'regex' => 'El teléfono debe tener un formato válido (opcionalmente con un + al inicio, seguido de 8 a 15 dígitos).',
            ],
            'notifications_enabled' => [
                'boolean' => 'El campo de avisos debe ser verdadero o falso.',
            ],
            'notes' => [
                'string' => 'Las notas deben tener el formato correcto.',
                'max' => 'Las notas no deben tener más de 1000 caracteres.',
                'regex' => 'Las notas solo pueden contener letras, números, espacios y los siguientes caracteres: . , ; : ( ) - # @ ! ?',
            ],
        ];
    }
}
