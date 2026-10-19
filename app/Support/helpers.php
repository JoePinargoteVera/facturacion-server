<?php

namespace App\Support;

if (! function_exists('companyId')) {

    function companyId(): ?string
    {
        return auth()->user()?->company_id;
    }
}
