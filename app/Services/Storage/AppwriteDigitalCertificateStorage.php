<?php

namespace App\Services\Storage;

use App\Contracts\DigitalCertificateStorage;
use Appwrite\Client;
use Appwrite\InputFile;
use Appwrite\Services\Storage;
use RuntimeException;
use Throwable;

final class AppwriteDigitalCertificateStorage implements DigitalCertificateStorage
{
    private Storage $storage;

    public function __construct()
    {
        $projectId = trim((string) config('services.appwrite.project_id'));
        $endpoint = rtrim(trim((string) config('services.appwrite.endpoint')), '/');
        $apiKey = trim((string) config('services.appwrite.api_key'));

        if ($projectId === '' || $endpoint === '' || $apiKey === '') {
            throw new RuntimeException('La configuracion privada de Appwrite esta incompleta.');
        }

        $client = new Client();
        $client
            ->setEndpoint($endpoint)
            ->setProject($projectId)
            ->setKey($apiKey);

        $this->storage = new Storage($client);
    }

    public function put(string $companyId, string $certificateId, string $contents): string
    {
        $bucketId = $this->bucketId();

        try {
            $response = $this->storage->createFile(
                $bucketId,
                $certificateId,
                InputFile::withData($contents, 'application/x-pkcs12', $certificateId.'.p12')
            );
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo almacenar el certificado digital.', 0, $e);
        }

        $fileId = $response['$id'] ?? $response['id'] ?? null;
        if (! is_string($fileId) || $fileId === '') {
            throw new RuntimeException('Appwrite no devolvio el identificador del certificado.');
        }

        return $fileId;
    }

    public function get(string $fileId): string
    {
        try {
            $contents = $this->storage->getFileDownload($this->bucketId(), $fileId);
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo recuperar el certificado digital.', 0, $e);
        }

        if ($contents === '') {
            throw new RuntimeException('El certificado digital recuperado esta vacio.');
        }

        return $contents;
    }

    public function delete(string $fileId): void
    {
        try {
            $this->storage->deleteFile($this->bucketId(), $fileId);
        } catch (Throwable $e) {
            throw new RuntimeException('No se pudo eliminar el certificado digital.', 0, $e);
        }
    }

    private function bucketId(): string
    {
        $bucketId = trim((string) config('services.appwrite.bucket_id'));
        if ($bucketId === '') {
            throw new RuntimeException('APPWRITE_BUCKET_ID es obligatorio.');
        }

        return $bucketId;
    }
}