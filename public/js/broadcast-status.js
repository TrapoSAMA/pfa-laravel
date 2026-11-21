// Derived from Postfix Admin templates/broadcast-status.tpl, GPL-2.0-or-later.
const form = document.getElementById('broadcast-process-form');
const token = form.querySelector('input[name="_token"]');
let processed = 0;

async function processRecipient() {
    try {
        const response = await fetch(form.getAttribute('action'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            body: new FormData(form),
        });
        if (!response.ok || response.redirected) {
            throw new Error('Broadcast request failed');
        }

        const result = await response.json();
        if (typeof result.csrf_token !== 'string' || result.csrf_token === '') {
            throw new Error('Broadcast response is missing a CSRF token');
        }
        token.value = result.csrf_token;

        if (!result.busy) {
            for (const key of ['sent', 'failed', 'cancelled', 'unknown']) {
                document.getElementById('broadcast-' + key).textContent = result[key];
            }
            processed += result.processed;
        }

        if (result.status === 'finished' || result.status === 'cancelled' || processed >= 10) {
            window.location.reload();
            return;
        }
        window.setTimeout(processRecipient, result.busy ? 2000 : 100);
    } catch {
        document.getElementById('broadcast-process-error').classList.remove('d-none');
    }
}

window.setTimeout(processRecipient, 100);
