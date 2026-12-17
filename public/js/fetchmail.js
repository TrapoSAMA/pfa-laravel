(() => {
    const connection = document.querySelector('[data-fetchmail-connection]');
    const protocol = connection.querySelector('[name="value[protocol]"]');
    const ssl = connection.querySelector('[name="value[usessl]"][type="checkbox"]');
    const hint = connection.querySelector('[data-fetchmail-default-port]');
    if (!protocol || !ssl) {
        return;
    }

    const hosts = connection.dataset.oauthHosts.split(',');
    const server = document.getElementById('field-src_server');
    const customPort = document.getElementById('field-src_port');
    const password = document.querySelector('[data-password-field]');
    const notice = document.querySelector('[data-oauth-hint]');
    const update = () => {
        const defaults = { POP3: [110, 995], IMAP: [143, 993] };
        const port = defaults[protocol.value.toUpperCase()]?.[ssl.checked ? 1 : 0];
        if (password && notice && server && customPort) {
            const oauth = hosts.includes(server.value.trim().toLowerCase()) && protocol.value === 'IMAP'
                && ssl.checked && (Number(customPort.value) || port) === 993;
            password.hidden = oauth;
            const input = password.querySelector('input');
            if (input) input.disabled = oauth;
            notice.hidden = !oauth;
        }
        if (hint) hint.textContent = port ? ' (0 → ' + port + ')' : '';
    };
    server?.addEventListener('input', update);
    customPort?.addEventListener('input', update);
    protocol.addEventListener('change', update);
    ssl.addEventListener('change', update);
    update();
})();
