# Auditoría de consistencia y flujo de venta POS

**Fecha:** 13 de diciembre de 2026  
**Base revisada:** `main` en `32e085d928a9fb6bc870438ea195e79078a5576c`  
**Cambios documentales:** rama `docs/audit-pos-sale-flow-2026-12-13`  
**Alcance:** lectura de la implementación POS, servicios, tests de feature y documentación; no se ejecutó checkout manual en servidor ni hardware real.

## Resumen

El POS cuenta con flujo avanzado: sesión/terminal/almacén, catálogo filtrado por moneda, cantidad rápida, barcode, reglas de precio y descuento, pagos efectivo/Zelle/mixto, movimientos de caja, inventario, devoluciones, recibos y reportes. El commit base implementa la política CUP/USD y elimina captura de identidad del comprador desde la venta POS.

**Resultado:** revisión documental y estática favorable en las reglas principales; quedan riesgos de consistencia documental y aceptación transaccional que deben resolverse mediante pruebas/CI y ejecución de escenarios antes de declarar el flujo listo para producción.

## Evidencias revisadas

- `app/Filament/Pages/PosSales.php`: filtra catálogo por moneda de sesión, almacén de terminal, valida variantes y cantidades, comprueba stock al editar/agregar, limita monedas al abrir sesión a CUP/USD, permite Zelle solo cuando sesión USD, llama a `RatesService` para tasas y expone cantidades/preview de pago.
- `app/Services/Pos/PosSaleService.php` y servicios POS relacionados: son el punto clave para confirmar revalidación transaccional, movimientos de stock/caja, descuento y protección frente a reintentos.
- Tests feature: `PosSaleTest`, `PosSalesInterfaceTest`, `PosCashSessionTest`, `PosRefundsTest`, `PosPricingRulesTest`, `ElToqueRatesServiceTest`.
- Último commit inspeccionado: `32e085d9`, mensaje de commit confirma restricciones CUP/USD, eliminación de captura POS y pruebas/regresiones actualizadas.
- Workflow Laravel tests para ese commit: concluido con `success`.

## Hallazgos y riesgos

### 1. Monedas

- La apertura de sesión acepta CUP/USD y el catálogo usa la moneda de la sesión.
- Zelle manual queda disponible solo en USD; efectivo se ofrece en ambos contextos.
- La conversión depende de elTOQUE; verificar tasa ausente, alias, datos caducados, rounding, conversión inversa y que la tasa aplicada a una venta quede congelada en su registro. Un widget informativo no debe ser la fuente implícita de un precio persistido.
- La política actual es CUP/USD en el producto; EUR/MLC pueden aparecer en payloads o documentación antigua, pero deben ignorarse/rechazarse en las rutas operativas.

### 2. Precio, descuentos y total

- La interfaz calcula subtotales desde líneas y `PosPricingService`; el descuento de orden se aplica aparte.
- Debe existir una sola fuente autoritativa de cálculo y el servicio de creación de venta debe recalcular precio/descuento del lado servidor, no aceptar totales enviados por Livewire.
- Cubrir redondeo de descuento por línea/orden, precio de variante, reglas bloqueadas, cantidad grande y modificación de precio entre preview y confirmación.

### 3. Stock y concurrencia

- La interfaz verifica disponibilidad al añadir y editar cantidad, útil para feedback, pero no evita por sí sola una venta concurrente de la última unidad.
- El checkout debe validar y descontar stock en una transacción con locking/operación atómica; probar dos ventas concurrentes, doble clic, retry y variante/producto para evitar stock negativo o doble movimiento.
- Venta confirmada debe emitir movimiento de inventario ligado a la venta y no descontar nuevamente por reintento.

### 4. Caja y pago

