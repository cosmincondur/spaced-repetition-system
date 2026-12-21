import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    connect() {
        const saved = localStorage.getItem('theme');
        if (saved) document.documentElement.dataset.theme = saved;
        const blocks = this.element.querySelectorAll('pre code');
        if (blocks.length) {
            import('../vendor/highlight.js').then(({default: hljs}) => {
                for (const block of blocks) hljs.highlightElement(block);
            });
        }
    }

    theme() {
        const value = getComputedStyle(document.documentElement).colorScheme === 'dark' ? 'light' : 'dark';
        document.documentElement.dataset.theme = value;
        localStorage.setItem('theme', value);
    }

    shortcut(event) {
        if (event.metaKey || event.ctrlKey || event.altKey || event.target.closest('input, textarea, select')) return;
        if (event.key === 'a') this.element.querySelector('.nav-card_edit')?.click();
        if (event.key === 'Escape') this.element.querySelector('[data-cancel]')?.click();
    }
}
