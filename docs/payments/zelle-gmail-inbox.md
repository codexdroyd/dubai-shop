# Gmail + Zelle: bandeja de conciliación

## Flujo implementado

1. El monitor consulta Gmail mediante la API de solo lectura y OAuth refresh token.
2. La sincronización guarda los mensajes como candidatos en `gmail_zelle_inbox_candidates`.
3. `gmail_message_id` tiene índice único para evitar duplicados entre sondeos.
4. Al actualizar un mensaje ya existente se refrescan los metadatos, pero se conserva la decisión y nota de revisión manual.

## Seguridad y límites

- Un correo, asunto, remitente o snippet no es confirmación bancaria independiente.
- Esta persistencia no cambia el estado de un Payment u Order ni libera reservas de inventario.
- La coincidencia de importe, moneda USD, referencia, destinatario, ventana temporal y unicidad deberá verificarse contra los datos de la operación en un paso posterior.
- La aprobación final debe seguir usando el flujo de revisión existente y el servicio transaccional de pagos.
- Gmail message IDs se conservan como claves de deduplicación; no guardar tokens OAuth en esta tabla.

## Configuración

Mantener las variables OAuth ya documentadas en `.env`: `GMAIL_ZELLE_REFRESH_TOKEN`, `GMAIL_ZELLE_CLIENT_ID`, `GMAIL_ZELLE_CLIENT_SECRET` y `GMAIL_ZELLE_QUERY`. Usar scope Gmail readonly y una cuenta dedicada autorizada para recibir alertas de Zelle.
