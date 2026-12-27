import { Controller } from '@hotwired/stimulus';
import { responseError, showError } from '../error-report.js';
import '../foliate-js/view.js';

/* stimulusFetch: 'lazy' */

// Reader themes; "auto" follows the theme of the app
const THEMES = {
    light: { bg: '#ffffff', fg: '#1c1b1a', link: '#9a3412', border: 'rgba(0,0,0,.1)' },
    sepia: { bg: '#f4ecd8', fg: '#4b3a2a', link: '#8a4b14', border: 'rgba(75,58,42,.18)' },
    dark: { bg: '#141312', fg: '#e6e1da', link: '#f0a37a', border: 'rgba(255,255,255,.1)' },
};
const FONTS = {
    serif: 'Georgia, "Iowan Old Style", "Palatino Linotype", serif',
    sans: 'system-ui, -apple-system, "Segoe UI", sans-serif',
};
const DEFAULTS = { size: 100, lineHeight: 1.6, font: 'book', theme: 'auto', width: 'narrow' };
const SETTINGS_KEY = 'ebook-reader:settings';

/*
 * EPUB and MOBI reader (templates/book/reader-files-epub.html.twig): foliate-js (assets/foliate-js) displays the book,
 * this controller adds the table of contents, the display settings, the navigation and saves the progress.
 */
export default class extends Controller {
    static targets = ['view', 'loading', 'error', 'panel', 'panelButton', 'backdrop', 'toc', 'tocEmpty', 'tocItem', 'setting', 'size', 'chapter', 'slider', 'percent', 'next'];
    static values = { file: String, percent: Number, book: Number, progressUrl: String };

    async connect() {
        this.settings = { ...DEFAULTS, ...JSON.parse(localStorage.getItem(SETTINGS_KEY) ?? '{}') };
        this.ready = false;
        this.applySettings();
        this.showFraction(this.percentValue);

        // Exact position on this device (CFI), else the progress saved on the server (percent, from any device)
        this.cfiKey = `ebook-reader:cfi:${this.bookValue}`;
        const cfi = new URLSearchParams(window.location.search).get('cfi') || localStorage.getItem(this.cfiKey);
        const resuming = !cfi && this.percentValue > 0 && this.percentValue < 1;
        // Opening a saved position is not a move of the reader, see moved()
        this.opening = resuming || Boolean(cfi);

        const view = document.createElement('foliate-view');
        this.view = view;
        this.viewTarget.append(view);
        try {
            await view.open(this.fileValue);
            if (this.view !== view) {
                return;
            }
            view.addEventListener('load', ({ detail }) => this.pageLoaded(detail.doc));
            view.addEventListener('relocate', ({ detail }) => this.relocated(detail));
            // After the view's own listener, which calls relocated()
            view.renderer.addEventListener('relocate', ({ detail }) => this.moved(detail.reason));
            this.applySettings();
            this.showToc(view.book.toc ?? []);
            this.loadingTarget.hidden = true;
            if (cfi) {
                await view.goTo(cfi);
            } else {
                // The progress is given as the first location: moving once the book is open is ignored, it is still displaying
                await view.init(resuming ? { lastLocation: { fraction: this.percentValue } } : {});
            }
            this.ready = true;
        } catch (error) {
            if (this.view !== view) {
                return;
            }
            console.error(error);
            view.remove();
            this.view = null;
            this.loadingTarget.hidden = true;
            this.errorTarget.hidden = false;
        }
    }

    disconnect() {
        clearTimeout(this.saveTimeout);
        const view = this.view;
        this.view = null;
        this.ready = false;
        if (view?.renderer) {
            view.close();
            view.book.destroy?.();
        }
        view?.remove();
    }

    // Navigation

    next() {
        if (this.ready) {
            this.view.next();
        }
    }

    previous() {
        if (this.ready) {
            this.view.prev();
        }
    }

    seek(event) {
        if (this.ready) {
            this.view.goToFraction(event.target.value / 1000);
        }
    }

    goTo({ params }) {
        if (this.ready) {
            this.view.goTo(params.href);
        }
        this.closePanels();
    }

    // Keys pressed in the page and in the book, which is in an iframe
    key(event) {
        if (event.ctrlKey || event.metaKey || event.altKey || event.target.closest?.('input, textarea, select')) {
            return;
        }
        const actions = {
            ArrowRight: () => this.next(),
            ArrowDown: () => this.next(),
            PageDown: () => this.next(),
            ArrowLeft: () => this.previous(),
            ArrowUp: () => this.previous(),
            PageUp: () => this.previous(),
            ' ': () => (event.shiftKey ? this.previous() : this.next()),
        };
        if (event.key === 'Escape') {
            this.closePanels();
        } else if (actions[event.key] && !(event.key === ' ' && event.target.closest?.('button, a'))) {
            event.preventDefault();
            actions[event.key]();
        }
    }

