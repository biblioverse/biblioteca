import { Controller } from '@hotwired/stimulus';

/*
 * Copies the text of the "source" target (the error details of templates/bundles/TwigBundle/Exception/error.html.twig).
 */
export default class extends Controller {
    static targets = ['source', 'button'];

    async copy({ params }) {
        const text = this.sourceTarget.value ?? this.sourceTarget.textContent;
        try {
            await navigator.clipboard.writeText(text);
        } catch {
            // Without the clipboard API (http): select the text, the user copies it
            this.sourceTarget.classList.remove('sr-only');
            this.sourceTarget.select();
            return;
        }
        if (this.hasButtonTarget && params.done) {
            this.buttonTarget.textContent = params.done;
        }
    }
}
