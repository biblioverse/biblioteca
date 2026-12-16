import { Controller } from '@hotwired/stimulus';

/*
 * Re-indexes every book by batches after the tag kinds' rules changed (templates/tag/index.html.twig).
 */
export default class extends Controller {
    static targets = ['button', 'status'];
    static values = { url: String, token: String, total: Number };

    async run() {
        this.buttonTarget.disabled = true;
        let after = 0;
        let done = 0;
        try {
            do {
                const body = new FormData();
                body.append('_token', this.tokenValue);
                body.append('after', after);
                const response = await fetch(this.urlValue, { method: 'POST', body });
                if (!response.ok) {
                    throw new Error(`${response.status} ${response.statusText}`);
                }
                const result = await response.json();
                done += result.done;
                after = result.next;
                this.statusTarget.textContent = `${Math.min(done, this.totalValue)} / ${this.totalValue}`;
            } while (after !== null);
            this.element.remove();
        } catch (error) {
            this.statusTarget.textContent = error.message;
            this.buttonTarget.disabled = false;
        }
    }
}
