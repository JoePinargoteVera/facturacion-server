<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Flujo SRI listo para usar

Consulta la [guía de seguridad de transporte](docs/transport-security.md) para configurar HTTPS/TLS 1.2 o superior en despliegues web y conexiones a servicios externos.

El backend `facturacion-server` ya esta preparado para operar el ciclo completo de facturacion electronica:

1. Configuracion de empresa, cliente, impuestos, productos, secuencia y certificado digital.
2. Generacion XML `factura` 1.1.0 (SRI Ecuador).
3. Firma XML por microservicio Spring Boot XAdES-BES.
4. Envio a recepcion SRI (`validarComprobante`).
5. Consulta de autorizacion (`autorizacionComprobante`) con reintentos.
6. Persistencia de estado y trazabilidad en `documents` y `sri_logs`.

La arquitectura esta separada por capas:

- `Requests` para validacion de entrada.
- `Actions` para casos de uso.
- `Services` para integraciones externas y logica transversal (`SriService`, `XmlSigner`, `CompanyCertificateService`, `InvoiceService`).

### Variables de entorno

Configura estas variables en `.env`:

- `SRI_WSDL_RECEPCION`
- `SRI_WSDL_AUTORIZACION`
- `SRI_QUEUE` (default `default`; usa `sri` solo si ejecutas un worker dedicado)
- `SRI_EMISSION_TYPE` (default `1`)
- `SRI_OBLIGADO_CONTABILIDAD` (default `NO`)
- `SRI_DEFAULT_PAYMENT_CODE` (default `01`)
- `SRI_AUTHORIZATION_ATTEMPTS` (default `5`)
- `SRI_AUTHORIZATION_WAIT_MS` (default `1500`)
- `SRI_SOAP_CONNECTION_TIMEOUT` (default `15`)
- `XML_SIGNER_URL` (HTTPS en producción, excepto conexiones privadas HTTP a `*.railway.internal`; `http://localhost:8081` solo para pruebas locales)
- `XML_SIGNER_CA_CERTIFICATE` (CA PEM opcional para un firmador HTTPS privado)
- `XML_SIGNER_TIMEOUT` (default `90`; deja tiempo para el arranque de un firmador alojado)
- `XML_SIGNER_CONNECT_TIMEOUT` (default `5`)
- `XML_SIGNER_RETRIES` (default `1`; es el número total de intentos HTTP, el worker reintenta el trabajo)
- `DB_QUEUE_RETRY_AFTER` / `REDIS_QUEUE_RETRY_AFTER` (default `180`; debe superar el timeout del trabajo SRI de `150` segundos)
- `XML_SIGNER_RETRY_SLEEP_MS` (default `300`)
- `XML_SIGNER_TOKEN` (opcional)
- `XML_SIGNER_KEYSTORE_PATH` (opcional, ruta local al `.p12` para no usar `digital_certificates`)
- `XML_SIGNER_KEYSTORE_PASSWORD` (clave del `.p12`, obligatoria si usas `XML_SIGNER_KEYSTORE_PATH`)
- `XML_SIGNER_KEY_PASSWORD` (opcional, clave de llave privada; si se omite usa la clave del `.p12`)
- `XML_SIGNER_KEYSTORE_ALIAS` (opcional)
- `XML_SIGNER_KEYSTORE_TYPE` (default `pkcs12`)
- `XML_SIGNER_FULL_CHAIN` (default `true`)
- `XML_SIGNER_REQUEST_CRYPTO_ENABLED` (default `false`)
- `XML_SIGNER_REQUEST_CRYPTO_SECRET_BASE64` (llave AES Base64 para cifrar `signerMaterial`)
- `FRONTEND_URL` (URL pública de Angular; se usa en recuperación y validación del portal)
- `CUSTOMER_PORTAL_SESSION_MINUTES` (default `480`)
- `MAIL_MAILER`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_FROM_ADDRESS` y `MAIL_FROM_NAME`

Luego:

```bash
php artisan config:clear
php artisan migrate
```

Para procesar facturas con la configuracion por defecto:

```bash
php artisan queue:work database --tries=5 --timeout=150
```

Si configuras `SRI_QUEUE=sri`, el worker debe escuchar esa cola explicitamente:

```bash
php artisan queue:work database --queue=default,sri --tries=5 --timeout=150
```

Si activas `XML_SIGNER_REQUEST_CRYPTO_ENABLED=true`, debes configurar la misma llave AES en el microservicio:

- `SIGNER_REQUEST_CRYPTO_ENABLED=true`
- `SIGNER_REQUEST_CRYPTO_SECRET_BASE64=<MISMA_LLAVE_BASE64>`

Ejemplo para generar una llave de 32 bytes en Base64:

```bash
php -r "echo base64_encode(random_bytes(32)).PHP_EOL;"
```

### Endpoints de configuracion (Setup)

Base: `/api/setup`

- `GET /api/setup/companies`
- `POST /api/setup/companies`
- `GET /api/setup/partners?company_id={uuid}`
- `POST /api/setup/partners`
- `GET /api/setup/taxes?company_id={uuid}`
- `POST /api/setup/taxes`
- `GET /api/setup/products?company_id={uuid}`
- `POST /api/setup/products`
- `GET /api/setup/sequences?company_id={uuid}`
- `POST /api/setup/sequences`
- `GET /api/setup/certificates?company_id={uuid}`
- `POST /api/setup/certificates`

`POST /api/setup/certificates` recibe el `.p12` en Base64 y su clave; el backend lo guarda encriptado y lo usa para firmar cada factura al llamar al microservicio de firma.

Si el `.p12` usa un cifrado legado (por ejemplo, RC2), OpenSSL 3 debe cargar sus proveedores `default` y `legacy` **antes de iniciar PHP**. El archivo `config/openssl.cnf` ya los habilita. En PowerShell con PHP de XAMPP, inicia el servidor desde la misma terminal:

```powershell
$env:OPENSSL_CONF = (Resolve-Path .\config\openssl.cnf).Path
$env:OPENSSL_MODULES = 'C:\xampp\php\extras\ssl'
php artisan serve
```

Si PHP se ejecuta con Apache, define esas dos variables en el entorno del proceso de Apache y reinicia Apache. Revisa que `OPENSSL_MODULES` apunte al directorio que contiene `legacy.dll` en la instalación de PHP. Definirlas solo en `.env` no basta: Laravel carga `.env` después de que el proceso PHP se ha iniciado.

Si no quieres guardar el certificado en base de datos, configura `XML_SIGNER_KEYSTORE_PATH` y `XML_SIGNER_KEYSTORE_PASSWORD` en `.env`. Cuando esas variables existan, el backend usara ese archivo local como material de firma antes de consultar `digital_certificates`.

### Endpoints de facturacion

Base: `/api/invoices`

- `POST /api/invoices` crea factura; por defecto emite y ejecuta proceso SRI completo (`issue_now=true`).
- `POST /api/invoices/{document}/issue` reintenta/procesa una factura existente.
- `GET /api/invoices/{document}` consulta estado, respuesta SRI y logs.
- `GET /api/invoices/{document}/xml` devuelve XML generado.
- `GET /api/invoices/{document}/xml?signed=1` devuelve XML firmado.
- `POST /api/invoices/{document}/send-email` reenvía una factura autorizada con RIDE PDF y XML autorizado.

### Correo, recuperación y portal de clientes

El worker de cola también procesa el envío automático posterior a la autorización SRI y los enlaces de validación. En producción no uses `MAIL_MAILER=log`: configura un proveedor SMTP o transaccional real y mantén activo `php artisan queue:work`.

- La recuperación de contraseña usa un enlace de un solo uso que vence en 60 minutos.
- El portal valida cédula/RUC y correo mediante otro enlace de 60 minutos; la sesión temporal dura 8 horas por defecto.
- Consumidor final se consulta únicamente con la clave de acceso de 49 dígitos.
- RIDE y XML solo se exponen si el documento está autorizado.

### Flujo minimo recomendado

1. Crear compania.
2. Crear partner (cliente).
3. Crear impuesto.
4. Crear secuencia para `invoice`.
5. Registrar certificado digital.
6. Crear factura (`POST /api/invoices` con `issue_now=true`).

### Ejemplo rapido: registrar certificado

```json
{
  "company_id": "UUID_COMPANY",
  "certificate_base64": "MII...BASE64...==",
  "password": "clave-del-p12",
  "key_password": "opcional-si-aplica",
  "alias": null,
  "keystore_type": "pkcs12",
  "full_chain": true,
  "is_active": true
}
```

### Ejemplo rapido: crear y emitir factura

```json
{
  "company_id": "UUID_COMPANY",
  "partner_id": "UUID_PARTNER",
  "issue_now": true,
  "items": [
    {
      "description": "Servicio contable",
      "quantity": 1,
      "unit_price": 100.00,
      "discount": 0,
      "tax_id": "UUID_TAX_12"
    }
  ]
}
```

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
