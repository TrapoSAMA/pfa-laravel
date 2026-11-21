const input = document.getElementById('fAppPass');
const generateButton = document.getElementById('app-password-generate');
const copyButton = document.getElementById('app-password-copy');

generateButton.hidden = false;
generateButton.addEventListener('click', () => {
    const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    const bytes = crypto.getRandomValues(new Uint8Array(24));
    input.value = Array.from(bytes, byte => alphabet[byte & 63]).join('');
});

copyButton.hidden = !navigator.clipboard;
copyButton.addEventListener('click', async () => {
    if (input.value === '') return;
    try {
        await navigator.clipboard.writeText(input.value);
    } catch {
        input.select();
    }
});
