<?php

namespace App\support;

if (! function_exists('companyId')) {

    function companyId(): ?string
    {
        return auth()->user()?->company_id;
    }
}
