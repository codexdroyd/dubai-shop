/**
 * Storefront progressive enhancements.
 *
 * Keep catalog navigation server-rendered so filtering remains usable without JavaScript.
 */
document.addEventListener('DOMContentLoaded', () => {
    const catalogForm = document.querySelector('[data-catalog-filters]');

    if (catalogForm) {
        const search = catalogForm.querySelector('input[type="search"]');
        let searchTimer;

        catalogForm.querySelectorAll('select[data-auto-submit]').forEach((select) => {
            select.addEventListener('change', () => catalogForm.requestSubmit());
        });

        if (search) {
            search.addEventListener('input', () => {
                window.clearTimeout(searchTimer);
                searchTimer = window.setTimeout(() => catalogForm.requestSubmit(), 350);
            });
        }
    }

    document.querySelectorAll('[data-confirm]').forEach((element) => {
        element.addEventListener('click', (event) => {
            const message = element.dataset.confirm;

            if (message && !window.confirm(message)) {
                event.preventDefault();
            }
        });
    });
});


// POS PWA enhancements: install prompt, safe static-asset caching, and fullscreen controls.
let deferredPwaInstallPrompt = null;
let cssFullscreenFallback = false;

const isStandalonePwa = () => window.matchMedia('(display-mode: standalone)').matches
    || window.navigator.standalone === true;

const updatePosFullscreenButton = () => {
    const active = Boolean(document.fullscreenElement) || cssFullscreenFallback;
    document.documentElement.classList.toggle('pos-fullscreen-mode', active);
    document.querySelectorAll('[data-pos-fullscreen]').forEach((button) => {
        button.setAttribute('aria-pressed', active ? 'true' : 'false');
        button.textContent = active ? 'Salir de pantalla completa' : 'Pantalla completa';
    });
};

window.addEventListener('beforeinstallprompt', (event) => {
    event.preventDefault();
    deferredPwaInstallPrompt = event;
    revealPwaInstallButton();
});

const revealPwaInstallButton = () => {
    document.querySelectorAll('[data-pwa-install]').forEach((button) => {
        button.hidden = false;
        button.disabled = false;
    });
};

window.addEventListener('appinstalled', () => {
    deferredPwaInstallPrompt = null;
    document.querySelectorAll('[data-pwa-install]').forEach((button) => {
        button.hidden = true;
    });
});

document.addEventListener('click', async (event) => {
    const fullscreenButton = event.target.closest('[data-pos-fullscreen]');

    if (fullscreenButton) {
        try {
            if (document.fullscreenElement) {
                await document.exitFullscreen();
            } else if (cssFullscreenFallback) {
                cssFullscreenFallback = false;
            } else if (document.documentElement.requestFullscreen) {
                await document.documentElement.requestFullscreen();
            } else {
                cssFullscreenFallback = true;
            }
        } catch (error) {
            console.warn('No se pudo cambiar el modo de pantalla completa.', error);
        }

        updatePosFullscreenButton();
        return;
    }

    const installButton = event.target.closest('[data-pwa-install]');

    if (!installButton) {
        return;
    }

    if (deferredPwaInstallPrompt) {
        deferredPwaInstallPrompt.prompt();
        await deferredPwaInstallPrompt.userChoice;
        deferredPwaInstallPrompt = null;
        installButton.hidden = true;
        return;
    }

    const isAppleMobile = /iphone|ipad|ipod/i.test(window.navigator.userAgent);

    if (isAppleMobile && !isStandalonePwa()) {
        window.alert('Para instalar Dubai Shop: pulsa Compartir en Safari y selecciona “Añadir a pantalla de inicio”.');
    }
});

document.addEventListener('fullscreenchange', updatePosFullscreenButton);
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && cssFullscreenFallback) {
        cssFullscreenFallback = false;
        updatePosFullscreenButton();
    }
});
document.addEventListener('livewire:navigated', () => {
    if (deferredPwaInstallPrompt) {
        revealPwaInstallButton();
    }
    updatePosFullscreenButton();
});
document.addEventListener('DOMContentLoaded', () => {
    updatePosFullscreenButton();

    if (deferredPwaInstallPrompt) {
        revealPwaInstallButton();
    }

    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register('/sw.js', { scope: '/' })
            .catch((error) => console.warn('No se pudo registrar el service worker de Dubai Shop.', error));
    }

    if (isStandalonePwa()) {
        document.querySelectorAll('[data-pwa-install]').forEach((button) => {
            button.hidden = true;
        });
    } else if (/iphone|ipad|ipod/i.test(window.navigator.userAgent)) {
        document.querySelectorAll('[data-pwa-install]').forEach((button) => {
            button.hidden = false;
        });
    }
});
