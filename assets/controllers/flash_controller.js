import { Controller } from '@hotwired/stimulus';

/* Toast of templates/ui/_flashes.html.twig: closes on click, or by itself after a few seconds */
export default class extends Controller {
    static values = { autohide: { type: Boolean, default: true }, delay: { type: Number, default: 5000 } };

    connect() {
        if (this.autohideValue) {
            this.timeout = setTimeout(() => this.close(), this.delayValue);
        }
    }

    disconnect() {
        clearTimeout(this.timeout);
    }

    close() {
        this.element.dataset.closing = '';
        setTimeout(() => this.element.remove(), 150);
    }
}
