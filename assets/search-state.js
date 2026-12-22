// Search state shared by the search palette and the results page, kept for the browser tab session.
const STATE_KEY = 'biblioteca-search';
const RECENT_KEY = 'biblioteca-search-recent';
const RECENT_MAX = 6;

function normalizeFilters(filters) {
    if (!filters || typeof filters !== 'object' || Array.isArray(filters)) {
        return {};
    }
    const result = {};
    Object.entries(filters).forEach(([field, values]) => {
        const list = (Array.isArray(values) ? values : [values]).filter((v) => typeof v === 'string' && v !== '');
        if (list.length > 0) {
            result[field] = [...new Set(list)];
        }
    });
    return result;
}

export function loadState() {
    try {
        const state = JSON.parse(sessionStorage.getItem(STATE_KEY)) || {};
        return {
            query: typeof state.query === 'string' ? state.query : '',
            filters: normalizeFilters(state.filters),
            open: state.open === true,
        };
    } catch {
        return { query: '', filters: {}, open: false };
    }
}

export function saveState(changes) {
    const state = { ...loadState(), ...changes };
    state.filters = normalizeFilters(state.filters);
    try {
        sessionStorage.setItem(STATE_KEY, JSON.stringify(state));
    } catch {
        // storage full or unavailable
    }
    return state;
}

// Query string understood by the server: query=…&filters[tags][]=…
export function toSearchParams({ query, filters }, extra = {}) {
    const params = new URLSearchParams();
    if (query) {
        params.set('query', query);
    }
    Object.entries(filters || {}).forEach(([field, values]) => {
        values.forEach((value) => params.append(`filters[${field}][]`, value));
    });
    Object.entries(extra).forEach(([key, value]) => params.set(key, String(value)));
    return params;
}

export function loadRecents() {
    try {
        const recents = JSON.parse(localStorage.getItem(RECENT_KEY));
        return Array.isArray(recents) ? recents.filter((r) => r && typeof r.url === 'string' && typeof r.title === 'string') : [];
    } catch {
        return [];
    }
}

export function saveRecent(book) {
    const recents = [book, ...loadRecents().filter((r) => r.url !== book.url)].slice(0, RECENT_MAX);
    try {
        localStorage.setItem(RECENT_KEY, JSON.stringify(recents));
    } catch {
        // storage full or unavailable
    }
}

export function escapeHtml(text) {
    const map = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' };
    return String(text ?? '').replace(/[&<>"']/g, (m) => map[m]);
}
