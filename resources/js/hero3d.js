/*
 * The start page's 3D scene: two rings of glass time slots turning slowly
 * behind the product, like a clock face of bookings. Every moment a free
 * slot is taken and lights up orange, the way a day fills in Broner; a few
 * glow violet while they wait for approval.
 *
 * Loaded only on wide screens with WebGL. Pauses when off screen or in a
 * background tab; draws one still frame when the person prefers less motion.
 */
import {
    Color, DirectionalLight, Group, HemisphereLight, InstancedMesh, MathUtils, MeshStandardMaterial, Object3D,
    PerspectiveCamera, PMREMGenerator, PointLight, Scene, WebGLRenderer,
} from 'three';
import { RoundedBoxGeometry } from 'three/examples/jsm/geometries/RoundedBoxGeometry.js';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';

const css = (name, fallback) => getComputedStyle(document.documentElement).getPropertyValue(name).trim() || fallback;

/** One ring of slot tiles around the centre, each tile with its own colour and pop. */
function makeRing({ count, radius, size, palette, bookedShare }) {
    const geometry = new RoundedBoxGeometry(size[0], size[1], size[2], 3, Math.min(size[1], size[2]) * 0.35);
    const material = new MeshStandardMaterial({ roughness: 0.22, metalness: 0.15, transparent: true, opacity: 0.88 });
    const mesh = new InstancedMesh(geometry, material, count);
    const tiles = Array.from({ length: count }, (_, i) => {
        const booked = Math.random() < bookedShare;
        const kind = booked ? (Math.random() < 0.15 ? 'wait' : 'booked') : 'free';
        const color = palette[kind].clone();
        return { angle: (i / count) * Math.PI * 2, kind, color, target: palette[kind], pop: 0 };
    });

    const dummy = new Object3D();
    const place = (time) => {
        tiles.forEach((tile, i) => {
            const bob = Math.sin(time * 0.0012 + i * 0.7) * 0.04;
            const lift = Math.sin(Math.min(tile.pop, 1) * Math.PI) * 0.55;
            dummy.position.set(Math.cos(tile.angle) * radius, Math.sin(tile.angle) * radius, bob + lift);
            dummy.rotation.set(0, 0, tile.angle + Math.PI / 2);
            const scale = 1 + Math.sin(Math.min(tile.pop, 1) * Math.PI) * 0.35;
            dummy.scale.setScalar(scale);
            dummy.updateMatrix();
            mesh.setMatrixAt(i, dummy.matrix);
            tile.color.lerp(tile.target, 0.08);
            mesh.setColorAt(i, tile.color);
        });
        mesh.instanceMatrix.needsUpdate = true;
        mesh.instanceColor.needsUpdate = true;
    };

    return { mesh, tiles, place, dispose: () => { geometry.dispose(); material.dispose(); } };
}

