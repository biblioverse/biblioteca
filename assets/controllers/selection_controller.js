import { Controller } from '@hotwired/stimulus';

/*
 * Checkboxes of a long list: one per item, one per group ([data-selection-group]) and one for the page. Shift+click
 * selects a range. The "bar" is shown while something is selected; "selection:change" tells the number of items.
 */
export default class extends Controller {
    static targets = ['item', 'group', 'all', 'bar', 'count'];

    connect() {
        this.last = null;
        // The browser may restore the boxes when going back
        this.update();
    }

    toggle(event) {
        const item = event.currentTarget;
        const items = this.itemTargets;
        if (event.shiftKey && items.includes(this.last)) {
            const [from, to] = [items.indexOf(this.last), items.indexOf(item)].sort((a, b) => a - b);
            items.slice(from, to + 1).forEach((other) => { other.checked = item.checked; });
        }
        this.last = item;
        this.update();
    }

    toggleGroup(event) {
        this.itemsOf(event.currentTarget).forEach((item) => { item.checked = event.currentTarget.checked; });
        this.update();
    }

    toggleAll(event) {
        this.itemTargets.forEach((item) => { item.checked = event.currentTarget.checked; });
        this.update();
    }

    clear() {
        this.itemTargets.forEach((item) => { item.checked = false; });
        this.update();
    }

    update() {
        this.groupTargets.forEach((group) => this.reflect(group, this.itemsOf(group)));
        this.allTargets.forEach((all) => this.reflect(all, this.itemTargets));
        const count = this.itemTargets.filter((item) => item.checked).length;
        this.barTargets.forEach((bar) => { bar.hidden = count === 0; });
        this.countTargets.forEach((element) => { element.textContent = count; });
        this.dispatch('change', { detail: { count } });
    }

    itemsOf(group) {
        const section = group.closest('[data-selection-group]');

        return this.itemTargets.filter((item) => section?.contains(item));
    }

    reflect(box, items) {
        const checked = items.filter((item) => item.checked).length;
        box.checked = items.length > 0 && checked === items.length;
        box.indeterminate = checked > 0 && checked < items.length;
    }
}
