# Conciliación Zelle con Gmail (MVP detector)

El monitor Gmail de esta primera etapa consulta la API Gmail en modo lectura y devuelve mensajes candidatos para una revisión de pagos. **No confirma pagos, no cambia el estado de Payment/Order y no libera inventario.** Un email es una señal de conciliación, no una prueba definitiva de que los fondos están disponibles en la cuenta bancaria.

## Configuración

1. Crear un proyecto en Google Cloud y habilitar Gmail API.
2. Autorizar una cuenta de Gmail dedicada que reciba las notificaciones Zelle.
3. Obtener un token OAuth con el alcance mínimo necesario: `https://www.googleapis.com/auth/gmail.readonly`.
4. Configurar en el entorno del servidor `GMAIL_ZELLE_ACCESS_TOKEN` y opcionalmente `GMAIL_ZELLE_QUERY`. No guardar credenciales en el repositorio, en el POS ni en mensajes de clientes.
5. Configurar un proceso backend/administrativo para ejecutar `GmailZelleNotificationMonitor::candidates()` y presentar los candidatos en una bandeja de revisión.

Consulta de ejemplo:
`from:(zelle OR notifications@zelle.com) newer_than:14d`

La búsqueda depende del remitente y formato de las notificaciones reales; ajustar el query tras validar la cuenta receptora. El monitor solo devuelve ID, hilo, fecha, remitente, asunto y snippet. No descarga el cuerpo completo ni adjuntos.

## Limitaciones y siguientes pasos

- El MVP recibe un access token OAuth suministrado por configuración; no implementa el consentimiento OAuth, almacenamiento/rotación de refresh token ni conexión administrable desde Filament. El token de acceso suele expirar, por lo que debe renovarse mediante un proceso OAuth seguro antes de usarlo en producción.
- El detector aún no coteja importe, beneficiario, identificador bancario ni pagos pendientes y no persiste mensajes como evidencia.
- Próxima etapa: OAuth con refresh token cifrado, cola/scheduler, registro idempotente por Gmail message ID, pantalla de revisión, reglas de coincidencia y auditoría.
- La confirmación definitiva debe seguir pasando por `PaymentStatusService::approve()` después de validación humana o evidencia bancaria confiable. No aprobar automáticamente solo por texto de correo.
- Google puede exigir verificación de la app y evaluación de seguridad para scopes restringidos en despliegues externos. Revisar las políticas vigentes antes de habilitarlo para usuarios finales.
