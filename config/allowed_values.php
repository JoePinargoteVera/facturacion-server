<?php

declare(strict_types=1);

// Valores de catálogo y estados. Las columnas son texto; ampliar una lista no exige migrar la base.
return [
    'product_types' => ['product', 'service', 'raw_material'],
    'product_price_types' => ['sale', 'wholesale', 'special'],
    'partner_types' => ['customer', 'supplier'],
    'identification_types' => ['ci', 'ruc', 'passport'],
    'document_types' => ['invoice', 'credit_note', 'debit_note'],
    'sequence_document_types' => ['invoice', 'credit_note', 'debit_note', 'retention', 'remission'],
    'document_statuses' => ['draft', 'issued', 'authorized', 'rejected', 'cancelled'],
    'writable_document_statuses' => ['draft', 'issued', 'authorized', 'cancelled'],
    'inventory_movement_types' => ['in', 'out', 'adjustment'],
    'cash_session_statuses' => ['open', 'closing', 'closed', 'cancelled'],
    'cash_movement_types' => ['opening', 'sale', 'refund', 'cash_in', 'cash_out', 'expense', 'withdrawal', 'deposit', 'adjustment', 'reversal'],
    'cash_movement_directions' => ['in', 'out'],
    'payment_method_types' => ['cash', 'bank_transfer', 'card', 'check', 'credit', 'other'],
    'payment_directions' => ['inbound', 'outbound'],
    'payment_entry_types' => ['receipt', 'disbursement', 'reversal'],
    'payment_allocation_types' => ['application', 'reversal'],
    'receivable_statuses' => ['open', 'partial', 'paid', 'overdue', 'cancelled'],
    'payable_statuses' => ['open', 'partial', 'paid', 'overdue', 'cancelled'],
    'purchase_statuses' => ['draft', 'received', 'partially_returned', 'returned', 'cancelled'],
    'print_kinds' => ['ticket', 'ride'],
    'print_widths_mm' => [58, 80],
    'refund_statuses' => ['completed', 'reversed'],
    'refund_fiscal_statuses' => ['not_required', 'not_permitted', 'credit_note_required', 'credit_note_issued'],
];
