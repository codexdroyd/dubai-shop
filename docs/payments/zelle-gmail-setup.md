# Configurar verificación Zelle mediante Gmail

Guía para conectar el buzón que recibe alertas de Zelle con Dubai Shop. Gmail API se usa con permiso de solo lectura y los correos se guardan como pistas de conciliación. Un email no garantiza por sí solo que los fondos estén disponibles: la confirmación final permanece bajo revisión humana.

## 1. Preparar Gmail

1. Usa una cuenta dedicada o controlada por la tienda que reciba las alertas Zelle.
2. Configura en Zelle/banco las notificaciones de depósitos recibidos hacia ese buzón.
3. Realiza una operación de prueba y confirma que el correo llega. Anota remitente y asunto para adaptar la búsqueda.
4. Evita conectar una cuenta personal que contenga correo innecesario.

## 2. Crear proyecto Google Cloud y activar Gmail API

1. Abre https://console.cloud.google.com/ y crea un proyecto, por ejemplo Dubai Shop Zelle Reconciliation.
2. Selecciona el proyecto y entra a APIs & Services → Library.
3. Busca Gmail API y pulsa Enable.
4. Abre Google Auth Platform → Branding y completa nombre, correo de soporte y contacto.
5. En Audience selecciona External si es Gmail personal. Durante Testing agrega el buzón receptor en Test users.
6. En Data Access agrega únicamente el scope https://www.googleapis.com/auth/gmail.readonly.
7. Guarda. Para pruebas deja la app en Testing y autoriza solo usuarios controlados. Antes de uso público revisa la verificación OAuth de Google para scopes sensibles/restringidos.

## 3. Crear credenciales OAuth

1. En Google Auth Platform → Clients pulsa Create Client.
2. Selecciona Web application para el backend Laravel.
3. Nombra el cliente Dubai Shop Laravel Backend.
4. Añade el redirect URI exacto que utilizará el callback OAuth cuando se habilite en la app. No inventes la URL; debe ser el callback HTTPS del despliegue.
5. Crea el cliente y guarda Client ID y Client Secret en el gestor de secretos del servidor.
6. Autoriza el buzón con scope readonly y acceso offline para obtener un refresh token. Si Google no devuelve refresh token, revoca el permiso anterior y repite el consentimiento offline/forzado. Nunca compartas tokens por chat ni los subas a Git.

La app ya puede renovar access tokens backend-side usando refresh token. La autorización inicial y conexión/desconexión OAuth autogestionada dentro del panel aún no están implementadas; se debe hacer una autorización inicial administrada.

## 4. Configurar el .env del servidor

```dotenv
GMAIL_ZELLE_CLIENT_ID=tu-client-id.apps.googleusercontent.com
GMAIL_ZELLE_CLIENT_SECRET=tu-client-secret
GMAIL_ZELLE_REFRESH_TOKEN=tu-refresh-token
GMAIL_ZELLE_ACCESS_TOKEN=
GMAIL_ZELLE_TOKEN_URL=https://oauth2.googleapis.com/token
GMAIL_ZELLE_QUERY=from:(zelle OR notifications@zelle.com) newer_than:14d
```

Client ID, Client Secret y Refresh Token son necesarios para refrescar OAuth. Access Token es opcional; el backend lo renueva cuando expira o Gmail responde 401. Ajusta QUERY al remitente real; una alternativa tras probar sería subject:(Zelle) newer_than:30d. No coloques secretos en .env.example, Git, Vite ni código del navegador.

Después de configurar:

```bash
php artisan config:clear
php artisan migrate --force
php artisan zelle:gmail-sync --limit=10
```

El comando informa cuántos mensajes se encontraron, crearon o actualizaron. Ante errores OAuth revisa logs, scope, estado Testing/Test users y validez del refresh token. No registres tokens en logs.

## 5. Activar el scheduler

Laravel programa la sincronización cada minuto cuando hay credenciales. Configura cron en el servidor:

```cron
* * * * * cd /ruta/a/dubai-shop && php artisan schedule:run >> /dev/null 2>&1
```

Reemplaza la ruta por la ubicación real. Comprueba logs y evita ejecutar scheduler en varios servidores sin locking distribuido.

## 6. Revisar en la app y límites actuales

- Los correos se guardan en gmail_zelle_inbox_candidates con Gmail message ID único.
- La sincronización evita duplicados y preserva nota/estado de revisión manual.
- La pantalla Filament dedicada para revisar candidatos y asociarlos a pagos está en la próxima fase. Por ahora revisa pagos en la sección Pagos existente y valida referencia/comprobante.
- Un email nunca aprueba pagos, confirma pedidos ni libera inventario automáticamente.

## Checklist de configuración

- [ ] Gmail de tienda recibe alertas reales de Zelle.
- [ ] Gmail API está habilitada en el proyecto Cloud correcto.
- [ ] Scope readonly concedido solamente.
- [ ] Buzón autorizado como test user durante Testing.
- [ ] Refresh token guardado como secreto en el servidor.
- [ ] QUERY devuelve alertas reales, no correo irrelevante en exceso.
- [ ] zelle:gmail-sync termina correctamente.
- [ ] Scheduler Laravel está activo y no duplica mensajes.
- [ ] Aprobación final sigue siendo manual.

## Documentación oficial

- Gmail API OAuth server-side: https://developers.google.com/workspace/gmail/api/auth/web-server
- Gmail API quickstart: https://developers.google.com/workspace/gmail/api/quickstart/nodejs
- Google OAuth verification: https://support.google.com/cloud/answer/13461325?hl=en
