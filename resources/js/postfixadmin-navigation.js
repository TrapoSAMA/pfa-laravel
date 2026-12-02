import 'bootstrap/js/dist/collapse';
import Dropdown from 'bootstrap/js/dist/dropdown';

// Derived from Postfix Admin templates/index.tpl, GPL-2.0-or-later.
const navigation = document.getElementById('pfa-navigation');

if (navigation) {
    const toggler = navigation.closest('.navbar').querySelector('.navbar-toggler');
    const dropdowns = Array.from(navigation.querySelectorAll('[data-bs-toggle="dropdown"]'));

    for (const toggle of dropdowns) {
        const dropdown = toggle.closest('.dropdown');
        const menu = dropdown.querySelector('.dropdown-menu');
        const instance = Dropdown.getOrCreateInstance(toggle);
        let closeTimer;
        let keyboardActive = false;

        const cancelClose = () => window.clearTimeout(closeTimer);
        const scheduleClose = () => {
            cancelClose();
            closeTimer = window.setTimeout(() => {
                if (!keyboardActive && !menu.contains(document.activeElement)) {
                    instance.hide();
                }
            }, 200);
        };
        const isDesktopMouse = (event) =>
            event.pointerType === 'mouse' && getComputedStyle(toggler).display === 'none';

        dropdown.addEventListener('pointerenter', (event) => {
            if (!isDesktopMouse(event)) {
                return;
            }

            cancelClose();
            keyboardActive = false;
            for (const other of dropdowns) {
                if (other !== toggle) {
                    Dropdown.getInstance(other)?.hide();
                }
            }

            const focused = document.activeElement;
            instance.show();
            if (document.activeElement === toggle && focused !== toggle) {
                toggle.blur();
                focused?.focus({ preventScroll: true });
            }
        });
        for (const section of menu.querySelectorAll('details')) {
            const summary = section.querySelector('summary');
            let openTimer;
            const cancelOpen = () => window.clearTimeout(openTimer);

            summary.addEventListener('pointerenter', (event) => {
                if (isDesktopMouse(event) && !section.open) {
                    openTimer = window.setTimeout(() => {
                        section.open = true;
                    }, 220);
                }
            });
            summary.addEventListener('pointerleave', cancelOpen);
            summary.addEventListener('click', cancelOpen);
            const submenu = section.querySelector('.pfa-nav-submenu');
            section.addEventListener('toggle', () => {
                submenu.classList.remove('pfa-nav-submenu-start');
                if (section.open && getComputedStyle(toggler).display === 'none') {
                    const viewportWidth = document.documentElement.clientWidth;
                    const panel = submenu.getBoundingClientRect();
                    const group = section.getBoundingClientRect();
                    if (panel.right > viewportWidth && group.left >= panel.width) {
                        submenu.classList.add('pfa-nav-submenu-start');
                    }
                }
            });
        }

        dropdown.addEventListener('pointerleave', (event) => {
            if (isDesktopMouse(event)) {
                scheduleClose();
            }
        });
        dropdown.addEventListener('keydown', () => {
            keyboardActive = true;
            cancelClose();
        });
        dropdown.addEventListener('focusout', (event) => {
            if (!dropdown.contains(event.relatedTarget)) {
                keyboardActive = false;
                if (!dropdown.matches(':hover') && getComputedStyle(toggler).display === 'none') {
                    scheduleClose();
                }
            }
        });
    }
}

const domainPicker = document.querySelector('[data-pfa-domain-picker]');
domainPicker?.addEventListener('change', () => domainPicker.form.requestSubmit());
