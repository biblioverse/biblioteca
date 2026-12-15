import { Controller } from '@hotwired/stimulus';

/*
 * A tag of the Thema page (templates/thema/index.html.twig): suggested codes go into the code picker, and "Apply"
 * gives the codes to the tag's books by batches.
 */
export default class extends Controller {
    static targets = ['codes', 'apply', 'status'];
    static values = { tag: String, url: String, token: String, pending: Number };

    suggest({ params: { value, text } }) {
        const select = this.codesTarget.tomselect;
        if (select) {
            select.addOption({ value, text });
            select.addItem(value);
        } else {
            this.codesTarget.value = [this.codesTarget.value, value].filter((v) => v !== '').join(',');
        }
    }

    async apply() {
        this.applyTarget.disabled = true;
        let remaining = this.pendingValue;
        let changed = 0;
        try {
            while (remaining > 0) {
                const body = new FormData();
                body.append('_token', this.tokenValue);
                body.append('tag', this.tagValue);
                const response = await fetch(this.urlValue, { method: 'POST', body });
                if (!response.ok) {
                    throw new Error(`${response.status} ${response.statusText}`);
                }
                const result = await response.json();
                changed += result.changed;
                if (result.remaining >= remaining && result.changed === 0) {
                    break;
                }
                remaining = result.remaining;
                this.statusTarget.textContent = `${this.pendingValue - remaining} / ${this.pendingValue}`;
            }
            window.location.reload();
        } catch (error) {
            this.statusTarget.textContent = error.message;
            this.applyTarget.disabled = false;
        }
    }
}