    pageLoaded(doc) {
        doc.addEventListener('keydown', (event) => this.key(event));

        // Turns the page after a long scroll, once it stops
        let distance = 0;
        let stopped;
        doc.addEventListener('wheel', (event) => {
            clearTimeout(stopped);
            distance += event.deltaY;
            stopped = setTimeout(() => {
                if (Math.abs(distance) >= 750) {
                    distance > 0 ? this.next() : this.previous();
                }
                distance = 0;
            }, 50);
        }, { passive: true });

        // foliate-js handles the swipes itself, except in books with a fixed layout
        if (this.view?.isFixedLayout) {
            let start = null;
            doc.addEventListener('touchstart', ({ changedTouches: [touch] }) => (start = { x: touch.clientX, y: touch.clientY }), { passive: true });
            doc.addEventListener('touchend', ({ changedTouches: [touch] }) => {
                const dx = touch.clientX - (start?.x ?? touch.clientX);
                const dy = touch.clientY - (start?.y ?? touch.clientY);
                if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) {
                    dx < 0 ? this.next() : this.previous();
                }
            });
        }
    }

    // Position

    relocated({ fraction, tocItem, cfi }) {
        this.showFraction(fraction ?? 0);
        this.chapterTarget.textContent = (tocItem?.label ?? '').trim();
        this.tocTarget.querySelectorAll('button').forEach((button) => {
            button.setAttribute('aria-current', button.dataset.ebookReaderHrefParam === tocItem?.href ? 'true' : 'false');
        });
        if (cfi) {
            localStorage.setItem(this.cfiKey, cfi);
            const address = new URL(window.location.href);
            address.searchParams.set('cfi', cfi);
            history.replaceState(null, '', address);
        }
    }

    // Saves the progress when the reader moves, not when opening a saved position: the server rounds it to a page, saving
    // it again could move it back
    moved(reason) {
        // Same position in a new layout (page displayed, window resized, text size)
        if (reason === 'anchor') {
            return;
        }
        if (this.opening && reason === 'navigation') {
            this.opening = false;
            return;
        }
        clearTimeout(this.saveTimeout);
        this.saveTimeout = setTimeout(() => this.save(), 600);
    }

    save() {
        fetch(this.progressUrlValue, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ percent: this.fraction, cfi: this.view.lastLocation?.cfi }),
        }).then(async (response) => {
            if (!response.ok) {
                showError(await responseError(response));
            }
        }).catch(showError);
    }

    showFraction(fraction) {
        this.fraction = fraction;
        this.sliderTarget.value = Math.round(fraction * 1000);
        this.percentTarget.textContent = `${Math.round(fraction * 100)} %`;
        if (this.hasNextTarget) {
            this.nextTarget.hidden = fraction < 0.99;
        }
    }

    // Panels: table of contents and display settings

    togglePanel({ params }) {
        this.openPanel(this.panelTargets.find((panel) => panel.dataset.panel === params.panel && panel.hidden));
    }

    closePanels() {
        this.openPanel(null);
    }

    openPanel(opened) {
        this.panelTargets.forEach((panel) => (panel.hidden = panel !== opened));
        this.panelButtonTargets.forEach((button) => {
            button.setAttribute('aria-expanded', button.dataset.ebookReaderPanelParam === opened?.dataset.panel ? 'true' : 'false');
        });
        this.backdropTarget.hidden = !opened;
    }

    showToc(items) {
        const add = (list, depth) => list.forEach((item) => {
            const button = this.tocItemTarget.content.firstElementChild.cloneNode(true);
            button.textContent = (item.label ?? '').trim();
            button.dataset.ebookReaderHrefParam = item.href ?? '';
            button.disabled = !item.href;
            button.style.paddingInlineStart = `${0.5 + depth}rem`;
            this.tocTarget.append(button);
            add(item.subitems ?? [], depth + 1);
        });
        add(items, 0);
        this.tocEmptyTarget.hidden = items.length > 0;
    }

    // Display settings, remembered in the browser

    set({ params: { name, value } }) {
        this.settings[name] = value;
        this.saveSettings();
    }

    resize({ params: { step } }) {
        this.settings.size = Math.min(200, Math.max(70, this.settings.size + step));
        this.saveSettings();
    }

    saveSettings() {
        localStorage.setItem(SETTINGS_KEY, JSON.stringify(this.settings));
        this.applySettings();
    }

    applySettings() {
        const { bg, fg, border } = this.theme;
        this.element.style.setProperty('--reader-bg', bg);
        this.element.style.setProperty('--reader-fg', fg);
        this.element.style.setProperty('--reader-border', border);
        this.sizeTarget.textContent = `${this.settings.size}%`;
        this.settingTargets.forEach((button) => {
            const { ebookReaderNameParam: name, ebookReaderValueParam: value } = button.dataset;
            button.setAttribute('aria-pressed', String(this.settings[name]) === value ? 'true' : 'false');
        });

        const renderer = this.view?.renderer;
        if (renderer) {
            renderer.setStyles?.(this.css());
            renderer.setAttribute('max-inline-size', this.settings.width === 'wide' ? '1000px' : '680px');
            renderer.setAttribute('margin', '48px');
            renderer.setAttribute('gap', '6%');
        }
    }

    get theme() {
        const appTheme = document.documentElement.classList.contains('dark') ? 'dark' : 'light';

        return THEMES[this.settings.theme] ?? THEMES[appTheme];
    }

    css() {
        const theme = this.theme;
        const { size, lineHeight, font } = this.settings;
        const family = FONTS[font];
        // Books set their own colors: keep them on the white theme, replace them on the others
        const recolor = theme === THEMES.light ? '' : `
            body * { color: inherit !important; background-color: transparent !important; border-color: ${theme.border} !important; }
            a, a * { color: ${theme.link} !important; }`;

        return `
            html { color-scheme: ${theme === THEMES.dark ? 'dark' : 'light'}; }
            html, body { background: ${theme.bg} !important; color: ${theme.fg} !important; }
            body { font-size: ${size}% !important; line-height: ${lineHeight} !important; ${family ? `font-family: ${family} !important;` : ''} }
            p, li, blockquote, dd { line-height: inherit !important; ${family ? 'font-family: inherit !important;' : ''} }
            img, svg, video { max-width: 100%; height: auto; }
            ${recolor}`;
    }
}
