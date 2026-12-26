// Entry of every page (templates/ui/bare.html.twig): Tailwind + the shadcn kit components, Stimulus controllers
import './bootstrap.js';
// Before ui.css, which restyles it (hence not auto-imported in controllers.json)
import 'tom-select/dist/css/tom-select.default.css';
import './styles/ui.css';

window.addEventListener('manager:flush', () => {
    setTimeout(() => location.reload(), 500);
});
