<?php

declare(strict_types=1);

namespace App\Http\Requests\Invoice;

final class PreviewInvoiceRequest extends InvoiceItemsRequest
{
    public function rules(): array
    {
        return $this->invoiceItemRules();
    }
}
