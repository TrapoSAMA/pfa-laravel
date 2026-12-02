document.addEventListener('submit', (event) => {
    const message = event.target.dataset.fetchmailDeleteConfirm;
    if (message && !window.confirm(message)) {
        event.preventDefault();
    }
});
