/*
 * Start page: content rises into view, cards catch the light, and on wide
 * screens a 3D ring of booking slots turns behind the product.
 */
import { reveal, spotlight } from './motion.js';

reveal();
spotlight();

const stage = document.getElementById('hero-3d');
const canDraw = () => {
    try {
        return !!document.createElement('canvas').getContext('webgl2');
    } catch {
        return false;
    }
};

if (stage && window.matchMedia('(min-width: 640px)').matches && canDraw()) {
    import('./hero3d.js').then(({ mount }) => mount(stage)).catch(() => {});
}
