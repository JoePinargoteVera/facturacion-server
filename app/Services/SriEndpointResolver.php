<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

final class SriEndpointResolver
{
    public function resolve(string $operation, string $environment): string
    {
        if (! in_array($operation, ['recepcion', 'autorizacion'], true) || ! in_array($environment, ['1', '2'], true)) {
            throw new RuntimeException('Operación o ambiente del SRI inválido.');
        }
        $name = $environment === '2' ? 'prod' : 'test';
        $configured = trim((string) config("services.sri.endpoints.{$name}.{$operation}", ''));
        $legacyEnvironment = in_array((string) config('services.sri.environment'), ['prod', 'production', '2'], true) ? '2' : '1';
        if ($configured === '' && $legacyEnvironment === $environment) {
            $configured = trim((string) config("services.sri.wsdl_{$operation}", ''));
        }
        $host = $environment === '2' ? 'cel.sri.gob.ec' : 'celcer.sri.gob.ec';
        if ($configured !== '') {
            $configuredHost = strtolower((string) parse_url($configured, PHP_URL_HOST));
            if (in_array($configuredHost, ['cel.sri.gob.ec', 'celcer.sri.gob.ec'], true) && $configuredHost !== $host) {
                throw new RuntimeException('El WSDL configurado no coincide con el ambiente del comprobante.');
            }

            return $configured;
        }
        $service = $operation === 'recepcion' ? 'RecepcionComprobantesOffline' : 'AutorizacionComprobantesOffline';

        return "https://{$host}/comprobantes-electronicos-ws/{$service}?wsdl";
    }
}
