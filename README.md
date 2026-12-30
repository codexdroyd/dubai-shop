# Dubai Shop — Clásico Dubai

Tienda online premium construida con Laravel 13 y Filament 5, con escaparate público Blade e identidad visual negro obsidiana y dorado champagne.

## Estado actual

**Corte documental: 13 de diciembre de 2026.** La entrega más reciente revisada restringe la operación a CUP/USD y elimina la captura de identidad del comprador en las ventas POS (commit `32e085d9`, PR #16 del tramo reciente). El asistente de banners genera prompts para usar manualmente en ChatGPT; no utiliza la API de OpenAI.

Consulta primero:
- [Guía de configuración de la tienda y del POS](docs/store-and-pos-setup.md)
- [Estado actual del proyecto](docs/project-status.md)
- [Auditoría de consistencia y flujo de venta POS](docs/pos-consistency-audit.md)
- [Hoja de ruta](ROADMAP.md)
- [Arquitectura técnica](docs/architecture.md)
- [Modelo de dominio](docs/domain-model.md)
- [Preparación para producción](docs/production-readiness.md)
- [Operación logística y seguimiento](docs/logistics-and-tracking.md)
- [Notificaciones transaccionales](docs/transactional-notifications.md)
- [Asistente de IA para banners](docs/ai-banner-workflow.md)
- [Control de acceso administrativo](docs/admin-access-control.md)
- [Puesta en marcha de la integración con SocialPublicator](docs/integrations/connection-setup.md)

## Stack

- PHP 8.4+ (CI valida PHP 8.4 y 8.5).
- Laravel 13.
- Filament 5 para administración.
- Blade y controladores Laravel para el escaparate público.
- Livewire como parte de Filament 5; el storefront no es una aplicación Livewire.
- Tailwind CSS 4 y Vite 8.
- Eloquent y migraciones Laravel.
- GitHub Actions para pruebas, auditorías y compilación frontend.

## Funcionalidades principales

- Catálogo con categorías, marcas, productos, variantes, imágenes, búsqueda, filtros y disponibilidad.
- Importación de categorías, marcas y productos desde Excel/CSV.
- Carrito y checkout de invitado, pedidos, inventario y reservas.
- Pagos manuales Zelle (USD) y efectivo contra entrega según configuración de tienda.
- POS con sesión/terminal/almacén, ventas en CUP/USD, cantidades editables, barcode, reglas de precio/descuento, efectivo, Zelle manual en USD, pagos mixtos, caja, recibos, devoluciones e informes.
- Las ventas POS se registran como consumidor final y no capturan ni vinculan datos personales del comprador.
- Tarifas de envío configurables; operación inicial restringida a Guantánamo y compromiso de 24 horas.
- Cuentas de clientes, historial de pedidos y direcciones de envío en la tienda online; esta funcionalidad es independiente de la política anónima del POS.
- Notificaciones transaccionales editables desde Filament y procesadas mediante colas.
- Gestión logística, repartidores, seguimiento privado e intentos de entrega.
- CMS de banners, páginas y menús.
- Diseño público y panel administrativo premium negro/dorado.
- Español e inglés, con posibilidad de incorporar idiomas mediante traducciones.
- Asistente para generar prompts de imágenes de banners con ChatGPT.

## Monedas del POS

La política operativa vigente es exclusivamente **CUP y USD**. Catálogo POS, sesión de caja, pagos, límites, arqueos, cambios y reportes deben validar estas dos monedas. EUR, MLC y otras tasas que pudieran llegar en respuestas de elTOQUE no habilitan una moneda de venta.

La tasa USD de elTOQUE se utiliza para el widget y conversiones explícitamente implementadas. El precio base de producto no debe modificarse por la tasa informativa; las conversiones aplicadas a un cobro deben registrar un snapshot auditable.

## POS sin datos de cliente

El POS no solicita ni almacena nombre, correo, teléfono, cuenta de usuario, cliente vinculado ni notas personales del comprador. No debe ofrecer búsqueda/alta de cliente, historial asociado ni puntos de fidelización en el terminal de venta. Esta política no elimina los datos necesarios para la compra y entrega de la tienda online ni modifica retroactivamente históricos.

## Requisitos

PHP 8.4+, Composer 2, Node.js 22+ y npm. La base de datos debe ser compatible con Laravel 13 y los drivers del proyecto.

## Instalación local

```bash
composer install
cp .env.example .env
php artisan key:generate
# Configura base de datos y demás variables en .env
php artisan migrate
npm ci
npm run build
php artisan serve
```

Panel administrativo: `/admin`. `php artisan serve` es solo para desarrollo, nunca producción.

Para desarrollo:
```bash
npm run dev
php artisan test
```

## Comprobaciones de preparación para producción

Antes de publicar, revisa [docs/production-readiness.md](docs/production-readiness.md) y ejecuta:

```bash
php artisan app:production-readiness
composer audit
npm audit --audit-level=high
php artisan test
npm run build
```

El preflight valida configuración y conectividad básica; no sustituye HTTPS, SMTP, workers, backup/restauración, monitoreo ni aceptación funcional manual.

## Contribución

- No trabajar directamente sobre `main`.
- Crear una rama por fase/cambio.
- Revisar estado del repositorio y CI antes de implementar.
- Mantener reglas comerciales fuera de componentes de interfaz.
- Añadir tests para reglas de negocio y regresiones.
- Ejecutar tests, auditorías y build antes de abrir PR.
- No integrar cambios en `main` sin aprobación explícita.

## Auditoría POS

La [auditoría de consistencia y flujo de venta](docs/pos-consistency-audit.md) registra evidencias, riesgos, matriz de aceptación y pruebas pendientes. La revisión de código/documentación y un CI verde no equivalen a una venta E2E aceptada en producción.
