<?php

declare(strict_types=1);

namespace App\Http\Requests\Documents;

use App\Models\Document;
use App\Models\JwtUser;
use Illuminate\Foundation\Http\FormRequest;

class DocumentCreateFromModuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof JwtUser && $user->can('create', Document::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'module_id' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                // Lo mismo que al crear un documento desde una plantilla.
                if (! in_array($value, $this->user()->moduleIds, true)) {
                    $fail('El módulo indicado no pertenece a tu contexto académico.');
                }
            }],
            'process_id' => ['required', 'uuid', 'exists:processes,id'],
            'template_version_id' => ['sometimes', 'nullable', 'uuid'],
            'delivery_deadline' => ['prohibited'],
        ];
    }
}
