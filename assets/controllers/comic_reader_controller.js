import { Controller } from '@hotwired/stimulus';
import { responseError, showError } from '../error-report.js';

/*
 * Comic reader (templates/book/reader-files.html.twig): one page at a time, without reloading.
 * Keys (arrows, space, page up/down, home/end), taps on the sides, swipes; the next pages are preloaded and the page
 * is saved in the background. Fit (screen or width) and reading direction are remembered in the browser.
 */
export default class extends Controller {
    static targets = ['stage', 'image', 'spinner', 'chrome', 'slider', 'counter', 'fitButton', 'rtlButton', 'end'];
    static values = { pages: Array, page: Number, book: Number, progressUrl: String };

    connect() {
        this.fit = localStorage.getItem('comic-reader:fit') ?? 'screen';
        this.rtl = localStorage.getItem(`comic-reader:rtl:${this.bookValue}`) === '1';
        this.preloaded = new Map();
        this.applyFit();
        this.applyRtl();
        this.show(this.pageValue, false);
    }

    disconnect() {
        clearTimeout(this.saveTimeout);
    }

    // Navigation

    next() {
        if (this.pageValue >= this.pagesValue.length) {
            this.endTarget.hidden = false;
            return;
        }
        this.show(this.pageValue + 1);
    }

    previous() {
        if (!this.endTarget.hidden) {
            this.endTarget.hidden = true;
            return;
        }
        this.show(this.pageValue - 1);
    }

    restart() {
        this.endTarget.hidden = true;
        this.show(1);
    }

    slide(event) {
        this.show(Number(event.target.value));
    }

    key(event) {
        if (event.target.closest('input, textarea, select') && event.target !== this.sliderTarget) {
            return;
        }
        const forward = this.rtl ? 'ArrowLeft' : 'ArrowRight';
        const backward = this.rtl ? 'ArrowRight' : 'ArrowLeft';
        const actions = {
            [forward]: () => this.next(),
            [backward]: () => this.previous(),
            PageDown: () => this.next(),
            PageUp: () => this.previous(),
            ' ': () => (event.shiftKey ? this.previous() : this.next()),
            Home: () => this.show(1),
            End: () => this.show(this.pagesValue.length),
            f: () => this.fullscreen(),
            Escape: () => (this.endTarget.hidden ? null : (this.endTarget.hidden = true)),
        };
        const action = actions[event.key];
        // Fitted to the width, space and page keys scroll the page before turning it
        const direction = event.key === 'PageUp' || (event.key === ' ' && event.shiftKey) ? -1 : 1;
        if (this.fit === 'width' && [' ', 'PageDown', 'PageUp'].includes(event.key) && this.canScroll(direction)) {
            event.preventDefault();
            this.stageTarget.scrollBy({ top: direction * this.stageTarget.clientHeight * 0.85, behavior: 'smooth' });
            return;
        }
        if (action) {
            event.preventDefault();
            action();
        }
    }

    // A tap on the left third goes back, on the right third forward, in the middle shows or hides the bars
    tap(event) {
        if (this.swiped) {
            this.swiped = false;
            return;
        }
        const rect = this.stageTarget.getBoundingClientRect();
        const x = (event.clientX - rect.left) / rect.width;
        if (x < 1 / 3) {
            this.rtl ? this.next() : this.previous();
        } else if (x > 2 / 3) {
            this.rtl ? this.previous() : this.next();
        } else {
            this.chromeTargets.forEach((bar) => bar.toggleAttribute('data-hidden'));
        }
    }

    touchStart(event) {
        this.touch = { x: event.changedTouches[0].clientX, y: event.changedTouches[0].clientY };
    }

    touchEnd(event) {
        if (!this.touch) {
            return;
        }
        const dx = event.changedTouches[0].clientX - this.touch.x;
        const dy = event.changedTouches[0].clientY - this.touch.y;
        this.touch = null;
        if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) {
            this.swiped = true;
            (dx < 0) !== this.rtl ? this.next() : this.previous();
        }
    }

    // Display options

    toggleFit() {
        this.fit = this.fit === 'width' ? 'screen' : 'width';
        localStorage.setItem('comic-reader:fit', this.fit);
        this.applyFit();
    }

    toggleRtl() {
        this.rtl = !this.rtl;
        localStorage.setItem(`comic-reader:rtl:${this.bookValue}`, this.rtl ? '1' : '0');
        this.applyRtl();
    }

    fullscreen() {
        if (document.fullscreenElement) {
            document.exitFullscreen();
        } else {
            this.element.requestFullscreen?.();
        }
    }

    // Internals

    show(page, save = true) {
        const count = this.pagesValue.length;
        page = Math.min(Math.max(1, page), count);
        this.pageValue = page;
        this.counterTarget.textContent = page;
        this.sliderTarget.value = page;
        this.spinnerTarget.hidden = false;
        const url = this.pagesValue[page - 1];
        this.imageTarget.onload = () => (this.spinnerTarget.hidden = true);
        this.imageTarget.src = url;
        this.imageTarget.alt = `${document.title} — ${page}`;
        if (this.imageTarget.complete) {
            this.spinnerTarget.hidden = true;
        }
        this.stageTarget.scrollTo(0, 0);
        [page + 1, page + 2, page - 1].filter((p) => p >= 1 && p <= count).forEach((p) => this.preload(this.pagesValue[p - 1]));

        const address = new URL(window.location.href);
        address.searchParams.set('page', page);
        history.replaceState(null, '', address);
        if (save) {
            clearTimeout(this.saveTimeout);
            this.saveTimeout = setTimeout(() => this.save(page), 400);
        }
    }

    preload(url) {
        if (!this.preloaded.has(url)) {
            const image = new Image();
            image.src = url;
            this.preloaded.set(url, image);
        }
    }

    save(page) {
        fetch(this.progressUrlValue, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ page }),
        }).then(async (response) => {
            if (!response.ok) {
                showError(await responseError(response));
            }
        }).catch(showError);
    }

    applyFit() {
        this.stageTarget.dataset.fit = this.fit;
        this.imageTarget.dataset.fit = this.fit;
        this.fitButtonTarget.setAttribute('aria-pressed', this.fit === 'width' ? 'true' : 'false');
    }

    applyRtl() {
        this.rtlButtonTarget.setAttribute('aria-pressed', this.rtl ? 'true' : 'false');
        this.sliderTarget.style.direction = this.rtl ? 'rtl' : 'ltr';
    }

    canScroll(direction) {
        const stage = this.stageTarget;
        return direction > 0 ? stage.scrollTop + stage.clientHeight < stage.scrollHeight - 2 : stage.scrollTop > 0;
    }
}
