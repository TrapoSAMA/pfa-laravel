const tokenInput = document.getElementById('issued-token');
const copyToken = document.getElementById('copy-token');
copyToken.hidden = false;
copyToken.addEventListener('click', async () => {
    tokenInput.select();
    try {
        await navigator.clipboard.writeText(tokenInput.value);
        const icon = copyToken.querySelector('i');
        icon.classList.replace('ti-copy', 'ti-check');
        setTimeout(() => icon.classList.replace('ti-check', 'ti-copy'), 1800);
    } catch {
        tokenInput.focus();
    }
});
window.addEventListener('pagehide', () => {
    tokenInput.value = '';
    tokenInput.removeAttribute('value');
    tokenInput.closest('section').hidden = true;
});
