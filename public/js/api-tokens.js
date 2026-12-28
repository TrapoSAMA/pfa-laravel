function enableCopy(input, button) {
    button.hidden = false;
    button.addEventListener('click', async () => {
        input.select();
        try {
            await navigator.clipboard.writeText(input.value);
            const icon = button.querySelector('i');
            icon.classList.replace('ti-copy', 'ti-check');
            setTimeout(() => icon.classList.replace('ti-check', 'ti-copy'), 1800);
        } catch {
            input.focus();
        }
    });
}

enableCopy(document.getElementById('api-base-url'), document.getElementById('copy-api-url'));

const tokenInput = document.getElementById('issued-token');
if (tokenInput) {
    enableCopy(tokenInput, document.getElementById('copy-token'));
    window.addEventListener('pagehide', () => {
        tokenInput.value = '';
        tokenInput.removeAttribute('value');
        tokenInput.closest('section').hidden = true;
    });
}
