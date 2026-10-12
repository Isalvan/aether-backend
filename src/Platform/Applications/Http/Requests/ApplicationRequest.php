<?php

namespace Platform\Applications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Platform\Applications\Enums\ApplicationAvailability;
use Platform\Applications\Enums\ApplicationStatus;
use Platform\Applications\Http\Rules\PublicConfiguration;
use Platform\Identity\Models\User;
use stdClass;

class ApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can('platform.admin');
    }

    public function validationData(): array
    {
        // El decodificador asociativo de Request confunde {} y []; conservar el tipo JSON original.
        $data = parent::validationData();
        $body = json_decode((string) $this->getContent());
        if ($body instanceof stdClass && property_exists($body, 'key')) {
            // La clave es un identificador estable, no un texto que se deba normalizar con TrimStrings.
            $data['key'] = $body->key;
        }
        if ($body instanceof stdClass && property_exists($body, 'public_config')) {
            $data['public_config'] = $body->public_config;
        }

        return $data;
    }

    public function rules(): array
    {
        return [
            'key' => $this->isMethod('PATCH') ? ['missing'] : ['required', 'string', 'regex:/^[a-z][a-z0-9-]{1,31}$/D', Rule::unique('applications', 'key')],
            'name' => [...($this->isMethod('PATCH') ? ['sometimes'] : []), 'required', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'icon_url' => ['sometimes', 'nullable', 'url:http,https'],
            'frontend_url' => ['sometimes', 'nullable', 'url:http,https'],
            'version' => ['sometimes', 'nullable', 'string', 'max:32'],
            'status' => ['sometimes', 'required', Rule::enum(ApplicationStatus::class)],
            'availability' => ['sometimes', 'required', Rule::enum(ApplicationAvailability::class)],
            'is_mandatory' => ['sometimes', 'required', 'boolean'],
            'public_config' => ['sometimes', 'required', new PublicConfiguration],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser una cadena de texto.',
            'max' => 'El campo :attribute no puede superar :max caracteres.',
            'url' => 'El campo :attribute debe ser una URL con esquema http o https.',
            'enum' => 'El valor de :attribute no es válido.',
            'boolean' => 'El campo :attribute debe ser booleano.',
            'key.regex' => 'La clave debe tener entre 2 y 32 caracteres: letras minúsculas, números o guiones, y empezar por una letra.',
            'key.unique' => 'La clave ya está registrada.',
            'key.missing' => 'La clave de una aplicación es inmutable y no se puede enviar al actualizar.',
        ];
    }
}
