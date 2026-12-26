import { Controller } from '@hotwired/stimulus';
import { saveState } from '../search-state.js';

// Mirrors the results page state into the session storage, so the search palette picks it up.
export default class extends Controller {
    static values = { state: Object };

    stateValueChanged(state) {
        saveState({ query: state.query || '', filters: state.filters || {} });
    }

    scrollTop() {
        this.element.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
}
