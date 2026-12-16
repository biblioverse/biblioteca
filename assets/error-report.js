/*
 * Errors of the requests made by the controllers (fetch): the server's message and error reference, shown in a toast
 * that stays until closed, so that users can report them.
 */

/**
 * An Error from a failed response: the message and reference of the error page when there is one.
 */
export async function responseError(response) {
    let message = `${response.status} ${response.statusText}`.trim();
    let reference = null;
    try {
        const text = await response.text();
        if ((response.headers.get('Content-Type') || '').includes('json')) {
            const data = JSON.parse(text);
            message = data.error || data.detail || data.message || message;
            reference = data.reference || null;
        } else {
            const page = new DOMParser().parseFromString(text, 'text/html');
            message = page.querySelector('[data-error-message]')?.textContent.trim() || message;
            reference = page.querySelector('[data-error-reference]')?.textContent.trim() || null;
        }
    } catch {
        // keep the status
    }
    const error = new Error(message);
    error.status = response.status;
    error.reference = reference;

    return error;
}

function container() {
    let element = document.getElementById('error-toasts');
    if (!element) {
        element = document.createElement('div');
        element.id = 'error-toasts';
        element.className = 'pointer-events-none fixed inset-x-4 bottom-4 z-50 flex flex-col items-end gap-2 sm:inset-x-auto sm:end-4';
        document.body.append(element);
    }

    return element;
}

/**
 * Shows an error in a toast (aborted requests are not errors).
 */
export function showError(error, title = null) {
    if (error?.name === 'AbortError') {
        return;
    }
    const labels = JSON.parse(document.body.dataset.errorLabels || '{}');
    const toast = document.createElement('div');
    toast.setAttribute('role', 'alert');
    toast.dataset.errorToast = '';
    toast.className = 'pointer-events-auto relative w-full rounded-lg border border-destructive/40 bg-card px-4 py-3 pe-10 text-sm shadow-lg sm:w-96';
    const heading = document.createElement('p');
    heading.className = 'font-medium text-destructive';
    heading.textContent = title || labels.title || 'An error happened';
    const message = document.createElement('p');
    message.className = 'mt-1 break-words text-foreground';
    message.textContent = error?.message || String(error);
    toast.append(heading, message);
    if (error?.reference) {
        const reference = document.createElement('p');
        reference.className = 'mt-1 text-xs text-muted-foreground';
        reference.textContent = `${labels.reference || 'Error reference'} ${error.reference}`;
        toast.append(reference);
    }
    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'absolute end-2 top-2 rounded-sm px-1.5 text-muted-foreground opacity-70 hover:opacity-100';
    close.setAttribute('aria-label', 'Close');
    close.textContent = '×';
    close.addEventListener('click', () => toast.remove());
    toast.append(close);
    container().append(toast);
}
