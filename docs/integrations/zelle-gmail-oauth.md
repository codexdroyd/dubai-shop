# Gmail OAuth para monitor Zelle

El monitor consulta Gmail en modo de solo lectura para recopilar notificaciones que un operador pueda revisar. Un correo no constituye prueba bancaria suficiente y **nunca aprueba automáticamente un pago, pedido o salida de inventario**.

## Configuración

Configura estas variables en el entorno del servidor (no las publiques en Git ni en logs):

- `GMAIL_ZELLE_ACCESS_TOKEN`: access token opcional inicial; puede expirar.
- `GMAIL_ZELLE_REFRESH_TOKEN`: refresh token OAuth de Google.
- `GMAIL_ZELLE_CLIENT_ID`: ID de cliente OAuth.
- `GMAIL_ZELLE_CLIENT_SECRET`: secreto de cliente OAuth.
- `GMAIL_ZELLE_TOKEN_URL`: opcional; por defecto `https://oauth2.googleapis.com/token`.
- `GMAIL_ZELLE_QUERY`: consulta Gmail; por defecto busca notificaciones recientes relacionadas con Zelle.

En Google Cloud, habilita Gmail API y crea credenciales OAuth para una aplicación de servidor. Autoriza únicamente la cuenta de Gmail operativa y solicita el alcance mínimo `https://www.googleapis.com/auth/gmail.readonly`. El refresh token debe obtenerse mediante el flujo de consentimiento OAuth de Google y custodiarse como secreto de producción.

## Renovación

El servicio usa el access token configurado o almacenado temporalmente en caché. Si Gmail responde HTTP 401, solicita un token nuevo usando el refresh token y reintenta esa petición una sola vez. El token renovado se almacena en caché con margen antes de su expiración. Para despliegues con varios workers/instancias, configura un cache compartido y protegido.

No se persiste el refresh token ni se muestra en la interfaz. La revocación, rotación y obtención inicial del consentimiento siguen siendo tareas operativas externas. Un error OAuth detiene la lectura y no modifica el estado de ningún pago.

## Seguridad y límites

- Usa HTTPS, secretos de entorno/secret manager y acceso de mínimo privilegio.
- Evita registrar headers de autorización, tokens o cuerpos completos de correos.
- El contenido del correo es evidencia no confiable; requiere revisión y conciliación con importe, referencia y movimiento entrante.
- No se debe liberar inventario ni marcar órdenes como pagadas basándose únicamente en una notificación Gmail.