- Sesión, terminal, almacén, cajero, moneda, límite y métodos deben comprobarse nuevamente al guardar la venta.
- Probar efectivo recibido menor/igual/mayor que el total; cambio, saldo pendiente y conciliación de caja.
- Zelle requiere referencia/comprobante y revisión; no confundir enviado con aprobado/pagado. En pago mixto, suma exacta y distribución deben quedar auditadas; solo efectivo altera caja física.
- Validar que las tasas CUP/USD se guardan como snapshot cuando la conversión afecta el pago y no se recalculan en informes históricos.

### 5. Venta anónima POS

- La interfaz y flujo POS no deben capturar ni vincular nombre, correo, teléfono, cuenta o notas personales del comprador.
- La referencia de pago y comprobante no son datos de identidad obligatorios; mantenerlos mínimos, privados y con acceso restringido.
- Esta regla es específica del POS; el storefront conserva su checkout y cuentas de cliente conforme a su política.
- Recursos y modelos administrativos de fidelización aún visibles en el árbol de código son legado separado; confirmar que no aparecen en la caja ni se disparan en venta/reembolso POS. Si se quieren eliminar por completo, requiere una tarea de limpieza de datos, recursos, permisos y migraciones con cuidado de históricos.

### 6. Documentación

- README y guía de puesta en marcha contenían EUR como moneda operativa.
- La guía describía alta/búsqueda/asociación de clientes POS y un apartado de fidelización, incompatible con la política reciente.
- Estado del proyecto tenía fecha y entrega de referencia previas a las últimas integraciones.
- Documentos actualizados en esta rama y esta auditoría agregada; no se modifica main hasta merge.

## Matriz de pruebas para aceptar el flujo

| Caso | Resultado esperado |
|---|---|
| Abrir caja CUP/USD | Permitido; EUR/MLC rechazados |
| Producto de moneda diferente a sesión | No aparece/no se puede agregar |
| SKU/barcode/variante | Resuelve exactamente el artículo correcto |
| Cantidad grande | Admite cantidad razonable y revalida stock al confirmar |
| Stock insuficiente | Venta bloqueada sin movimiento parcial |
| Precio/descuento alterado en cliente | El servidor recalcula o rechaza |
| Doble submit/retry | Una venta, un cobro y un movimiento de stock |
| Dos cajeros venden última unidad | Una venta exitosa como máximo; stock nunca negativo |
| Efectivo bajo/justo/superior | Saldo/cobro/cambio correctos y conciliados |
| Zelle en CUP | No disponible/rechazado |
| Zelle USD pendiente | No contabiliza como aprobado antes de autorización |
| Pago mixto | Componentes suman total, allocation auditable y caja solo con efectivo |
| Tasa elTOQUE no disponible | Mensaje/fallback explícito; no inventa ni aplica tasa inválida |
| Tasa de conversión histórica | Snapshot estable tras cambio de tasa |
| Devolución parcial | Aprobación, reembolso por método original, stock según disposición, idempotencia |
| POS sin identidad | No hay campos ni relaciones cliente ni fidelización activada |

## Estado de verificación

- [x] Revisión de commit, documentación y archivos principales del POS.
- [x] CI Laravel tests del commit base consultado: `success`.
- [x] Documentación actualizada en rama de auditoría para CUP/USD y POS anónimo.
- [ ] Ejecutar suite completa actualizada (PHP 8.4/8.5, frontend build y auditorías).
- [ ] Confirmar que la suite cubre todos los escenarios de la matriz.
- [ ] Ejecutar flujo E2E en entorno desplegado con datos ficticios.
- [ ] Prueba de concurrencia/doble submit y conciliación real de caja.
- [ ] Aceptación de impresora, gaveta y lector en terminales físicos.
- [ ] Aceptación operativa de producción (HTTPS, SMTP, workers, backup/restore, monitoreo).

**Conclusión:** no se recomienda declarar POS listo para producción solo por el CI verde. Los puntos de mayor riesgo son stock concurrente/idempotencia, snapshot de tasa y pago mixto, y comprobar que el legado de fidelización no participa en la venta anónima. Esta rama propone documentación y checklist, no afirma que las pruebas pendientes ya hayan sido ejecutadas.
