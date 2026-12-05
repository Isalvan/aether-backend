<?php

namespace Platform\Applications\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Identity\Models\User;

class UploadApplicationImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->can('platform.admin');
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        $maxKilobytes = $this->imageKind()->maxKilobytes();

        return [
            'image' => [
                'required',
                'file',
                'image',
                'mimes:png,jpg,jpeg,webp',
                'mimetypes:image/png,image/jpeg,image/webp',
                'max:'.$maxKilobytes,
                'dimensions:max_width=2048,max_height=2048',
            ],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        $maxMegabytes = $this->imageKind()->maxMegabytes();

        return [
            'image.required' => 'Debes seleccionar una imagen para subir.',
            'image.file' => 'El campo imagen debe ser un archivo válido.',
            'image.uploaded' => 'No se pudo subir la imagen.',
            'image.image' => 'El archivo debe ser una imagen válida (PNG, JPEG o WebP).',
            'image.mimes' => 'La imagen debe ser de tipo PNG, JPEG o WebP.',
            'image.mimetypes' => 'La imagen debe ser de tipo PNG, JPEG o WebP.',
            'image.max' => "La imagen no puede superar {$maxMegabytes} MB.",
            'image.dimensions' => 'La imagen no puede superar 2048×2048 píxeles.',
        ];
    }

    private function imageKind(): ApplicationImageKind
    {
        $kind = $this->route('kind');

        if ($kind instanceof ApplicationImageKind) {
            return $kind;
        }

        return ApplicationImageKind::from(is_string($kind) ? $kind : '');
    }
}
