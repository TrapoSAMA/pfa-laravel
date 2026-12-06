const deleteDialog = document.querySelector('#pfa-delete-confirmation');
const deleteMessage = deleteDialog.querySelector('#pfa-delete-message');
const deleteButton = deleteDialog.querySelector('[value="confirm"]');
const defaultDeleteLabel = deleteButton.textContent;
let pendingDelete;
let approvedDelete;

function askToDelete(message, form, submitter = null) {
    if (deleteDialog.open) {
        return;
    }

    const text = message.replaceAll('\\n', '\n').trim();
    deleteMessage.textContent = text.replace(/([?？])[ \t]+(?=\S)/u, '$1\n');
    deleteButton.textContent = submitter?.textContent.trim() || defaultDeleteLabel;
    deleteDialog.returnValue = '';
    pendingDelete = { form, submitter };
    deleteDialog.showModal();
}

deleteDialog.addEventListener('close', () => {
    const action = pendingDelete;
    pendingDelete = null;
    if (deleteDialog.returnValue !== 'confirm' || !action?.form.isConnected) {
        return;
    }

    approvedDelete = action;
    try {
        if (action.submitter) {
            action.form.requestSubmit(action.submitter);
        } else {
            action.form.requestSubmit();
        }
    } finally {
        approvedDelete = null;
    }
});

document.addEventListener('submit', (event) => {
    const form = event.target;
    const submitter = event.submitter;
    const message = submitter?.dataset.deleteConfirm ?? form.dataset.deleteConfirm;
    if (!message || (approvedDelete?.form === form && approvedDelete.submitter === submitter)) {
        return;
    }

    event.preventDefault();
    askToDelete(message, form, submitter);
});

document.addEventListener('click', (event) => {
    const trigger = event.target.closest('summary[data-delete-confirm]');
    const form = trigger?.parentElement.querySelector('form');
    if (!form) {
        return;
    }

    event.preventDefault();
    askToDelete(trigger.dataset.deleteConfirm, form);
});
