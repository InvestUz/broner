/*
 * Small motion helpers shared by the pages. Everything here only adds
 * movement to content that is already in place: with reduced motion, or
 * without this script, the page reads the same.
 */

export const prefersStill = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** Elements marked data-reveal rise into view once, the first time they are scrolled to. */
export function reveal(root = document) {
    const items = root.querySelectorAll('[data-reveal]:not(.is-in)');
    if (prefersStill() || !('IntersectionObserver' in window)) {
        items.forEach((item) => item.classList.add('is-in'));
        return;
    }
    document.documentElement.classList.add('js-motion');
    const watcher = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            entry.target.classList.add('is-in');
            watcher.unobserve(entry.target);
        });
    }, { rootMargin: '0px 0px -8% 0px', threshold: 0.12 });
    items.forEach((item) => watcher.observe(item));
}

/** A soft light follows the pointer across cards marked .spot. */
export function spotlight(root = document) {
    root.addEventListener('pointermove', (event) => {
        const card = event.target.closest?.('.spot');
        if (!card) return;
        const box = card.getBoundingClientRect();
        card.style.setProperty('--mx', `${event.clientX - box.left}px`);
        card.style.setProperty('--my', `${event.clientY - box.top}px`);
    }, { passive: true });
}

/** Figures such as "120 000 UZS" or "67%" count up from zero to their value. */
export function countUp(elements, duration = 750) {
    if (prefersStill()) return;
    elements.forEach((element) => {
        const match = element.textContent.trim().match(/^([\d\s]*\d)(.*)$/);
        if (!match) return;
        const target = Number(match[1].replace(/\s/g, ''));
        if (!target) return;
        const rest = match[2];
        const started = performance.now();
        const step = (now) => {
            const progress = Math.min((now - started) / duration, 1);
            const eased = 1 - (1 - progress) ** 3;
            element.textContent = `${String(Math.round(target * eased)).replace(/\B(?=(\d{3})+(?!\d))/g, ' ')}${rest}`;
            if (progress < 1) requestAnimationFrame(step);
        };
        requestAnimationFrame(step);
    });
}
