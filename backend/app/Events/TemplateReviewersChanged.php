<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Maya\Messaging\Contracts\AuditableEvent;
use Maya\Messaging\Support\MessagingConfig;

/**
 * Hecho de negocio: ha cambiado quién valida la plantilla (`template_reviewers`) o los documentos
 * hechos con ella (`document_reviewers`). El wildcard del package publica al exchange
 * `maya.audit` tras commit.
 *
 * @phpstan-type Reviewers list<array{user_id: string, stage: int}>
 */
class TemplateReviewersChanged implements AuditableEvent
{
    use Dispatchable;

    /**
     * @param  'template_reviewers'|'document_reviewers'  $list
     * @param  Reviewers  $previous
     * @param  Reviewers  $current
     */
    public function __construct(
        public readonly string $templateId,
        public readonly string $actorId,
        public readonly string $list,
        public readonly array $previous,
        public readonly array $current,
    ) {}

    public function toAuditPayload(): array
    {
        return [
            'applicationSlug' => MessagingConfig::appSlug(),
            'entityType' => 'template',
            'entityId' => $this->templateId,
            'action' => 'updated',
            'userId' => $this->actorId,
            'previousValue' => [$this->list => $this->previous],
            'newValue' => [$this->list => $this->current],
        ];
    }
}
