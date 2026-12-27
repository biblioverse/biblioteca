import { Controller } from '@hotwired/stimulus';
import { responseError, showError } from '../error-report.js';
import { escapeHtml, loadRecents, loadState, saveRecent, saveState, toSearchParams } from '../search-state.js';

const FACET_CHIPS_PER_FIELD = 3;
const FACET_CHIPS_MAX = 12;

/**
 * Search palette: Ctrl/⌘+K (or "/") opens a dialog to search books as you type and refine with facet chips.
 * The query and filters survive page reloads (session storage); opened books are remembered (local storage).
 */
export default class extends Controller {
    static targets = ['input', 'chips', 'clear', 'facets', 'body', 'results', 'loading', 'loadMore', 'empty', 'preview'];
    static values = { url: String, allUrl: String, labels: Object };
    static classes = ['open'];

    connect() {
        this.state = loadState();
        this.selectedIndex = -1;
        this.page = 1;
        this.found = 0;
        this.abortController = null;
        this.debounceTimer = null;
        this.hoverTimer = null;
        // Labels of facet fields and values, learnt from the server responses
        this.fieldLabels = {};
        this.valueLabels = {};

        this.isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);
        document.querySelectorAll('[data-search-palette-shortcut]').forEach((el) => {
            el.innerHTML = `<kbd>${this.isMac ? '⌘' : 'Ctrl'}</kbd><kbd>K</kbd>`;
        });

        this.onGlobalKeyDown = this.handleGlobalKeyDown.bind(this);
        this.onDocumentClick = this.handleDocumentClick.bind(this);
        this.onResultsClick = this.handleResultsClick.bind(this);
        this.onResultsHover = this.handleResultsHover.bind(this);
        document.addEventListener('keydown', this.onGlobalKeyDown);
        document.addEventListener('click', this.onDocumentClick);
        this.resultsTarget.addEventListener('click', this.onResultsClick);
        this.resultsTarget.addEventListener('mouseover', this.onResultsHover);

