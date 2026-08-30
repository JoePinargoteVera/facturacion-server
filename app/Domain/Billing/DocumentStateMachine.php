<?php

declare(strict_types=1);

namespace App\Domain\Billing;

use App\Models\Document;

final class DocumentStateMachine
{
    public function assertEditable(Document $document): void
    {
        if ($this->statusOf($document) !== DocumentStatus::Draft || $document->issued_snapshot !== null) {
            throw new DocumentStateException('Solo se puede modificar una factura en estado borrador.');
        }
    }

    public function transition(
        Document $document,
        DocumentStatus $next,
        ?string $reason = null,
        ?string $actorId = null,
    ): Document {
        $current = $this->statusOf($document);

        if (! $current->canTransitionTo($next)) {
            throw new DocumentStateException(
                "Transicion de estado no permitida: {$current->value} -> {$next->value}.",
            );
        }

        $attributes = ['status' => $next->value];

        if ($next === DocumentStatus::Issued && $current === DocumentStatus::Draft) {
            $attributes['issued_at'] = $document->issued_at ?? now();
            $attributes['issued_by'] = $document->issued_by ?? $actorId;
        }

        if ($next === DocumentStatus::Cancelled) {
            $attributes['cancelled_at'] = now();
            $attributes['cancelled_by'] = $actorId;
            $attributes['cancellation_reason'] = $reason;
        }

        $document->forceFill($attributes)->save();

        return $document;
    }

    public function statusOf(Document $document): DocumentStatus
    {
        $status = DocumentStatus::tryFrom((string) $document->status);

        if (! $status) {
            throw new DocumentStateException("Estado de documento desconocido: {$document->status}.");
        }

        return $status;
    }
}
