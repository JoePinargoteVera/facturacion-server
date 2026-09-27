<?php

namespace App\Contracts;

interface DigitalCertificateStorage
{
    public function put(string $companyId, string $certificateId, string $contents): string;

    public function get(string $fileId): string;

    public function delete(string $fileId): void;
}