        if (this.state.open) {
            this.open();
        }
    }

    disconnect() {
        document.removeEventListener('keydown', this.onGlobalKeyDown);
        document.removeEventListener('click', this.onDocumentClick);
        this.resultsTarget.removeEventListener('click', this.onResultsClick);
        this.resultsTarget.removeEventListener('mouseover', this.onResultsHover);
        clearTimeout(this.debounceTimer);
        clearTimeout(this.hoverTimer);
        this.abort();
        document.body.style.overflow = '';
    }

    // --- Opening / closing ---

    handleGlobalKeyDown(event) {
        const mod = this.isMac ? event.metaKey : event.ctrlKey;
        if (mod && event.key.toLowerCase() === 'k') {
            event.preventDefault();
            this.isOpen() ? this.close() : this.open();
            return;
        }
        if (event.key === '/' && !this.isOpen() && !this.isTyping(event.target)) {
            event.preventDefault();
            this.open();
        }
    }

    isTyping(target) {
        return target instanceof HTMLElement && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName));
    }

    handleDocumentClick(event) {
        if (event.target instanceof Element && event.target.closest('.js-search-palette-open')) {
            event.preventDefault();
            this.open();
        }
    }

    isOpen() {
        return this.element.classList.contains(this.openClass);
    }

    open() {
        if (this.isOpen()) {
            return;
        }
        // The results page may have changed the search meanwhile
        this.state = saveState({ open: true });
        this.element.classList.add(this.openClass);
        document.body.style.overflow = 'hidden';

        this.inputTarget.value = this.state.query;
        this.renderChips();
        this.updateClearButton();
        requestAnimationFrame(() => {
            this.inputTarget.focus();
            this.inputTarget.select();
        });

        if (this.hasSearch()) {
            this.search();
        } else {
            this.renderDefaults();
        }
    }

    close() {
        if (!this.isOpen()) {
            return;
        }
        // Query and filters are kept for the next opening
        this.state = saveState({ open: false });
        this.element.classList.remove(this.openClass);
        document.body.style.overflow = '';
        this.abort();
        clearTimeout(this.debounceTimer);
        this.hidePreview();
    }

    // --- Input ---

    hasSearch() {
        return this.state.query.trim() !== '' || Object.keys(this.state.filters).length > 0;
    }

    handleInput() {
        this.state = saveState({ query: this.inputTarget.value });
        this.updateClearButton();
        clearTimeout(this.debounceTimer);
        if (!this.hasSearch()) {
            this.abort();
            this.renderDefaults();
            return;
        }
        this.debounceTimer = setTimeout(() => this.search(), 200);
    }

    handleKeyDown(event) {
        switch (event.key) {
            case 'ArrowDown':
                event.preventDefault();
                this.moveSelection(1);
                break;
            case 'ArrowUp':
                event.preventDefault();
                this.moveSelection(-1);
                break;
            case 'Enter':
                event.preventDefault();
                if (event.shiftKey) {
                    this.goToAllResults();
                } else {
                    this.openSelected();
                }
                break;
            case 'Escape':
                event.preventDefault();
                this.close();
                break;
            case 'Tab': {
                // Tab on an author or series turns it into a filter
                const item = this.items()[this.selectedIndex];
                if (item && item.dataset.filterField) {
                    event.preventDefault();
                    this.filterBy(item);
                }
                break;
            }
            case 'Backspace': {
                // Backspace on an empty input removes the last filter
                if (this.inputTarget.value !== '') {
                    break;
                }
                const last = Object.entries(this.state.filters).flatMap(([field, values]) => values.map((value) => [field, value])).pop();
                if (last) {
                    event.preventDefault();
                    this.toggleFilter(last[0], last[1]);
                }
                break;
            }
            default:
        }
    }

    clear() {
        this.state = saveState({ query: '', filters: {} });
        this.inputTarget.value = '';
        this.renderChips();
        this.updateClearButton();
        this.renderDefaults();
        this.inputTarget.focus();
    }

    updateClearButton() {
        this.clearTarget.hidden = !this.hasSearch();
    }

    // --- Filters ---

    toggleFilter(field, value) {
        const filters = { ...this.state.filters };
        const values = filters[field] || [];
        filters[field] = values.includes(value) ? values.filter((v) => v !== value) : [...values, value];
        this.state = saveState({ filters });
        this.renderChips();
        this.updateClearButton();
        this.inputTarget.focus();
        if (this.hasSearch()) {
            this.search();
        } else {
            this.renderDefaults();
        }
    }

    // Filter the books by an author or series instead of the text query
    filterBy(item) {
        const { filterField, filterValue } = item.dataset;
        this.inputTarget.value = '';
        this.state = saveState({ query: '' });
        if (!(this.state.filters[filterField] || []).includes(filterValue)) {
            this.toggleFilter(filterField, filterValue);
        }
    }

    handleChipClick(event) {
        const { field, value } = event.currentTarget.dataset;
        this.toggleFilter(field, value);
    }

    renderChips() {
        const html = Object.entries(this.state.filters)
            .flatMap(([field, values]) => values.map((value) => {
                const label = this.valueLabels[`${field}:${value}`] || value;
                const fieldLabel = this.fieldLabels[field] || field;
                return `<span class="search-palette__chip" title="${escapeHtml(fieldLabel)}">
                    <span class="search-palette__chip-field">${escapeHtml(fieldLabel)}</span> ${escapeHtml(label)}
                    <button type="button" class="search-palette__chip-remove" aria-label="${escapeHtml(this.labelsValue.removeFilter)}"
                        data-field="${escapeHtml(field)}" data-value="${escapeHtml(value)}"
                        data-action="click->search-palette#handleChipClick">&times;</button>
                </span>`;
            }))
            .join('');
        this.chipsTarget.innerHTML = html;
    }

    renderFacets(facets) {
        const chips = [];
        facets.forEach((facet) => {
            this.fieldLabels[facet.field] = facet.label;
            facet.counts.forEach((count) => {
                this.valueLabels[`${facet.field}:${count.value}`] = count.label;
            });
            facet.counts
                .filter((count) => !count.active && count.count > 0 && count.count < this.found)
                .slice(0, FACET_CHIPS_PER_FIELD)
                .forEach((count) => chips.push({ facet, count }));
        });

        this.facetsTarget.innerHTML = chips
            .slice(0, FACET_CHIPS_MAX)
            .map(({ facet, count }) => `<button type="button" class="search-palette__facet"
                    data-field="${escapeHtml(facet.field)}" data-value="${escapeHtml(count.value)}"
                    data-action="click->search-palette#handleChipClick">
                    <span class="search-palette__facet-field">${escapeHtml(facet.label)}</span>
                    ${escapeHtml(count.label)}
                    <span class="search-palette__facet-count">${count.count}</span>
                </button>`)
            .join('');
        this.facetsTarget.hidden = chips.length === 0;
        // Chips may now have proper labels
        this.renderChips();
    }

    // --- Search ---

    abort() {
        if (this.abortController) {
            this.abortController.abort();
            this.abortController = null;
        }
    }

    async fetchPage(page) {
        this.abort();
        this.abortController = new AbortController();
        const params = toSearchParams(this.state, { page });
        const response = await fetch(`${this.urlValue}?${params}`, {
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' },
            signal: this.abortController.signal,
        });
        if (!response.ok) {
            throw await responseError(response);
        }
        return response.json();
    }

    async search() {
        this.loadingTarget.hidden = false;
        this.emptyTarget.hidden = true;
        try {
            const data = await this.fetchPage(1);
            this.page = 1;
            this.found = data.found;
            this.allUrl = data.allUrl;
            this.renderFacets(data.facets || []);

            const groups = (data.groups || [])
                .map((group) => `<div class="search-palette__group">${escapeHtml(group.label)}</div>${group.items.join('')}`)
                .join('');
            const seeAll = data.found > 0
                ? `<a href="${escapeHtml(data.allUrl)}" class="search-palette__result search-palette__result--all" role="option" data-all-results>
                       <span class="search-palette__all-icon"><svg class="" width="1em" height="1em" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><rect width="18" height="18" x="3" y="3" rx="2"/><path d="M3 9h18M3 15h18M9 3v18m6-18v18"/></g></svg></span>
                       <span class="search-palette__result-body"><span class="search-palette__result-title">${escapeHtml(data.allLabel)}</span></span>
                       <span class="search-palette__badge">⇧ ↵</span>
                   </a>`
                : '';
            const books = data.items.length > 0 ? `<div class="search-palette__group">${escapeHtml(this.labelsValue.books)}</div>` : '';
            this.resultsTarget.innerHTML = `${groups}${books}${seeAll}${data.items.join('')}`;
            this.emptyTarget.hidden = data.items.length > 0 || groups !== '';
            this.loadMoreTarget.hidden = !data.hasMore;
            this.bodyTarget.scrollTop = 0;
            this.resetSelection();
        } catch (error) {
            if (error.name !== 'AbortError') {
                this.resultsTarget.innerHTML = '';
                this.emptyTarget.hidden = false;
                showError(error);
            }
        } finally {
            this.loadingTarget.hidden = true;
        }
    }

    async loadMore() {
        this.loadMoreTarget.disabled = true;
        try {
            const data = await this.fetchPage(this.page + 1);
            this.page += 1;
            this.resultsTarget.insertAdjacentHTML('beforeend', data.items.join(''));
            this.loadMoreTarget.hidden = !data.hasMore;
        } catch (error) {
            // keep the button: the user can retry
            showError(error);
        } finally {
            this.loadMoreTarget.disabled = false;
        }
    }

    renderDefaults() {
        this.facetsTarget.hidden = true;
        this.facetsTarget.innerHTML = '';
        this.loadMoreTarget.hidden = true;
        this.emptyTarget.hidden = true;
        this.loadingTarget.hidden = true;

        const recents = loadRecents();
        if (recents.length === 0) {
            this.resultsTarget.innerHTML = `<div class="search-palette__hint">${escapeHtml(this.labelsValue.start)}</div>`;
        } else {
            this.resultsTarget.innerHTML = `<div class="search-palette__group">${escapeHtml(this.labelsValue.recent)}</div>${recents.map((book) => `
                <a href="${escapeHtml(book.url)}" class="search-palette__result" role="option"
                   data-recent-title="${escapeHtml(book.title)}" data-recent-url="${escapeHtml(book.url)}"
                   data-recent-cover="${escapeHtml(book.cover || '')}" data-recent-meta="${escapeHtml(book.meta || '')}">
                    ${book.cover ? `<img class="search-palette__cover" src="${escapeHtml(book.cover)}" alt="" loading="lazy">` : '<span class="search-palette__cover"></span>'}
                    <span class="search-palette__result-body">
                        <span class="search-palette__result-title">${escapeHtml(book.title)}</span>
                        <span class="search-palette__result-meta">${escapeHtml(book.meta || '')}</span>
                    </span>
                    <svg class="search-palette__badge" width="1em" height="1em" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><g fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"><path d="M3 12a9 9 0 1 0 9-9a9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5m4-1v5l4 2"/></g></svg>
                </a>`).join('')}`;
        }
        this.resetSelection();
    }

    // --- Selection ---

    items() {
        return Array.from(this.resultsTarget.querySelectorAll('.search-palette__result'));
    }

    resetSelection() {
        this.selectedIndex = -1;
        this.hidePreview();
    }

    select(index) {
        const items = this.items();
        items.forEach((item, i) => {
            item.classList.toggle('search-palette__result--active', i === index);
            item.setAttribute('aria-selected', i === index ? 'true' : 'false');
        });
        this.selectedIndex = index;
        if (index >= 0 && items[index]) {
            items[index].scrollIntoView({ block: 'nearest' });
            this.showPreview(items[index]);
        } else {
            this.hidePreview();
        }
    }

    moveSelection(delta) {
        const count = this.items().length;
        if (count === 0) {
            return;
        }
        this.select(Math.max(-1, Math.min(this.selectedIndex + delta, count - 1)));
    }

    openSelected() {
        const items = this.items();
        // Without a selection, Enter opens the first book
        const target = items[this.selectedIndex] || items.find((item) => !item.hasAttribute('data-all-results'));
        if (target) {
            this.follow(target);
        }
    }

    goToAllResults() {
        if (this.hasSearch()) {
            this.close();
            window.location.href = this.allUrl || `${this.allUrlValue}?${toSearchParams(this.state)}`;
        }
    }

    follow(item) {
        if (item.hasAttribute('data-all-results')) {
            this.goToAllResults();
            return;
        }
        this.remember(item);
        this.close();
        window.location.href = item.getAttribute('href');
    }

    remember(item) {
        const { recentTitle, recentUrl, recentCover, recentMeta } = item.dataset;
        if (recentTitle && recentUrl) {
            saveRecent({ title: recentTitle, url: recentUrl, cover: recentCover || '', meta: recentMeta || '' });
        }
    }

    handleResultsClick(event) {
        const item = event.target instanceof Element ? event.target.closest('.search-palette__result') : null;
        if (item && event.target.closest('[data-filter-button]')) {
            event.preventDefault();
            this.filterBy(item);
            return;
        }
        if (!item || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
            // Let the browser open new tabs as usual
            if (item) {
                this.remember(item);
            }
            return;
        }
        event.preventDefault();
        this.follow(item);
    }

    handleResultsHover(event) {
        const item = event.target instanceof Element ? event.target.closest('.search-palette__result') : null;
        if (!item) {
            return;
        }
        clearTimeout(this.hoverTimer);
        this.hoverTimer = setTimeout(() => {
            const index = this.items().indexOf(item);
            if (index >= 0 && index !== this.selectedIndex) {
                this.select(index);
            }
        }, 150);
    }

    // --- Preview ---

    showPreview(item) {
        const template = item.querySelector('template.search-palette__preview-template');
        if (!template) {
            this.hidePreview();
            return;
        }
        this.previewTarget.replaceChildren(template.content.cloneNode(true));
        this.element.classList.add('search-palette--has-preview');
    }

    hidePreview() {
        this.previewTarget.replaceChildren();
        this.element.classList.remove('search-palette--has-preview');
    }
}
