<?php

declare(strict_types=1);

namespace App\Http\Requests\Templates;

use App\DTOs\Templates\UpdateTemplateDto;
use App\Enums\TemplateVisibilityLevel;
use App\Http\Requests\Concerns\ValidatesAssignableTheme;
use App\Http\Requests\Templates\Concerns\ResolvesTemplateForAuthorization;
use App\Http\Requests\Templates\Concerns\ValidatesTemplateAcademicScope;
use App\Repositories\Contracts\TeamReadRepositoryInterface;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTemplateRequest extends FormRequest
{
    use ResolvesTemplateForAuthorization;
    use ValidatesAssignableTheme;
    use ValidatesTemplateAcademicScope;

    /**
     * Verifica si el usuario puede actualizar la plantilla.
     */
    public function authorize(): bool
    {
        $template = $this->resolveTemplate();

        if ($this->has('created_by')) {
            $pure = array_filter($this->keys(), fn ($k) => $k !== 'created_by') === [];

            if (! $this->user()->can('transferOwnership', [$template, $pure])) {
                return false;
            }

            // Transferencia pura: ya autorizada por la Policy, no aplica regla de edición.
            if ($pure) {
                return true;
            }
        }

        if ($this->filled('visibility_level')) {
            return $this->user()->can('update', [$template, $this->input('visibility_level')]);
        }

        return $this->user()->can('update', $template);
    }

    /**
     * Reglas de validación para la actualización de una plantilla.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'filled', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'visibility_level' => ['sometimes', Rule::enum(TemplateVisibilityLevel::class)],
            'delivery_deadline' => ['sometimes', 'required', 'date', 'after_or_equal:today'],
            'document_delivery_deadline' => ['sometimes', 'required', 'date', 'after_or_equal:today'],
            'study_type_id' => [
                'sometimes', 'nullable', 'string', 'max:255',
                'required_if:visibility_level,study_type',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && $this->academicScopeApplies($this->effectiveVisibilityLevel()) && ! in_array($value, $this->user()->studyTypeIds, true)) {
                        $fail('El tipo de estudio indicado no pertenece a tu contexto académico.');
                    }
                },
            ],
            'study_id' => [
                'sometimes', 'nullable', 'string', 'max:255',
                'required_if:visibility_level,study',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && $this->academicScopeApplies($this->effectiveVisibilityLevel()) && ! in_array($value, $this->user()->studyIds, true)) {
                        $fail('El estudio indicado no pertenece a tu contexto académico.');
                    }
                },
            ],
            'module_id' => [
                'sometimes', 'nullable', 'string', 'max:255',
                'required_if:visibility_level,module',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && $this->academicScopeApplies($this->effectiveVisibilityLevel()) && ! in_array($value, $this->user()->moduleIds, true)) {
                        $fail('El módulo indicado no pertenece a tu contexto académico.');
                    }
                },
            ],
            'team_id' => [
                'sometimes', 'nullable', 'uuid', 'exists:teams,id',
                'required_if:visibility_level,team',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && $this->teamScopeApplies($this->effectiveVisibilityLevel())) {
                        $isMember = app(TeamReadRepositoryInterface::class)
                            ->isMember($value, (string) $this->user()->getAuthIdentifier());
                        if (! $isMember) {
                            $fail('No eres miembro del equipo indicado.');
                        }
                    }
                },
            ],
            'status' => ['prohibited'],
            'review_stages' => ['sometimes', 'integer', 'min:0'],
            'review_mode' => ['sometimes', 'string', 'in:sequential,parallel'],
            'document_review_mode' => ['sometimes', 'string', 'in:sequential,parallel'],
            'theme_id' => ['sometimes', 'nullable', 'bail', 'uuid', $this->assignableTheme($this->resolveTemplate()->theme_id)],
            'created_by' => ['sometimes', 'string', 'uuid', 'exists:users,id'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($v->errors()->isNotEmpty()) {
                return;
            }

            $this->validateResultingScope($v);

            $template = $this->resolveTemplate();
            $templateDeadline = $this->has('delivery_deadline')
                ? $this->input('delivery_deadline')
                : $template->delivery_deadline;
            $documentDeadline = $this->has('document_delivery_deadline')
                ? $this->input('document_delivery_deadline')
                : $template->document_delivery_deadline;

            if ($templateDeadline === null || $documentDeadline === null) {
                return;
            }

            if (Carbon::parse((string) $documentDeadline)->lt(Carbon::parse((string) $templateDeadline))) {
                $v->errors()->add(
                    'document_delivery_deadline',
                    __('validation.template.document_deadline_before_template'),
                );
            }
        });
    }

    /**
     * Convierte los datos validados en un DTO de actualización de plantilla.
     */
    public function toUpdateDto(): UpdateTemplateDto
    {
        return new UpdateTemplateDto(
            name: $this->input('name'),
            setName: $this->has('name'),
            description: $this->input('description'),
            setDescription: $this->has('description'),
            visibilityLevel: $this->input('visibility_level'),
            setVisibilityLevel: $this->has('visibility_level'),
            deliveryDeadline: $this->has('delivery_deadline')
                ? ($this->input('delivery_deadline') !== null ? (string) $this->input('delivery_deadline') : null)
                : null,
            setDeliveryDeadline: $this->has('delivery_deadline'),
            documentDeliveryDeadline: $this->has('document_delivery_deadline')
                ? ($this->input('document_delivery_deadline') !== null ? (string) $this->input('document_delivery_deadline') : null)
                : null,
            setDocumentDeliveryDeadline: $this->has('document_delivery_deadline'),
            studyTypeId: $this->input('study_type_id'),
            setStudyTypeId: $this->has('study_type_id'),
            studyId: $this->input('study_id'),
            setStudyId: $this->has('study_id'),
            moduleId: $this->input('module_id'),
            setModuleId: $this->has('module_id'),
            teamId: $this->input('team_id'),
            setTeamId: $this->has('team_id'),
            reviewStages: $this->has('review_stages') ? (int) $this->input('review_stages') : null,
            setReviewStages: $this->has('review_stages'),
            reviewMode: $this->input('review_mode'),
            setReviewMode: $this->has('review_mode'),
            documentReviewMode: $this->input('document_review_mode'),
            setDocumentReviewMode: $this->has('document_review_mode'),
            themeId: $this->input('theme_id'),
            setThemeId: $this->has('theme_id'),
            createdBy: $this->input('created_by'),
            setCreatedBy: $this->has('created_by'),
        );
    }

    /**
     * Las reglas miran cada campo enviado, pero cambiar solo la visibilidad también cambia a quién
     * llega la plantilla: se comprueba el ámbito con el que quedaría.
     */
    private function validateResultingScope(Validator $validator): void
    {
        $level = TemplateVisibilityLevel::tryFrom($this->effectiveVisibilityLevel());
        $field = match ($level) {
            TemplateVisibilityLevel::StudyType => 'study_type_id',
            TemplateVisibilityLevel::Study => 'study_id',
            TemplateVisibilityLevel::Module => 'module_id',
            TemplateVisibilityLevel::Team => 'team_id',
            default => null,
        };
        if ($field === null || ! $this->hasAny(['visibility_level', $field])) {
            return;
        }

        $template = $this->resolveTemplate();
        $current = $template->{$field};
        $resulting = $this->has($field) ? $this->input($field) : $current;
        if ($level === $template->visibility_level && $resulting === $current && $current !== null) {
            return;
        }

        $user = $this->user();
        $error = match (true) {
            $resulting === null || $resulting === '' => __('validation.required', ['attribute' => str_replace('_', ' ', $field)]),
            $field === 'study_type_id' && ! in_array($resulting, $user->studyTypeIds, true) => 'El tipo de estudio indicado no pertenece a tu contexto académico.',
            $field === 'study_id' && ! in_array($resulting, $user->studyIds, true) => 'El estudio indicado no pertenece a tu contexto académico.',
            $field === 'module_id' && ! in_array($resulting, $user->moduleIds, true) => 'El módulo indicado no pertenece a tu contexto académico.',
            $field === 'team_id' && ! app(TeamReadRepositoryInterface::class)->isMember($resulting, (string) $user->getAuthIdentifier()) => 'No eres miembro del equipo indicado.',
            default => null,
        };
        if ($error !== null) {
            $validator->errors()->add($field, $error);
        }
    }

    private function effectiveVisibilityLevel(): string
    {
        if ($this->filled('visibility_level')) {
            return (string) $this->input('visibility_level');
        }

        $template = $this->resolveTemplate();
        $level = $template->visibility_level;

        return $level instanceof TemplateVisibilityLevel ? $level->value : (string) $level;
    }
}
