const toggle = document.getElementById('pfa-dark-mode');

if (toggle) {
    const storageKey = 'bsTheme';
    let storedTheme;
    try {
        storedTheme = localStorage.getItem(storageKey);
    } catch {
        // The current page can still switch themes with storage unavailable.
    }

    toggle.checked = storedTheme !== 'light';
    const applyTheme = () => {
        document.documentElement.dataset.tblrTheme = toggle.checked ? 'dark' : 'light';
    };
    applyTheme();

    toggle.addEventListener('change', () => {
        applyTheme();
        try {
            localStorage.setItem(storageKey, document.documentElement.dataset.tblrTheme);
        } catch {
            // Keep the selection for the current page.
        }
    });
}
