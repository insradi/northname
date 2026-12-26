// Storefront hero: archipelago contour lines behind the search (ported from storefront/index.html).
function contourChart(cv) {
    const ctx = cv.getContext('2d');
    const P = new Uint8Array(512);
    (function () {
        const p = [...Array(256).keys()];
        let s = 1917;
        for (let i = 255; i > 0; i--) {
            s = (s * 16807) % 2147483647;
            const j = s % (i + 1);
            [p[i], p[j]] = [p[j], p[i]];
        }
        for (let i = 0; i < 512; i++) P[i] = p[i & 255];
    })();
    const fade = (t) => t * t * (3 - 2 * t);
    function vnoise(x, y) {
        const xi = Math.floor(x), yi = Math.floor(y), xf = x - xi, yf = y - yi;
        const r = (a, b) => P[(P[a & 255] + b) & 255] / 255;
        const a = r(xi, yi), b = r(xi + 1, yi), c = r(xi, yi + 1), d = r(xi + 1, yi + 1), u = fade(xf), v = fade(yf);
        return a + (b - a) * u + (c - a) * v + (a - b - c + d) * u * v;
    }
    const field = (x, y) => vnoise(x, y) * 0.55 + vnoise(x * 2.1 + 7, y * 2.1 + 3) * 0.28 + vnoise(x * 4.3 + 11, y * 4.3 + 5) * 0.17;

    function draw() {
        const r = cv.getBoundingClientRect(), dpr = Math.min(window.devicePixelRatio || 1, 2);
        cv.width = Math.round(r.width * dpr);
        cv.height = Math.round(r.height * dpr);
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, r.width, r.height);
        const cs = getComputedStyle(document.documentElement);
        const soft = cs.getPropertyValue('--contour').trim(), strong = cs.getPropertyValue('--contour-strong').trim();
        const step = 7, cols = Math.ceil(r.width / step) + 1, rows = Math.ceil(r.height / step) + 1, sc = 1 / 150;
        const narrow = r.width < 760;
        const g = new Float32Array(cols * rows);
        for (let j = 0; j < rows; j++) {
            for (let i = 0; i < cols; i++) {
                const x = i * step, y = j * step;
                // Fade islands toward the left so the headline stays on open water.
                const w = narrow ? 0.75 : Math.min(1, Math.max(0, (x / r.width - 0.28) / 0.4));
                g[j * cols + i] = field(x * sc + 3.2, y * sc + 1.4) * (0.72 + 0.38 * w) - (1 - w) * 0.12;
            }
        }
        [0.5, 0.54, 0.58, 0.62, 0.66, 0.7, 0.74].forEach((lv, li) => {
            ctx.beginPath();
            for (let j = 0; j < rows - 1; j++) {
                for (let i = 0; i < cols - 1; i++) {
                    const a = g[j * cols + i], b = g[j * cols + i + 1], c = g[(j + 1) * cols + i + 1], d = g[(j + 1) * cols + i];
                    const code = (a > lv ? 8 : 0) | (b > lv ? 4 : 0) | (c > lv ? 2 : 0) | (d > lv ? 1 : 0);
                    if (code === 0 || code === 15) continue;
                    const x = i * step, y = j * step, t = (p, q) => (lv - p) / (q - p);
                    const T = [x + step * t(a, b), y], R = [x + step, y + step * t(b, c)], B = [x + step * t(d, c), y + step], L = [x, y + step * t(a, d)];
                    const seg = (p, q) => { ctx.moveTo(p[0], p[1]); ctx.lineTo(q[0], q[1]); };
                    switch (code) {
                        case 1: case 14: seg(L, B); break;
                        case 2: case 13: seg(B, R); break;
                        case 3: case 12: seg(L, R); break;
                        case 4: case 11: seg(T, R); break;
                        case 5: seg(L, T); seg(B, R); break;
                        case 6: case 9: seg(T, B); break;
                        case 7: case 8: seg(L, T); break;
                        case 10: seg(T, R); seg(L, B); break;
                    }
                }
            }
            ctx.strokeStyle = li === 0 ? strong : soft;
            ctx.lineWidth = li === 0 ? 1.2 : 0.8;
            ctx.stroke();
        });
    }

    let frame;
    const redraw = () => { cancelAnimationFrame(frame); frame = requestAnimationFrame(draw); };
    window.addEventListener('resize', redraw);
    new MutationObserver(redraw).observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    matchMedia('(prefers-color-scheme: dark)').addEventListener('change', redraw);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(redraw);
    draw();
}

const chart = document.getElementById('chart');
if (chart) contourChart(chart);

/* The menu of a narrow window (P73). It opens by itself; this closes it when somebody is done with it: after a link, some of
   which lead to another part of the same page, with Escape, and when they go on elsewhere. */
document.querySelectorAll('[data-menu]').forEach((menu) => {
    const close = () => { menu.open = false; };

    menu.addEventListener('click', (event) => { if (event.target.closest('a')) close(); });
    menu.addEventListener('focusout', (event) => { if (event.relatedTarget && !menu.contains(event.relatedTarget)) close(); });
    menu.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !menu.open) return;
        close();
        menu.querySelector('summary').focus();
    });
    document.addEventListener('pointerdown', (event) => { if (!menu.contains(event.target)) close(); });
});

/* The free tools (P70): a look-up can take some seconds, so its button says that it is under way. */
document.querySelectorAll('[data-lookup]').forEach((form) => {
    const button = form.querySelector('button[type="submit"]');
    form.addEventListener('submit', () => button.setAttribute('aria-busy', 'true'));
    // Back from the next page, the browser shows this one as it was.
    window.addEventListener('pageshow', () => button.removeAttribute('aria-busy'));
});

/* A field to copy from (P71). Without this script, or where the browser lends us no clipboard, the button isn't there. */
document.querySelectorAll('[data-copy]').forEach((button) => {
    const field = document.getElementById(button.dataset.copy);
    if (!field || !navigator.clipboard) return;

    const label = button.textContent;
    button.hidden = false;
    button.addEventListener('click', async () => {
        field.select();
        await navigator.clipboard.writeText(field.value);
        button.textContent = button.dataset.copied;
        setTimeout(() => { button.textContent = label; }, 2500);
    });
});

/* Lists of domains to tick (P66): one box ticks all of the page. Without this script the box isn't there. */
document.querySelectorAll('[data-choose]').forEach((form) => {
    const all = form.querySelector('[data-choose-all]');
    const boxes = [...form.querySelectorAll('input[name="domains[]"]')];
    if (!all || boxes.length === 0) return;

    const show = () => {
        const ticked = boxes.filter((box) => box.checked).length;
        all.checked = ticked === boxes.length;
        all.indeterminate = ticked > 0 && ticked < boxes.length;
    };

    all.hidden = false;
    all.addEventListener('change', () => boxes.forEach((box) => { box.checked = all.checked; }));
    boxes.forEach((box) => box.addEventListener('change', show));
    show();
});
