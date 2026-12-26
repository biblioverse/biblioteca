import { Controller } from '@hotwired/stimulus';

/*
 * Asks before running the next actions of the same event, e.g.
 * data-controller="confirm" data-confirm-message-value="Sure?" data-action="confirm#ask live#action"
 * Stimulus stops at stopImmediatePropagation(), so live#action does not run when cancelled.
 */
export default class extends Controller {
    static values = { message: { type: String, default: 'Are you sure?' } };

    ask(event) {
        if (!window.confirm(this.messageValue)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }
}
