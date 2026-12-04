# Notas de crédito electrónicas

El cliente web incorpora **Ventas → Notas de crédito**. También se puede empezar desde el detalle de una factura o desde una devolución POS. La revisión de importes la realiza el servidor usando los valores históricos de la factura.

## Despliegue

1. Desplegar el servidor y ejecutar:

       php artisan migrate --force
       php artisan optimize:clear
       php artisan config:cache

2. En Configuración → Secuencias, registrar una secuencia activa de tipo **Nota de crédito**, con el establecimiento, punto de emisión y último secuencial real. Producción exige esta configuración y no crea una secuencia automáticamente.
3. Desplegar el cliente compilado con npm run build.
4. Reiniciar el worker con php artisan queue:restart. Debe usar la misma base de datos, clave de cifrado y configuración del firmador que la API, y escuchar SRI_QUEUE (por defecto default).

Ejemplo de comando del worker:

    php artisan queue:work database --queue=default --sleep=3 --tries=5 --timeout=150

DB_QUEUE_RETRY_AFTER debe superar los 150 segundos de timeout del trabajo; el valor predeterminado del proyecto es 180. Si se configura otra cola con SRI_QUEUE, incluirla en --queue.

El certificado activo y el microservicio de firma se comparten con la emisión de facturas. El worker debe tener acceso a ambos.

## Ambientes y servicios del SRI

La empresa selecciona test o prod. El XML y la clave de acceso incluyen el ambiente correspondiente. Los servicios SOAP se seleccionan a partir del ambiente del comprobante, con los enlaces oficiales como valores predeterminados.

Se pueden configurar enlaces específicos mediante SRI_TEST_WSDL_RECEPCION, SRI_TEST_WSDL_AUTORIZACION, SRI_PROD_WSDL_RECEPCION y SRI_PROD_WSDL_AUTORIZACION.

Las variables existentes SRI_WSDL_RECEPCION y SRI_WSDL_AUTORIZACION se siguen usando para el ambiente declarado por SRI_ENVIRONMENT. Una URL oficial de pruebas para un comprobante de producción, o viceversa, produce un error explícito.

Los ensayos automatizados simulan firma y respuestas del SRI. La aceptación real requiere validar el flujo con el emisor y certificado correspondientes en certificación antes de utilizarlo en producción.

## Operación

- Se parte de una factura autorizada, de la misma empresa y ambiente, con comprador identificado.
- Devolución: se seleccionan cantidades; opcionalmente se reintegra inventario al autorizar.
- Descuento: se seleccionan importes sin IVA; se conserva la tarifa histórica y no se reintegra inventario.
- Anulación total: acredita toda la factura y exige que no existan ajustes ni devoluciones anteriores. Se valida el plazo de 12 meses.
- Una devolución POS vinculada determina las líneas y el importe. Su dinero e inventario ya procesados se conservan.
- Una factura transmitida a consumidor final no admite nota de crédito. Su devolución operativa se identifica como not_permitted para el flujo fiscal.
- Los borradores y notas en proceso o rechazadas reservan el importe de origen. Se impide exceder cantidades, base e impuestos acumulados, incluso con solicitudes concurrentes.
- Un borrador puede descartarse. Un rechazo de recepción puede descartarse si el SRI no recibió el documento. Las notas autorizadas permanecen inmutables; su anulación fiscal requiere el procedimiento oficial del SRI.

Al emitir se reserva un número independiente, se genera una clave con código de comprobante 04 y se guarda una instantánea. El XML notaCredito versión 1.1.0 se valida localmente contra el XSD oficial, antes y después de firmar. Los esquemas se encuentran en resources/sri.

La recepción y autorización usan el outbox y worker existentes. Si una recepción informa clave ya registrada (código 43), se consulta la autorización. Un timeout de autorización conserva la recepción aceptada para que el reintento no vuelva a enviarla.

## Aplicación económica e información histórica

La autorización y los efectos económicos se guardan en una transacción. Un trabajo repetido no repite los efectos:

1. Se concilia la devolución POS vinculada, si existe.
2. El crédito se aplica al saldo pendiente de la factura original.
3. Se reintegra inventario cuando fue solicitado y no se había procesado mediante POS.
4. El remanente queda como saldo a favor, visible en la nota y en Cartera.

El saldo a favor puede aplicarse a otra cuota autorizada del mismo cliente y moneda o registrarse como reembolso. El efectivo exige un turno abierto del usuario (o un administrador) con saldo suficiente. Los medios que requieren referencia la validan. Los reembolsos de efectivo generan un movimiento de caja y se incluyen en el cierre sin duplicar devoluciones POS.

La tabla credit_note_settlements conserva cada aplicación/reembolso. Las cuotas mantienen paid_amount como dinero cobrado y credited_amount como crédito aplicado. Su saldo descuenta ambos. Los reportes reconstruyen las aplicaciones por fecha y separan cobros de ajustes fiscales.

Las cifras originales de la factura y sus líneas permanecen intactas. La nota tiene sus propios importes e impuestos y los reportes fiscales la descuentan como documento autorizado.

El RIDE, XML autorizado, correo y portal del cliente identifican el comprobante como nota de crédito e incluyen la factura modificada y el motivo.

## Permisos y API

Se reutilizan documents.read, documents.create, documents.issue, documents.cancel y documents.send. Aplicar o reembolsar requiere payments.create.

Las rutas parten de /api/credit-notes: listado, opciones, source/{invoice}, preview, creación, detalle, issue, discard, receivables, apply, refund, xml, ride, ride-url y send-email.

Creación, emisión, descarte, aplicación y reembolso exigen Idempotency-Key. Los importes del crédito son calculados por el servidor. Una nota en borrador no se modifica: puede descartarse y crearse de nuevo.

## Referencias

- [Ficha técnica vigente y esquemas XML/XSD del SRI](https://www.sri.gob.ec/facturacion-electronica).
- [Reglas de anulación y consumidor final del SRI](https://www.sri.gob.ec/detalle-noticias?idnoticia=1160&marquesina=1).
- XSD obtenido del paquete oficial «XML y XSD Nota de Crédito», versión 1.1.0, publicado en la página anterior.
- [Esquema XMLDSIG del W3C](https://www.w3.org/TR/2002/REC-xmldsig-core-20020212/xmldsig-core-schema.xsd), conservado localmente sin el DTD externo para validar sin acceso a la red.
