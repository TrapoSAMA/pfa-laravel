document.querySelectorAll('[data-domain-smtp-dialog]').forEach((button) => {
    const dialog = document.getElementById(button.dataset.domainSmtpDialog);
    button.addEventListener('click', () => dialog.showModal());
});

document.querySelectorAll('[data-domain-smtp-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.domainSmtpConfirm)) {
            event.preventDefault();
        }
    });
});
