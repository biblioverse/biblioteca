// Entry of every page (templates/ui/bare.html.twig): Tailwind + the shadcn kit components, Stimulus controllers
import './bootstrap.js';
import './styles/ui.css';

window.addEventListener('manager:flush', () => {
    setTimeout(() => location.reload(), 500);
});
