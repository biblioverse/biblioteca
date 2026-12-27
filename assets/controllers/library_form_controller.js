import { Controller } from '@hotwired/stimulus';

/*
 * Library form (templates/library/edit.html.twig): only shows the settings of the chosen type of storage.
 */
export default class extends Controller {
    static targets = ['type', 'field'];

    connect() {
        this.update();
    }

    update() {
        this.fieldTargets.forEach((field) => {
            field.hidden = field.dataset.type !== this.typeTarget.value;
        });
    }
}
