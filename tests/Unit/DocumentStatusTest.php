<?php

use App\Domain\Billing\DocumentStatus;

it('define la matriz completa de transiciones permitidas', function (
    DocumentStatus $from,
    DocumentStatus $to,
    bool $allowed,
): void {
    expect($from->canTransitionTo($to))->toBe($allowed);
})->with(function (): array {
    $allowed = [
        'draft-issued' => [DocumentStatus::Draft, DocumentStatus::Issued],
        'draft-cancelled' => [DocumentStatus::Draft, DocumentStatus::Cancelled],
        'issued-authorized' => [DocumentStatus::Issued, DocumentStatus::Authorized],
        'issued-rejected' => [DocumentStatus::Issued, DocumentStatus::Rejected],
        'rejected-issued' => [DocumentStatus::Rejected, DocumentStatus::Issued],
        'rejected-cancelled' => [DocumentStatus::Rejected, DocumentStatus::Cancelled],
    ];

    foreach ($allowed as &$case) {
        $case[] = true;
    }

    foreach (DocumentStatus::cases() as $from) {
        foreach (DocumentStatus::cases() as $to) {
            $key = "{$from->value}-{$to->value}";

            if (! isset($allowed[$key])) {
                $allowed["forbidden-{$key}"] = [$from, $to, false];
            }
        }
    }

    return $allowed;
});
