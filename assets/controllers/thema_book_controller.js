import { Controller } from '@hotwired/stimulus';

/*
 * A book of the classification page (templates/thema/index.html.twig): suggested codes go into the code picker.
 */
export default class extends Controller {
    static targets = ['codes'];

    suggest({ params: { value, text } }) {
        const select = this.codesTarget.tomselect;
        if (select) {
            select.addOption({ value, text });
            select.addItem(value);
        } else {
            this.codesTarget.value = [this.codesTarget.value, value].filter((v) => v !== '').join(',');
        }
    }
}
