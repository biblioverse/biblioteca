// Tailwind v4 for the app stylesheet only: the CSS imported by dependencies (Tom Select, Live Components, the Vue reader) is left as is
module.exports = (api) => ({
    plugins: (api.file ?? '').endsWith('/assets/styles/ui.css')
        ? { '@tailwindcss/postcss': {} }
        : {},
});
