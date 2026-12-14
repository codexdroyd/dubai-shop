# Instalar Dubai Shop POS como aplicación (PWA)

Dubai Shop puede instalarse desde el navegador como una aplicación independiente. La PWA mejora el acceso al POS y elimina la interfaz habitual del navegador; no convierte las operaciones de caja en operaciones sin conexión.

## Requisitos

- Acceder al sitio mediante HTTPS (o localhost durante desarrollo).
- Usar una versión actualizada de Chrome, Edge o Safari.
- Iniciar sesión con un usuario autorizado para operar el POS.

## Android (Chrome)

1. Abre la dirección HTTPS de Dubai Shop e inicia sesión.
2. Entra en **Terminal de ventas**.
3. Si Chrome ofrece la instalación, pulsa **Instalar** en el encabezado del POS. También puedes abrir el menú ⋮ y elegir **Instalar aplicación** o **Añadir a pantalla de inicio**.
4. Confirma la instalación.
5. Abre **Dubai POS** desde el icono creado en la pantalla de inicio.

## iPad / iPhone (Safari)

1. Abre Dubai Shop en Safari e inicia sesión.
2. Entra en **Terminal de ventas** y pulsa **Instalar** si aparece la ayuda.
3. En el menú Compartir de Safari, selecciona **Añadir a pantalla de inicio**.
4. Confirma y abre la aplicación desde el nuevo icono.

## Computadora (Chrome o Edge)

1. Abre el POS mediante HTTPS.
2. Usa el icono de instalación que muestra el navegador en la barra de direcciones o el botón **Instalar** del POS cuando esté disponible.
3. Confirma la instalación y abre Dubai POS desde el escritorio o el menú de aplicaciones.

## Pantalla completa

Dentro de una caja abierta, pulsa **Pantalla completa** en el encabezado del POS. El modo oculta la navegación lateral y la barra superior de Filament para aprovechar el área disponible. Pulsa **Salir de pantalla completa** o la tecla Escape para volver.

En una PWA instalada, la ventana ya se abre sin las barras del navegador. El botón de pantalla completa sigue disponible cuando el navegador/plataforma admite Fullscreen API.

## Datos y conectividad

- El inicio de sesión, las ventas, los pagos, el inventario y la caja siguen dependiendo del servidor y de la conexión.
- El service worker solo almacena el manifiesto, los iconos y los recursos versionados de Vite (/build/assets/).
- No se almacenan páginas autenticadas, respuestas de Livewire, datos de clientes, pedidos ni solicitudes de API.
- No se habilita venta offline ni sincronización posterior de transacciones.

Si no aparece la opción de instalar, comprueba que el sitio esté servido por HTTPS, que el manifiesto y los iconos respondan correctamente y que el navegador admita instalación PWA.
