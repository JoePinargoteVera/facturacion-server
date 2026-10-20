# Seguridad del transporte

En producción, todas las conexiones entre las aplicaciones cliente y la API deben usar HTTPS con TLS 1.2 o superior. Los certificados deben ser válidos para el nombre del servidor y verificarse con una autoridad confiable.

Durante desarrollo local se puede usar HTTP en `localhost` o en el emulador, siempre que el servidor no se exponga a una red compartida. Esta excepción no aplica a versiones publicadas.

## API web

El ejemplo [nginx-tls.conf.example](../deploy/nginx-tls.conf.example) acepta TLS 1.2/1.3, envía HSTS y redirige HTTP a HTTPS. Antes de desplegarlo, cambia el dominio, las rutas de publicación, los certificados y el socket PHP-FPM. Mantén PHP-FPM accesible solo desde Nginx.

En producción configura URLs HTTPS y cookies seguras:

```dotenv
APP_ENV=production
APP_URL=https://facturacion.ejemplo.com
FRONTEND_URL=https://facturacion.ejemplo.com
WEB_FRONTEND_ORIGINS=https://facturacion.ejemplo.com
SESSION_SECURE_COOKIE=true
WEB_COOKIE_SECURE=true
```

La configuración del servidor rechaza URLs y orígenes web HTTP en producción. El cliente web usa `/api` como ruta relativa, así que comparte HTTPS con la web.

Para desarrollo web local, usa `ng serve` en `http://localhost:4200` y Laravel en `http://localhost:8000`. Configura `APP_ENV=local`, `APP_URL=http://localhost:8000`, `FRONTEND_URL=http://localhost:4200` y permite ese origen en `WEB_FRONTEND_ORIGINS`. Las cookies seguras pueden estar desactivadas solo en este entorno local.

## Aplicaciones móvil y escritorio

Las compilaciones de desarrollo móvil aceptan una API HTTP local. En Android usa `adb reverse tcp:8000 tcp:8000` con un teléfono conectado por USB, o `http://10.0.2.2:8000/api` en el emulador. El manifiesto debug permite HTTP; el manifiesto de publicación lo bloquea. iOS usa un plist debug separado para las pruebas locales.

Compila la versión de publicación con `npm run build` y configura en la app una URL HTTPS con TLS 1.2 o superior. Android de publicación bloquea tráfico claro e iOS conserva App Transport Security.

Electron en desarrollo conecta a PHP en `127.0.0.1` por HTTP. La aplicación empaquetada inicia un proxy local HTTPS con TLS 1.2 mínimo y fija el certificado esperado.

## Conexiones de salida en producción

Define `OPENSSL_CONF` antes de iniciar PHP-FPM y los workers, apuntando a `config/openssl.cnf`; limita a TLS 1.2 o superior las conexiones TLS de OpenSSL.

- `XML_SIGNER_URL` debe usar HTTPS en producción, excepto cuando conecta por HTTP a un hostname privado `*.railway.internal` de Railway. Railway transporta el tráfico entre servicios por su red privada cifrada con WireGuard. Los `SRI_WSDL_*` deben usar HTTPS; la API verifica los certificados y restringe SOAP a TLS 1.2 o TLS 1.3.
- Si PostgreSQL es remoto, usa `DB_SSLMODE=verify-full` y configura su CA con `DB_SSLROOTCERT`.
- Para SMTP usa STARTTLS (`MAIL_SCHEME=smtp`) o TLS implícito (`MAIL_SCHEME=smtps`) y `MAIL_REQUIRE_TLS=true`.

## Verificación del despliegue

Confirma que el puerto público rechace TLS 1.0 y 1.1, acepte TLS 1.2 o 1.3, presente un certificado válido y no procese solicitudes de la aplicación por HTTP. La terminación TLS se configura en el servidor que recibe la conexión.
