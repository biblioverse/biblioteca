import { Controller } from '@hotwired/stimulus';
import { responseError, showError } from '../error-report.js';

/*
 * The books to work on (templates/librarian/books.html.twig): applies an action to the selected books, or to every book
 * of the view, by batches with a progress bar; verifies one book without reloading the page; opens its edition dialog.
 */
export default class extends Controller {
    static targets = ['count', 'everything', 'button', 'edit', 'field', 'progress', 'progressBar', 'status', 'errors', 'dialog'];
    static values = { url: String, idsUrl: String, token: String, total: Number, batch: Number, fileBatch: Number, confirm: String, noValue: String };

    initialize() {
        this.everything = false;
    }

    selectionChanged(event) {
        this.everything = false;
        this.showCount(event.detail.count);
    }

    // The books of the other pages too
    selectEverything() {
        this.everything = true;
        this.showCount(this.totalValue);
    }

    showCount(count) {
        this.countTargets.forEach((element) => { element.textContent = count.toLocaleString(document.documentElement.lang || undefined); });
        this.everythingTargets.forEach((element) => { element.hidden = this.everything; });
    }

    editChanged() {
        const field = this.editTarget.selectedOptions[0].dataset.field;
        this.fieldTargets.forEach((element) => { element.hidden = element.dataset.field !== field; });
    }

    apply(event) {
        this.run(event.params.action, event.currentTarget.textContent.trim());
    }

    applyEdit() {
        const option = this.editTarget.selectedOptions[0];
        const select = this.fieldTargets.find((element) => element.dataset.field === option.dataset.field).querySelector('select');
        const values = Array.from(select.selectedOptions, (selected) => selected.value).filter((value) => value !== '');
        if (values.length === 0) {
            showError(new Error(this.noValueValue));
            return;
        }
        this.run(option.value, `${option.textContent.trim()}: ${values.join(', ')}`, values);
    }

    async run(action, label, values = []) {
        const checked = this.checkedIds();
        const count = this.everything ? this.totalValue : checked.length;
        if (count === 0 || !window.confirm(this.confirmValue.replace('%action%', label).replace('%count%', count))) {
            return;
        }
        this.buttonTargets.forEach((button) => { button.disabled = true; });
        this.errorsTarget.replaceChildren();
        this.progressTarget.hidden = false;
        let done = 0;
        let failures = 0;
        try {
            // Listed once: the verified books leave the view
            const ids = this.everything ? await this.allIds() : checked;
            const size = ['covers', 'relocate'].includes(action) ? this.fileBatchValue : this.batchValue;
            this.showProgress(0, ids.length);
            for (let start = 0; start < ids.length; start += size) {
                const result = await this.send(action, ids.slice(start, start + size), values, { before: done, last: failures === 0 && start + size >= ids.length ? 1 : 0 });
                done += result.done;
                failures += result.failed.length;
                result.failed.forEach((failure) => this.addError(`${failure.title}: ${failure.error}`));
                this.showProgress(Math.min(start + size, ids.length), ids.length);
            }
        } catch (error) {
            failures += 1;
            this.addError(error.reference ? `${error.message} (${error.reference})` : error.message);
        }
        if (failures === 0) {
            window.location.reload();
            return;
        }
        // The errors stay until read
        this.buttonTargets.forEach((button) => { button.disabled = false; });
    }

    async verify(event) {
        const button = event.currentTarget;
        const verified = button.getAttribute('aria-pressed') !== 'true';
        button.disabled = true;
        try {
            await this.send(verified ? 'verify' : 'unverify', [event.params.id]);
            // It stays until the page is reloaded, to undo a mistake
            button.setAttribute('aria-pressed', String(verified));
            button.closest('[data-worklist-book]').toggleAttribute('data-done', verified);
        } catch (error) {
            showError(error);
        }
        button.disabled = false;
    }

    async edit(event) {
        const button = event.currentTarget;
        button.disabled = true;
        try {
            const response = await fetch(event.params.url);
            if (!response.ok) {
                throw await responseError(response);
            }
            this.dialogTarget.innerHTML = await response.text();
            // Once its controllers are connected
            setTimeout(() => this.dialogTarget.querySelector('[data-slot="dialog-trigger"]')?.click());
        } catch (error) {
            showError(error);
        }
        button.disabled = false;
    }

    async allIds() {
        const response = await fetch(this.idsUrlValue);
        if (!response.ok) {
            throw await responseError(response);
        }

        return (await response.json()).ids;
    }

    async send(action, ids, values = [], extra = {}) {
        const body = new FormData();
        body.append('_token', this.tokenValue);
        body.append('action', action);
        ids.forEach((id) => body.append('ids[]', id));
        values.forEach((value) => body.append('values[]', value));
        Object.entries(extra).forEach(([name, value]) => body.append(name, value));
        const response = await fetch(this.urlValue, { method: 'POST', body, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!response.ok) {
            throw await responseError(response);
        }

        return response.json();
    }

    checkedIds() {
        return Array.from(this.element.querySelectorAll('[data-selection-target="item"]:checked'), (box) => box.value);
    }

    showProgress(done, total) {
        this.progressBarTarget.style.width = `${Math.round((done / Math.max(1, total)) * 100)}%`;
        this.statusTarget.textContent = `${done} / ${total}`;
    }

    addError(message) {
        const item = document.createElement('li');
        item.textContent = message;
        this.errorsTarget.append(item);
    }
}
