import { Controller } from '@hotwired/stimulus';
import { responseError, showError } from '../error-report.js';

/*
 * Reading timeline (templates/default/timeline.html.twig): loads the next books when the bottom of the list
 * comes near. The server returns the next month groups and the URL of the following chunk (X-Timeline-Next header).
 */
export default class extends Controller {
    static targets = ['list', 'sentinel'];
    static values = { next: String };

    connect() {
        if (!this.hasSentinelTarget || !this.nextValue) {
            return;
        }
        this.observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                this.load();
            }
        }, { rootMargin: '800px 0px' });
        this.observer.observe(this.sentinelTarget);
    }

    /* Year chips: scroll to the year when it is already on the page, open the timeline at that year otherwise */
    jump(event) {
        const year = this.element.querySelector(`[data-timeline-year="${event.currentTarget.dataset.timelineJump}"]`);
        if (year) {
            event.preventDefault();
            year.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    updateMoreLink() {
        const link = this.sentinelTarget.querySelector('a');
        if (link) {
            const url = new URL(this.nextValue, window.location.href);
            url.searchParams.delete('partial');
            link.href = url.toString();
        }
    }

    disconnect() {
        this.observer?.disconnect();
    }

    async load(event) {
        event?.preventDefault();
        if (this.loading || !this.nextValue) {
            return;
        }
        this.loading = true;
        this.sentinelTarget.dataset.loading = '';
        try {
            const response = await fetch(this.nextValue, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) {
                throw await responseError(response);
            }
            const template = document.createElement('template');
            template.innerHTML = await response.text();

            // The chunk may start in the month the previous one ended with: add those books to it
            const first = template.content.querySelector('[data-timeline-group]');
            const groups = this.listTarget.querySelectorAll('[data-timeline-group]');
            const last = groups[groups.length - 1];
            if (first && last && first.hasAttribute('data-continues') && first.dataset.timelineGroup === last.dataset.timelineGroup) {
                last.querySelector('[data-timeline-grid]').append(...first.querySelector('[data-timeline-grid]').children);
                first.remove();
            }
            this.listTarget.append(template.content);
            this.nextValue = response.headers.get('X-Timeline-Next') || '';
        } catch (error) {
            // Keep the "more" link: it opens the next chunk as a page
            showError(error);
            this.failed = true;
            this.observer?.disconnect();
        } finally {
            this.loading = false;
            delete this.sentinelTarget.dataset.loading;
        }

        if (this.failed) {
            return;
        }
        if (!this.nextValue) {
            this.observer?.disconnect();
            this.sentinelTarget.hidden = true;
            return;
        }
        this.updateMoreLink();
        // Still at the bottom (large screens): observe again so that the next chunk loads too
        this.observer.unobserve(this.sentinelTarget);
        this.observer.observe(this.sentinelTarget);
    }
}
