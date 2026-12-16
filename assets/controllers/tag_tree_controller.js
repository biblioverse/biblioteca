import { Controller } from '@hotwired/stimulus';

/*
 * Filters the tags explorer tree (templates/tag/index.html.twig): keeps the matching tags and the parents leading to
 * them, and opens those parents. An empty filter puts the tree back as it was.
 */
export default class extends Controller {
    static targets = ['filter', 'empty'];

    connect() {
        this.opened = new Map();
        this.element.querySelectorAll('details').forEach((details) => this.opened.set(details, details.open));
    }

    filter() {
        const query = this.filterTarget.value.trim().toLowerCase();
        const nodes = [...this.element.querySelectorAll('[data-tag-node]')].reverse(); // deepest first
        let any = false;
        for (const node of nodes) {
            const childMatch = [...node.querySelectorAll(':scope > details > ul > [data-tag-node]')].some((child) => !child.hidden);
            const match = query === '' || node.dataset.name.includes(query) || childMatch;
            node.hidden = !match;
            any ||= match;
            const details = node.querySelector(':scope > details');
            if (details) {
                details.open = query === '' ? this.opened.get(details) : childMatch;
            }
        }
        this.element.querySelectorAll('[data-tag-tree-kind]').forEach((kind) => {
            const visible = kind.querySelector('[data-tag-node]:not([hidden])') !== null;
            kind.hidden = query !== '' && !visible;
            if (kind instanceof HTMLDetailsElement) {
                kind.open = query === '' ? this.opened.get(kind) : visible;
            }
        });
        this.emptyTarget.hidden = any || query === '';
        this.emptyTarget.classList.toggle('hidden', this.emptyTarget.hidden);
    }
}
