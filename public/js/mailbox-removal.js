const removalForm = document.querySelector('[data-mailbox-removal]');
const selectRoutes = removalForm.querySelector('[data-select-routes]');
if (selectRoutes) {
    const options = [...removalForm.querySelectorAll('input[name="selected[]"]:enabled')];
    const submit = removalForm.querySelector('[data-delete-confirm]');
    const question = submit.dataset.deleteConfirm;
    const labels = options.map(option => option.closest('label').querySelector('[data-route-action]'));
    const original = labels.map(label => label.textContent.trim());
    const refresh = () => {
        labels.forEach((label, index) => {
            label.textContent = options[index].checked ? original[index] : removalForm.dataset.keep;
            label.classList.toggle('text-secondary', !options[index].checked);
        });
        const selected = options.filter(option => option.checked);
        selectRoutes.disabled = options.length === 0;
        selectRoutes.checked = selected.length > 0 && selected.length === options.length;
        selectRoutes.indeterminate = selected.length > 0 && !selectRoutes.checked;
        const actions = selected.map(option =>
            option.value + ' — ' + option.closest('label').querySelector('[data-route-action]').textContent.trim());
        submit.dataset.deleteConfirm = [question, ...actions].join('\n');
    };
    selectRoutes.addEventListener('change', () => {
        options.forEach(option => { option.checked = selectRoutes.checked; });
    });
    removalForm.addEventListener('change', refresh);
    window.addEventListener('pageshow', refresh);
    refresh();
}
