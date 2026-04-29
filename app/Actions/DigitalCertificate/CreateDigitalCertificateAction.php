<?php

namespace App\Actions\DigitalCertificate;

use App\Models\DigitalCertificate;
use Illuminate\Database\Eloquent\Model;

class CreateDigitalCertificateAction
{
    public function execute(array $data): Model
    {
        return DigitalCertificate::create([
            'company_id' => $data['company_id'],
            'certificate_path' => $data['certificate_path'],
            'private_key_path' => $data['private_key_path'],
            'password' => $data['password'] ?? null,
            'expiration_date' => $data['expiration_date'],
            'active' => $data['active'] ?? true,
        ]);
    }
}
