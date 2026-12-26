import { Controller } from '@hotwired/stimulus';

/*
 * Series editor (templates/serie/editor.html.twig): fills the titles with a pasted list, one title per line, in the
 * order of the volumes. Nothing is saved until the form is.
 */
export default class extends Controller {
    static targets = ['list', 'title'];

    fill(event) {
        event.preventDefault();
        const titles = this.listTarget.value.split('\n').map((line) => line.replace(/^\s*(?:\d+\s*[.):-]\s*)?/, '').trim()).filter((line) => line !== '');
        titles.forEach((title, index) => {
            const input = this.titleTargets[index];
            if (input) {
                input.value = title;
                input.classList.add('border-primary', 'bg-primary/5');
            }
        });
    }
}
