<?php

use App\Services\Storage\AppwriteDigitalCertificateStorage;
use Appwrite\Services\Storage;

it('sube, descarga y elimina certificados usando el bucket privado configurado', function (): void {
    config()->set('services.appwrite.project_id', 'project-test');
    config()->set('services.appwrite.endpoint', 'https://appwrite.test/v1');
    config()->set('services.appwrite.api_key', 'server-only-key');
    config()->set('services.appwrite.bucket_id', 'bucket-test');

    $storage = Mockery::mock(Storage::class);
    $storage->shouldReceive('createFile')
        ->once()
        ->withArgs(function (string $bucketId, string $fileId, mixed $file): bool {
            return $bucketId === 'bucket-test'
                && $fileId === 'certificate-test'
                && $file->getData() === 'binary-p12';
        })
        ->andReturn(['$id' => 'appwrite-file-test']);
    $storage->shouldReceive('getFileDownload')
        ->once()
        ->with('bucket-test', 'appwrite-file-test')
        ->andReturn('binary-p12');
    $storage->shouldReceive('deleteFile')
        ->once()
        ->with('bucket-test', 'appwrite-file-test')
        ->andReturn('');

    $adapter = new AppwriteDigitalCertificateStorage();
    $property = new ReflectionProperty($adapter, 'storage');
    $property->setValue($adapter, $storage);

    $fileId = $adapter->put('company-test', 'certificate-test', 'binary-p12');

    expect($fileId)->toBe('appwrite-file-test')
        ->and($adapter->get($fileId))->toBe('binary-p12');

    $adapter->delete($fileId);
});