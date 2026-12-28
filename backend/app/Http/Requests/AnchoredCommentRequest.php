<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class AnchoredCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Resource-level authorization happens in the controller.
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $isUpdate = $this->getMethod() === 'PUT' || $this->getMethod() === 'PATCH';
        // Un ancla marca el texto de su documento o plantilla: el comentario tiene que ser de ahí.
        $ownComment = Rule::exists('comments', 'id')
            ->where('commentable_id', (string) $this->route('resource_id'))
            ->whereNull('deleted_at');

        return [
            'comment_id' => [$isUpdate ? 'nullable' : 'required', 'uuid', $ownComment],
            'anchor_from' => ['required', 'integer', 'min:0'],
            'anchor_to' => ['required', 'integer', 'gt:anchor_from'],
            'anchor_text_snapshot' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
