import { Controller } from '@hotwired/stimulus';
import { responseError } from '../error-report.js';

/*
 * Choice of the folder of a library (templates/library/edit.html.twig): browses the folders of the server, or of the
 * bucket with the settings typed in the form, saved or not.
 */
export default class extends Controller {
    static targets = ['input', 'list', 'entry', 'current', 'up', 'use', 'empty', 'error'];
    static values = { url: String, token: String };

    #request = null;
    #folder = null;

    disconnect() {
        this.#request?.abort();
    }

    open() {
        // The settings may have changed since the last time: nothing of the former folder stays
        this.#folder = null;
        this.currentTarget.textContent = this.inputTarget.value || '/';
        this.upTarget.disabled = true;
        this.emptyTarget.hidden = true;
        this.listTarget.replaceChildren();
        this.#load(this.inputTarget.value);
    }

    enter(event) {
        this.#load(event.params.path);
    }

    use() {
        this.inputTarget.value = this.#folder.path;
        this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
    }

    async #load(path) {
        this.#request?.abort();
        const request = new AbortController();
        this.#request = request;
        this.useTarget.disabled = true;
        this.listTarget.setAttribute('aria-busy', 'true');
        this.errorTarget.hidden = true;

        const body = new FormData(this.inputTarget.form);
        body.append('_token', this.tokenValue);
        body.append('folder', path);
        try {
            const response = await fetch(this.urlValue, { method: 'POST', body, signal: request.signal });
            if (!response.ok) {
                throw await responseError(response);
            }
            this.#show(await response.json());
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }
            this.errorTarget.textContent = [error.message, error.reference].filter(Boolean).join(' · ');
            this.errorTarget.hidden = false;
            // Still in the former folder, if any
            this.useTarget.disabled = !this.#folder?.usable;
        }
        if (this.#request === request) {
            this.listTarget.removeAttribute('aria-busy');
        }
    }

    #show(folder) {
        this.#folder = folder;
        this.currentTarget.textContent = folder.path || '/';
        this.upTarget.disabled = folder.parent === null;
        this.upTarget.dataset.libraryFoldersPathParam = JSON.stringify(folder.parent ?? '');
        this.useTarget.disabled = !folder.usable;
        this.emptyTarget.hidden = folder.folders.length > 0;
        this.listTarget.replaceChildren(
            ...folder.folders.map(({ name, path }) => {
                const entry = this.entryTarget.content.cloneNode(true);
                const button = entry.querySelector('button');
                button.dataset.libraryFoldersPathParam = JSON.stringify(path);
                button.querySelector('[data-name]').textContent = name;

                return entry;
            })
        );
        this.listTarget.scrollTop = 0;
    }
}
