import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/*
 * Live components editing a book: their confirmation messages (.alert-remove) disappear after a moment.
 * Components changing what the rest of the page shows ask for a reload themselves (manager:flush, see ui.js).
 */
export default class extends Controller {
    async initialize() {
        this.component = await getComponent(this.element);
        this.component.on('render:finished', () => {
            clearTimeout(this.timeout);
            this.timeout = setTimeout(() => {
                this.element.querySelectorAll('.alert-remove').forEach((message) => message.remove());
            }, 2500);
        });
    }

    disconnect() {
        clearTimeout(this.timeout);
    }
}
