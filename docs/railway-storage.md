# Almacenamiento en Railway

Configura `OBJECT_STORAGE_DRIVER=railway` en el servicio desplegado. En desarrollo local, usa `OBJECT_STORAGE_DRIVER=local` si no tienes credenciales de buckets.

| Variables | Uso |
| --- | --- |
| `IMAGES_BUCKET`, `IMAGES_KEY`, `IMAGES_SECRET`, `IMAGES_REGION`, `IMAGES_ENDPOINT` | Imágenes de productos en `railway_imagenes`. |
| `CERTS_BUCKET`, `CERTS_KEY`, `CERTS_SECRET`, `CERTS_REGION`, `CERTS_ENDPOINT` | Certificados PKCS#12 en `railway_certificados`. |

Usa el nombre de bucket de la API S3 y el endpoint base que Railway muestra en **Credentials**. Los buckets Railway son privados; la API entrega URLs prefirmadas para mostrar imágenes y vencen a los siete días. El bucket de certificados sólo se lee desde el backend. Los adjuntos de compras y gastos continúan en el disco `local`.

Las imágenes y certificados que ya existan en Supabase o Appwrite no se copian automáticamente. Migra esos objetos a sus rutas equivalentes en Railway antes de retirar los servicios anteriores si necesitas conservarlos.
