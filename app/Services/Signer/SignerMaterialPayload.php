<?php

namespace App\Services\Signer;

class SignerMaterialPayload
{
    public function __construct(
        public readonly string $keystoreBase64,
        public readonly string $keystorePassword,
        public readonly ?string $keyPassword = null,
        public readonly ?string $alias = null,
        public readonly string $keystoreType = 'pkcs12',
        public readonly bool $fullChain = true
    ) {
    }

    public function toArray(): array
    {
        return [
            'keystoreBase64' => $this->keystoreBase64,
            'keystorePassword' => $this->keystorePassword,
            'keyPassword' => $this->keyPassword,
            'alias' => $this->alias,
            'keystoreType' => $this->keystoreType,
            'fullChain' => $this->fullChain,
        ];
    }
}
