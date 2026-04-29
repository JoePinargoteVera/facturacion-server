<?php

namespace App\Actions\DigitalCertificate;

use App\Models\DigitalCertificate;
use Illuminate\Database\Eloquent\Model;

class UpdateDigitalCertificateAction
{
    public function execute(DigitalCertificate $digitalCertificate, array $data): Model
    {
        $digitalCertificate->update([
            'certificate_path' => $data['certificate_path'] ?? $digitalCertificate->certificate_path,
            'private_key_path' => $data['private_key_path'] ?? $digitalCertificate->private_key_path,
            'password' => $data['password'] ?? $digitalCertificate->password,
            'expiration_date' => $data['expiration_date'] ?? $digitalCertificate->expiration_date,
            'active' => $data['active'] ?? $digitalCertificate->active,
        ]);

        return $digitalCertificate;
    }
}
