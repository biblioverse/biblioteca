import { Controller } from '@hotwired/stimulus';

/**
 * Filters the classification tree: keeps the codes whose heading or code matches, with their parents, and opens them.
 */
export default class extends Controller {
    static targets = ['input'];

    filter() {
        const words = this.fold(this.inputTarget.value).split(/\s+/).filter(Boolean);
        const nodes = [...this.element.querySelectorAll('[data-classification-node]')];
        // Deepest first: a node is shown when it or one of its descendants matches
        for (const node of nodes.reverse()) {
            const label = node.querySelector('[data-classification-label]');
            const text = this.fold(`${label?.textContent ?? ''} ${node.dataset.code}`);
            const matches = words.length > 0 && words.every((word) => text.includes(word));
            const childMatches = [...node.querySelectorAll(':scope > details > ul > [data-classification-node]')].some((child) => !child.hidden);
            node.hidden = words.length > 0 && !matches && !childMatches;
            const details = node.querySelector(':scope > details');
            if (details && words.length > 0) {
                details.open = childMatches;
            }
        }
        for (const section of this.element.querySelectorAll('section')) {
            section.hidden = ![...section.querySelectorAll('[data-classification-node]')].some((node) => !node.hidden);
        }
    }

    fold(text) {
        return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }
}
