import { Controller } from '@hotwired/stimulus';
import { responseError, showError } from '../error-report.js';

/*
 * "Move all" on the relocation page (templates/relocation/index.html.twig): moves the books by batches, each call
 * moving the next ones, with a progress bar; the page reloads at the end.
 */
export default class extends Controller {
    static targets = ['start', 'progress', 'bar', 'status', 'errors'];
    static values = { url: String, token: String, total: Number };

    async start() {
        this.startTarget.disabled = true;
        this.progressTarget.hidden = false;
        const skip = [];
        let moved = 0;
        let remaining = this.totalValue;
        try {
            while (remaining > 0) {
                const body = new FormData();
                body.append('_token', this.tokenValue);
                skip.forEach((id) => body.append('skip[]', id));
                const response = await fetch(this.urlValue, { method: 'POST', body });
                if (!response.ok) {
                    throw await responseError(response);
                }
                const result = await response.json();
                moved += result.moved;
                result.failed.forEach((failure) => {
                    skip.push(failure.id);
                    const item = document.createElement('li');
                    item.textContent = `${failure.title}: ${failure.error}`;
                    this.errorsTarget.append(item);
                });
                if (result.remaining >= remaining && result.moved === 0 && result.failed.length === 0) {
                    break;
                }
                remaining = result.remaining;
                const done = this.totalValue - remaining;
                this.barTarget.style.width = `${Math.round((done / Math.max(1, this.totalValue)) * 100)}%`;
                this.statusTarget.textContent = `${done} / ${this.totalValue}`;
            }
        } catch (error) {
            const item = document.createElement('li');
            item.textContent = error.reference ? `${error.message} (${error.reference})` : error.message;
            this.errorsTarget.append(item);
        }
        if (skip.length === 0 && this.errorsTarget.children.length === 0) {
            window.location.reload();
        } else {
            this.startTarget.disabled = false;
        }
    }
}