export function mount(stage) {
    let renderer;
    try {
        renderer = new WebGLRenderer({ antialias: true, alpha: true, powerPreference: 'low-power' });
    } catch {
        return () => {};
    }
    renderer.setPixelRatio(Math.min(window.devicePixelRatio, 2));
    renderer.domElement.setAttribute('aria-hidden', 'true');
    renderer.domElement.style.cssText = 'width:100%;height:100%;display:block';
    stage.append(renderer.domElement);

    const scene = new Scene();
    const pmrem = new PMREMGenerator(renderer);
    const environment = pmrem.fromScene(new RoomEnvironment(), 0.04).texture;
    scene.environment = environment;
    scene.environmentIntensity = 0.9;

    const camera = new PerspectiveCamera(35, 1, 0.1, 100);
    camera.position.set(0, 0, 13);

    scene.add(new HemisphereLight(0xffffff, new Color(css('--color-canvas', '#f7f7f5')), 1.4));
    const sun = new DirectionalLight(0xffffff, 1.8);
    sun.position.set(4, 7, 9);
    scene.add(sun);

    const brand = new Color(css('--color-brand', '#f97316'));
    const glow = new PointLight('#f97316', 40, 18);
    glow.position.set(-2.5, -2, 4);
    scene.add(glow);

    const palette = {
        free: new Color('#3b3447'),
        booked: brand,
        wait: new Color(css('--color-violet', '#8b5cf6')),
    };

    const dial = new Group();
    dial.rotation.set(-0.95, 0.38, 0.12);
    scene.add(dial);

    const outer = makeRing({ count: 40, radius: 4.15, size: [0.44, 0.3, 0.22], palette, bookedShare: 0.3 });
    const inner = makeRing({ count: 28, radius: 3.05, size: [0.36, 0.24, 0.18], palette, bookedShare: 0.22 });
    const outerSpin = new Group();
    const innerSpin = new Group();
    outerSpin.add(outer.mesh);
    innerSpin.add(inner.mesh);
    innerSpin.position.z = -0.35;
    dial.add(outerSpin, innerSpin);

    /** A free slot is taken; once the day is full enough, an old one frees up again. */
    const bookOne = () => {
        const ring = Math.random() < 0.7 ? outer : inner;
        const free = ring.tiles.filter((tile) => tile.kind === 'free');
        const taken = ring.tiles.filter((tile) => tile.kind !== 'free');
        if (taken.length / ring.tiles.length > 0.5) {
            const tile = taken[Math.floor(Math.random() * taken.length)];
            tile.kind = 'free';
            tile.target = palette.free;
        }
        if (!free.length) return;
        const tile = free[Math.floor(Math.random() * free.length)];
        tile.kind = 'booked';
        tile.target = palette.booked;
        tile.pop = 0.0001;
    };

    const pointer = { x: 0, y: 0, tx: 0, ty: 0 };
    const onPointer = (event) => {
        pointer.tx = (event.clientX / window.innerWidth - 0.5) * 2;
        pointer.ty = (event.clientY / window.innerHeight - 0.5) * 2;
    };
    let lastScroll = window.scrollY;
    let spinBoost = 0;
    const onScroll = () => {
        spinBoost += (window.scrollY - lastScroll) * 0.00025;
        lastScroll = window.scrollY;
    };
    window.addEventListener('pointermove', onPointer, { passive: true });
    window.addEventListener('scroll', onScroll, { passive: true });

    const resize = () => {
        const { width, height } = stage.getBoundingClientRect();
        if (!width || !height) return;
        renderer.setSize(width, height, false);
        camera.aspect = width / height;
        camera.updateProjectionMatrix();
    };
    const sizes = new ResizeObserver(resize);
    sizes.observe(stage);
    resize();

    const still = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let visible = true;
    let frame = 0;
    let previous = performance.now();
    let sinceBooking = 0;

    const draw = (now) => {
        const delta = Math.min(now - previous, 50);
        previous = now;

        sinceBooking += delta;
        if (sinceBooking > 650) {
            sinceBooking = 0;
            bookOne();
        }
        [outer, inner].forEach((ring) => ring.tiles.forEach((tile) => {
            if (tile.pop > 0) tile.pop = tile.pop >= 1 ? 0 : tile.pop + delta / 700;
        }));

        spinBoost *= 0.94;
        outerSpin.rotation.z += (0.00011 + spinBoost * 0.02) * delta;
        innerSpin.rotation.z -= (0.00016 + spinBoost * 0.02) * delta;

        pointer.x = MathUtils.lerp(pointer.x, pointer.tx, 0.04);
        pointer.y = MathUtils.lerp(pointer.y, pointer.ty, 0.04);
        dial.rotation.y = 0.38 + pointer.x * 0.16;
        dial.rotation.x = -0.95 + pointer.y * 0.1;
        dial.position.y = Math.sin(now * 0.0004) * 0.12;

        outer.place(now);
        inner.place(now);
        renderer.render(scene, camera);
    };

    const loop = (now) => {
        frame = 0;
        if (!visible || document.hidden) return;
        draw(now);
        frame = requestAnimationFrame(loop);
    };
    const start = () => {
        if (still || frame || !visible || document.hidden) return;
        previous = performance.now();
        frame = requestAnimationFrame(loop);
    };

    // Settle the colours, then either keep turning or stay as a picture.
    for (let i = 0; i < 40; i++) {
        outer.place(0);
        inner.place(0);
    }
    renderer.render(scene, camera);
    stage.dataset.ready = '1';

    const onScreen = new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        start();
    });
    onScreen.observe(stage);
    const onVisibility = () => start();
    document.addEventListener('visibilitychange', onVisibility);
    start();

    return () => {
        cancelAnimationFrame(frame);
        onScreen.disconnect();
        sizes.disconnect();
        window.removeEventListener('pointermove', onPointer);
        window.removeEventListener('scroll', onScroll);
        document.removeEventListener('visibilitychange', onVisibility);
        outer.dispose();
        inner.dispose();
        environment.dispose();
        pmrem.dispose();
        renderer.dispose();
        renderer.domElement.remove();
    };
}
