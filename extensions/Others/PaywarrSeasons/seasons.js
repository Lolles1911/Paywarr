/*
 * Paywarr Seasons: a light canvas of seasonal effects over the page.
 * Settings come from window.PaywarrSeasons (written by PaywarrSeasons.php):
 *   effect   winter | christmas | newyear | valentine | easter | spring | summer | autumn | halloween
 *   amount   calm | normal | lots
 *   pile     true = snow, leaves, petals, eggs and confetti settle at the bottom of the screen
 *   sweeper  true = now and then a waffle walks by with a broom and sweeps the pile away
 *   toggle   true = a small button lets visitors turn it off (remembered in this browser)
 *   labels   { off, on } for that button
 *   preview  true = the admin's preview: shows even when this browser turned it off or asks for less motion
 * Every particle has a depth: near ones are bigger and faster, and when the
 * page scrolls they move with it (the near ones more), so the effect sits in
 * the page instead of on the glass.
 * Loaded as its own file (kept by the browser). With Livewire's
 * wire:navigate it re-attaches what the new page dropped, and stops on a
 * page without the effect (no [data-paywarr-seasons] marker).
 * Visitors who ask their device for less motion see nothing.
 */
(() => {
    const cfg = window.PaywarrSeasons || {};
    const S = (window.__paywarrSeasons = window.__paywarrSeasons || {});
    S.cfg = cfg;
    if (S.ensure) {
        S.ensure();
        return;
    }

    const KEY = 'paywarr-seasons-off';
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)');
    const isOff = () => {
        try {
            return localStorage.getItem(KEY) === '1';
        } catch (e) {
            return false;
        }
    };
    const setOff = (value) => {
        try {
            value ? localStorage.setItem(KEY, '1') : localStorage.removeItem(KEY);
        } catch (e) {
            // Private window: it works for this page only.
        }
    };

    const rnd = (a, b) => a + Math.random() * (b - a);
    const pick = (list) => list[Math.floor(Math.random() * list.length)];
    const ICON = { winter: '❄️', christmas: '🎄', newyear: '🎆', valentine: '💖', easter: '🐣', spring: '🌸', summer: '🦋', autumn: '🍂', halloween: '🎃' };
    const CONFETTI = ['#ff5d8f', '#ffd166', '#06d6a0', '#4cc9f0', '#b388ff', '#ff9f1c'];
    const PILES = ['winter', 'christmas', 'autumn', 'spring', 'easter', 'halloween', 'newyear'];
    const MAX_RESTING = 70;
    const BIN = 6; // width of one column of the snowdrift, in px

    let canvas = null;
    let ctx = null;
    let button = null;
    let W = 0;
    let H = 0;
    let dpr = 1;
    let parts = [];
    let sparks = [];
    let resting = [];
    let debris = [];
    let drift = [];
    let waffle = null;
    let nextSweep = 0;
    let raf = 0;
    let last = 0;
    let nextBurst = 0;
    let scrollY = window.scrollY;
    const sprites = new Map();

    /* ---- drawing helpers -------------------------------------------- */

    // Emoji are drawn once per size into a small canvas and reused.
    function sprite(char, size) {
        const key = char + size;
        let c = sprites.get(key);
        if (!c) {
            c = document.createElement('canvas');
            const px = Math.ceil(size * 1.7 * dpr);
            c.width = c.height = px;
            const g = c.getContext('2d');
            g.scale(dpr, dpr);
            g.font = size + 'px "Apple Color Emoji","Segoe UI Emoji","Noto Color Emoji",sans-serif';
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            g.fillText(char, size * 0.85, size * 0.9);
            sprites.set(key, c);
        }
        return c;
    }

    function glyphAt(char, size, x, y, rot, alpha) {
        const img = sprite(char, size);
        const s = img.width / dpr;
        ctx.save();
        ctx.globalAlpha = alpha;
        ctx.translate(x, y);
        ctx.rotate(rot);
        ctx.drawImage(img, -s / 2, -s / 2, s, s);
        ctx.restore();
    }

    /* ---- particles ---------------------------------------------------- */

    // mode: fall (down, swaying), rise (up), fly (sideways, flapping), wander (drifts about).
    // z: depth, 0.35 (far: small, slow, faint) to 1 (near).
    function base(mode, extra) {
        const z = rnd(0.35, 1);
        const p = {
            mode,
            z,
            x: rnd(0, W),
            y: mode === 'rise' ? rnd(H * 0.3, H + 40) : rnd(-H, H),
            vx: 0,
            vy: 0,
            rot: rnd(0, Math.PI * 2),
            vr: 0,
            phase: rnd(0, Math.PI * 2),
            sway: rnd(0.3, 1.2),
            alpha: 1,
            ...extra,
        };
        p.vx *= 0.45 + 0.55 * z;
        p.vy *= 0.45 + 0.55 * z;
        p.alpha *= 0.55 + 0.45 * z;
        if (p.size) p.size = Math.max(8, Math.round(p.size * (0.55 + 0.45 * z)));
        if (p.r) p.r *= 0.55 + 0.45 * z;
        return p;
    }

    function snow() {
        const r = rnd(1.4, 4);
        return base('fall', { kind: 'dot', r, vy: r * 0.32 + rnd(0.1, 0.4), alpha: rnd(0.55, 0.95), color: '#ffffff', settles: true });
    }

    function glyph(mode, char, size, extra) {
        return base(mode, { kind: 'glyph', char, size: Math.round(size), ...extra });
    }

    const MAKERS = {
        winter: () => snow(),
        christmas: () => (Math.random() < 0.14
            ? glyph('fall', pick(['⭐', '✨']), rnd(12, 18), { vy: rnd(0.3, 0.7), vr: rnd(-0.01, 0.01) })
            : snow()),
        autumn: () => glyph('fall', pick(['🍂', '🍁', '🍁', '🍃']), rnd(16, 28), { vy: rnd(0.5, 1.2), vr: rnd(-0.03, 0.03), sway: rnd(0.8, 2), settles: true }),
        spring: () => glyph('fall', '🌸', rnd(12, 22), { vy: rnd(0.4, 0.9), vr: rnd(-0.03, 0.03), sway: rnd(0.8, 1.8), settles: true }),
        easter: () => glyph('fall', pick(['🥚', '🥚', '🐣', '🌷']), rnd(16, 26), { vy: rnd(0.5, 1), vr: rnd(-0.02, 0.02), settles: true }),
        valentine: () => glyph('rise', pick(['💖', '💕', '❤️', '💗']), rnd(14, 26), { vy: rnd(0.35, 0.8), alpha: rnd(0.7, 1) }),
        summer: () => glyph('wander', pick(['🦋', '🦋', '🌼']), rnd(16, 26), { vx: rnd(-0.6, 0.6), vy: rnd(-0.4, 0.4) }),
        halloween: () => {
            const roll = Math.random();
            if (roll < 0.45) {
                const dir = Math.random() < 0.5 ? -1 : 1;
                return glyph('fly', '🦇', rnd(16, 28), { vx: dir * rnd(0.9, 2), x: dir > 0 ? rnd(-W, 0) : rnd(W, W * 2), y: rnd(0, H * 0.7) });
            }
            if (roll < 0.75) return glyph('rise', '👻', rnd(18, 30), { vy: rnd(0.25, 0.6), alpha: rnd(0.5, 0.85) });
            return glyph('fall', '🎃', rnd(18, 28), { vy: rnd(0.4, 0.9), vr: rnd(-0.015, 0.015), settles: true });
        },
        newyear: () => base('fall', { kind: 'confetti', w: rnd(5, 9), h: rnd(3, 5), vy: rnd(0.8, 1.8), vr: rnd(-0.12, 0.12), sway: rnd(0.5, 1.5), color: pick(CONFETTI), settles: true }),
    };

    const piling = () => S.cfg.pile !== false && PILES.includes(S.cfg.effect);

    function burst(x = rnd(W * 0.15, W * 0.85), y = rnd(H * 0.12, H * 0.45)) {
        const hue = rnd(0, 360);
        for (let i = 0; i < 64; i++) {
            const a = (Math.PI * 2 * i) / 64;
            const v = rnd(1.6, 3.8);
            sparks.push({ x, y, vx: Math.cos(a) * v, vy: Math.sin(a) * v, life: rnd(70, 110), age: 0, color: 'hsl(' + (hue + rnd(-25, 25)) + ' 95% 65%)' });
        }
    }

    function count() {
        const per = { calm: 16, normal: 32, lots: 64 }[S.cfg.amount] || 32;
        return Math.round(per * Math.min(1.3, Math.max(0.45, W / 1280)));
    }

    function reset() {
        const make = MAKERS[S.cfg.effect];
        parts = make ? Array.from({ length: count() }, make) : [];
        sparks = [];
        resting = [];
        debris = [];
        drift = new Array(Math.ceil(W / BIN) + 1).fill(0);
        waffle = null;
        rockets = [];
        nextSweep = 0;
    }

    /* ---- the pile at the bottom --------------------------------------- */

    const groundAt = (x) => drift[Math.max(0, Math.min(drift.length - 1, Math.round(x / BIN)))] || 0;

    // A falling particle reached the ground: it becomes part of the pile, and a new one starts at the top.
    function land(p) {
        if (p.kind === 'dot') {
            const i = Math.max(0, Math.min(drift.length - 1, Math.round(p.x / BIN)));
            const add = p.r * 0.9;
            for (let k = -3; k <= 3; k++) {
                const j = i + k;
                if (j >= 0 && j < drift.length) drift[j] = Math.min(34, drift[j] + add * (1 - Math.abs(k) / 4));
            }
        } else {
            resting.push({
                kind: p.kind, char: p.char, size: p.size, w: p.w, h: p.h, color: p.color, x: p.x,
                y: H - groundAt(p.x) - (p.kind === 'confetti' ? 2 : p.size * 0.3) - rnd(0, 4),
                rot: p.kind === 'confetti' ? rnd(0, Math.PI) : rnd(-0.7, 0.7), alpha: 1,
            });
            if (resting.length > MAX_RESTING) resting.shift();
        }
    }

    function drawPile() {
        if (drift.some((h) => h > 0.5)) {
            const grad = ctx.createLinearGradient(0, H - 40, 0, H);
            grad.addColorStop(0, 'rgba(255,255,255,0.95)');
            grad.addColorStop(1, 'rgba(225,232,255,0.85)');
            ctx.globalAlpha = 1;
            ctx.fillStyle = grad;
            ctx.beginPath();
            ctx.moveTo(0, H);
            for (let i = 0; i < drift.length; i++) ctx.lineTo(i * BIN, H - drift[i]);
            ctx.lineTo(W, H);
            ctx.closePath();
            ctx.fill();
        }
        for (const r of resting) {
            if (r.kind === 'confetti') {
                ctx.save();
                ctx.globalAlpha = r.alpha;
                ctx.translate(r.x, r.y);
                ctx.rotate(r.rot);
                ctx.fillStyle = r.color;
                ctx.fillRect(-r.w / 2, -r.h / 2, r.w, r.h);
                ctx.restore();
            } else {
                glyphAt(r.char, r.size, r.x, r.y, r.rot, r.alpha);
            }
        }
    }

    // Roughly: how many things lie there, with a drift 10 px deep counting as 30.
    const pileSize = () => resting.length + (drift.reduce((a, h) => a + h, 0) / (drift.length || 1)) * 3;

    /* ---- the waffle with the broom ------------------------------------- */

    // What the waffle wears and carries in each season.
    const OUTFITS = {
        winter: { hat: 'beanie', hatColor: '#4a7bd1', scarf: '#4a7bd1', mittens: '#4a7bd1' },
        christmas: { hat: 'santa', scarf: '#2e8b57', mittens: '#e23b4e' },
        newyear: { hat: 'party', goggles: true, rocket: true },
        easter: { hat: 'bunny' },
        spring: { hat: 'flower' },
        autumn: { hat: 'beanie', hatColor: '#d9822b', scarf: '#b5452a', tool: 'rake' },
        halloween: { hat: 'witch', cape: true },
    };

    function startSweep(t) {
        const dir = Math.random() < 0.5 ? 1 : -1;
        waffle = { dir, x: dir > 0 ? -70 : W + 70, phase: 0, pause: 0, fired: false, outfit: OUTFITS[S.cfg.effect] || {} };
        nextSweep = t + 25000;
    }

    // New Year: a rocket goes up from the waffle's feet and bursts.
    let rockets = [];

    function sweep(dt) {
        const w = waffle;
        if (w.outfit.rocket && !w.fired && Math.abs(w.x - W / 2) < 12) {
            w.fired = true;
            w.pause = 90;
        }
        if (w.pause > 0) {
            w.pause -= dt;
            w.phase += 0.04 * dt; // stands still, breathing
            if (w.pause < 45 && !w.lit) {
                w.lit = true;
                rockets.push({ x: w.x + w.dir * 26, y: H - 10, vy: -rnd(7.5, 9), vx: rnd(-0.6, 0.6) });
            }
            return;
        }
        w.phase += 0.18 * dt;
        w.x += w.dir * 1.7 * dt;
        // The broom is in front of the waffle, on the ground.
        const broom = w.x + w.dir * 66;
        const from = Math.min(broom, broom - w.dir * 30);
        const to = Math.max(broom, broom - w.dir * 30);
        for (let i = Math.max(0, Math.floor(from / BIN)); i <= Math.min(drift.length - 1, Math.ceil(to / BIN)); i++) {
            if (drift[i] > 0) {
                if (Math.random() < 0.6) debris.push({ kind: 'dot', x: i * BIN, y: H - drift[i], vx: w.dir * rnd(1.5, 4), vy: -rnd(1, 3.5), r: rnd(1.2, 2.6), color: '#ffffff', age: 0, life: rnd(30, 55) });
                drift[i] = Math.max(0, drift[i] - 3 * dt);
            }
        }
        resting = resting.filter((r) => {
            if (r.x < from || r.x > to) return true;
            debris.push({ ...r, vx: w.dir * rnd(2, 4.5), vy: -rnd(1.5, 4), vr: rnd(-0.2, 0.2), age: 0, life: rnd(40, 70) });
            return false;
        });
        if ((w.dir > 0 && w.x > W + 80) || (w.dir < 0 && w.x < -80)) waffle = null;
    }

    function flyRockets(dt) {
        rockets = rockets.filter((r) => {
            r.vy += 0.12 * dt;
            r.x += r.vx * dt;
            r.y += r.vy * dt;
            // A trail of sparks behind it.
            sparks.push({ x: r.x + rnd(-1.5, 1.5), y: r.y + 6, vx: rnd(-0.4, 0.4), vy: rnd(0.5, 1.5), life: rnd(14, 24), age: 0, color: 'hsl(' + rnd(30, 50) + ' 100% 65%)' });
            ctx.globalAlpha = 1;
            ctx.save();
            ctx.translate(r.x, r.y);
            ctx.rotate(Math.atan2(r.vy, r.vx) + Math.PI / 2);
            ctx.fillStyle = '#e23b4e';
            ctx.fillRect(-3, -9, 6, 14);
            ctx.fillStyle = '#ffd166';
            ctx.beginPath();
            ctx.moveTo(-3, -9);
            ctx.lineTo(0, -15);
            ctx.lineTo(3, -9);
            ctx.closePath();
            ctx.fill();
            ctx.restore();
            if (r.vy > -1.2) {
                burst(r.x, r.y);
                return false;
            }
            return true;
        });
    }

    function drawDebris(dt) {
        debris = debris.filter((d) => d.age < d.life);
        for (const d of debris) {
            d.age += dt;
            d.vy += 0.15 * dt;
            d.x += d.vx * dt;
            d.y += d.vy * dt;
            d.rot = (d.rot || 0) + (d.vr || 0) * dt;
            const a = Math.max(0, 1 - d.age / d.life);
            if (d.kind === 'dot') {
                ctx.globalAlpha = a;
                ctx.fillStyle = d.color;
                ctx.beginPath();
                ctx.arc(d.x, d.y, d.r, 0, Math.PI * 2);
                ctx.fill();
            } else if (d.kind === 'confetti') {
                ctx.save();
                ctx.globalAlpha = a;
                ctx.translate(d.x, d.y);
                ctx.rotate(d.rot);
                ctx.fillStyle = d.color;
                ctx.fillRect(-d.w / 2, -d.h / 2, d.w, d.h);
                ctx.restore();
            } else {
                glyphAt(d.char, d.size, d.x, d.y, d.rot, a);
            }
        }
    }

    function roundRect(x, y, w, h, r) {
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.arcTo(x + w, y, x + w, y + h, r);
        ctx.arcTo(x + w, y + h, x, y + h, r);
        ctx.arcTo(x, y + h, x, y, r);
        ctx.arcTo(x, y, x + w, y, r);
        ctx.closePath();
    }

    function circle(x, y, r) {
        ctx.beginPath();
        ctx.arc(x, y, r, 0, Math.PI * 2);
        ctx.fill();
    }

    // The broom (or, in autumn, a rake), from the hand at (0, 0) down to the ground.
    function drawTool(tool) {
        ctx.strokeStyle = '#a0682b';
        ctx.lineWidth = 3.5;
        ctx.beginPath();
        ctx.moveTo(0, 0);
        ctx.lineTo(0, tool === 'rake' ? 46 : 40);
        ctx.stroke();
        if (tool === 'rake') {
            ctx.strokeStyle = '#7d8a96';
            ctx.lineWidth = 3;
            ctx.beginPath();
            ctx.moveTo(-12, 46);
            ctx.lineTo(12, 46);
            ctx.stroke();
            ctx.lineWidth = 2;
            for (let i = -12; i <= 12; i += 4) {
                ctx.beginPath();
                ctx.moveTo(i, 46);
                ctx.lineTo(i, 53);
                ctx.stroke();
            }
            return;
        }
        ctx.fillStyle = '#d9a441';
        ctx.beginPath();
        ctx.moveTo(-8, 38);
        ctx.lineTo(8, 38);
        ctx.lineTo(12, 52);
        ctx.lineTo(-12, 52);
        ctx.closePath();
        ctx.fill();
        ctx.strokeStyle = '#b07d27';
        ctx.lineWidth = 1.2;
        for (let i = -8; i <= 8; i += 4) {
            ctx.beginPath();
            ctx.moveTo(i * 0.7, 41);
            ctx.lineTo(i, 52);
            ctx.stroke();
        }
    }

    function drawHat(o, s, top) {
        if (o.hat === 'santa') {
            ctx.fillStyle = '#e23b4e';
            ctx.beginPath();
            ctx.moveTo(-s / 2 + 2, top + 3);
            ctx.quadraticCurveTo(0, top - 30, s / 2 + 8, top - 6);
            ctx.lineTo(s / 2 - 2, top + 3);
            ctx.closePath();
            ctx.fill();
            ctx.fillStyle = '#fff';
            roundRect(-s / 2, top - 2, s, 7, 3.5);
            ctx.fill();
            circle(s / 2 + 8, top - 6, 4.5);
        } else if (o.hat === 'witch') {
            ctx.fillStyle = '#3d2463';
            ctx.beginPath();
            ctx.ellipse(0, top + 1, s / 2 + 8, 5, 0, 0, Math.PI * 2);
            ctx.fill();
            ctx.beginPath();
            ctx.moveTo(-14, top);
            ctx.lineTo(4, top - 34);
            ctx.lineTo(16, top);
            ctx.closePath();
            ctx.fill();
            ctx.fillStyle = '#ff9f1c';
            ctx.fillRect(-12, top - 6, 26, 4);
        } else if (o.hat === 'beanie') {
            ctx.fillStyle = o.hatColor;
            ctx.beginPath();
            ctx.moveTo(-s / 2 + 1, top + 6);
            ctx.quadraticCurveTo(-s / 2 + 2, top - 18, 0, top - 18);
            ctx.quadraticCurveTo(s / 2 - 2, top - 18, s / 2 - 1, top + 6);
            ctx.closePath();
            ctx.fill();
            ctx.fillStyle = 'rgba(255,255,255,0.25)';
            for (let i = -18; i <= 18; i += 6) ctx.fillRect(i - 1, top - 12, 2, 16);
            ctx.fillStyle = o.hatColor;
            roundRect(-s / 2 - 1, top + 1, s + 2, 8, 4);
            ctx.fill();
            ctx.fillStyle = '#fff';
            circle(0, top - 20, 5.5);
        } else if (o.hat === 'party') {
            ctx.fillStyle = '#b388ff';
            ctx.beginPath();
            ctx.moveTo(-12, top + 2);
            ctx.lineTo(2, top - 30);
            ctx.lineTo(14, top + 2);
            ctx.closePath();
            ctx.fill();
            ctx.strokeStyle = '#ffd166';
            ctx.lineWidth = 2.5;
            ctx.beginPath();
            ctx.moveTo(-6, top - 10);
            ctx.lineTo(8, top - 6);
            ctx.moveTo(-2, top - 19);
            ctx.lineTo(6, top - 17);
            ctx.stroke();
            ctx.fillStyle = '#ff5d8f';
            circle(2, top - 31, 4);
        } else if (o.hat === 'bunny') {
            for (const [x, tilt] of [[-9, -0.18], [9, 0.22]]) {
                ctx.save();
                ctx.translate(x, top + 2);
                ctx.rotate(tilt);
                ctx.fillStyle = '#f4f1ee';
                ctx.beginPath();
                ctx.ellipse(0, -16, 6, 16, 0, 0, Math.PI * 2);
                ctx.fill();
                ctx.fillStyle = '#ffb3c7';
                ctx.beginPath();
                ctx.ellipse(0, -16, 2.8, 11, 0, 0, Math.PI * 2);
                ctx.fill();
                ctx.restore();
            }
        } else if (o.hat === 'flower') {
            ctx.fillStyle = '#ff8fb8';
            for (let i = 0; i < 5; i++) {
                const a = (i / 5) * Math.PI * 2;
                circle(10 + Math.cos(a) * 6, top - 3 + Math.sin(a) * 6, 4.5);
            }
            ctx.fillStyle = '#ffd166';
            circle(10, top - 3, 3.5);
        }
    }

    // A waffle on little legs, with a broom and the season's outfit. Drawn facing right; mirrored for left.
    function drawWaffle() {
        const w = waffle;
        const o = w.outfit;
        const s = 46;
        const step = w.pause > 0 ? 0 : Math.sin(w.phase);
        const bob = w.pause > 0 ? Math.abs(Math.sin(w.phase)) * 1.5 : Math.abs(step) * 3;
        const feet = H - 4;
        const top = -14 - s - bob;
        ctx.save();
        ctx.globalAlpha = 1;
        ctx.translate(w.x, feet);
        ctx.scale(w.dir, 1);
        ctx.lineCap = 'round';
        ctx.lineJoin = 'round';

        // A cape behind the body.
        if (o.cape) {
            ctx.fillStyle = '#3d2463';
            ctx.beginPath();
            ctx.moveTo(-s / 2 + 4, top + 10);
            ctx.lineTo(-s / 2 - 10 - Math.abs(step) * 4, -6);
            ctx.lineTo(-4, -10);
            ctx.closePath();
            ctx.fill();
        }

        // A soft shadow on the ground.
        const shadow = ctx.createRadialGradient(0, 0, 2, 0, 0, 30);
        shadow.addColorStop(0, 'rgba(0,0,0,0.38)');
        shadow.addColorStop(1, 'rgba(0,0,0,0)');
        ctx.fillStyle = shadow;
        ctx.beginPath();
        ctx.ellipse(4, 0, 32, 6, 0, 0, Math.PI * 2);
        ctx.fill();

        // Legs, with little shoes.
        ctx.strokeStyle = '#5a2a0a';
        ctx.lineWidth = 5;
        ctx.beginPath();
        ctx.moveTo(-9, -14);
        ctx.lineTo(-9 + step * 6, -2);
        ctx.moveTo(9, -14);
        ctx.lineTo(9 - step * 6, -2);
        ctx.stroke();
        ctx.fillStyle = '#2b2033';
        for (const fx of [-9 + step * 6, 9 - step * 6]) {
            ctx.beginPath();
            ctx.ellipse(fx + 2.5, -1.5, 5.5, 3.2, 0, 0, Math.PI * 2);
            ctx.fill();
        }

        // The broom or rake, swishing while it walks.
        const swish = w.pause > 0 ? 0 : Math.sin(w.phase * 2) * 0.12;
        ctx.save();
        ctx.translate(30, -34 - bob);
        ctx.rotate(-0.95 + swish);
        drawTool(o.tool);
        ctx.restore();

        // Body: a golden waffle with some thickness, a little squash and stretch as it walks.
        const squash = w.pause > 0 ? 0 : Math.sin(w.phase * 2) * 0.035;
        ctx.save();
        ctx.translate(0, top + s);
        ctx.scale(1 + squash, 1 - squash);
        ctx.translate(0, -(top + s));
        // The side of the waffle, seen a little from the front.
        ctx.fillStyle = '#9c4c10';
        roundRect(-s / 2 + 3, top + 5, s, s, 12);
        ctx.fill();
        // The face, lit from the top left.
        const face = ctx.createRadialGradient(-s * 0.3, top + s * 0.2, 4, 0, top + s * 0.5, s * 0.85);
        face.addColorStop(0, '#ffd77e');
        face.addColorStop(0.55, '#f2a73a');
        face.addColorStop(1, '#cf6d1d');
        ctx.fillStyle = face;
        roundRect(-s / 2, top, s, s, 12);
        ctx.fill();
        ctx.strokeStyle = 'rgba(122,58,12,0.9)';
        ctx.lineWidth = 1.5;
        ctx.stroke();
        // The pockets, pressed in: dark at the top left, light at the bottom right.
        for (let r = 0; r < 3; r++) {
            for (let c = 0; c < 3; c++) {
                const px = -s / 2 + 6 + c * 12.2;
                const py = top + 6 + r * 12.2;
                ctx.fillStyle = 'rgba(176,88,20,0.55)';
                roundRect(px, py, 10, 10, 3);
                ctx.fill();
                ctx.fillStyle = 'rgba(110,45,8,0.35)';
                roundRect(px, py, 10, 3.2, 1.6);
                ctx.fill();
                ctx.fillStyle = 'rgba(255,226,160,0.45)';
                roundRect(px + 1, py + 7.6, 9, 2.2, 1.1);
                ctx.fill();
            }
        }
        // A glossy highlight.
        const gloss = ctx.createLinearGradient(0, top, 0, top + s * 0.5);
        gloss.addColorStop(0, 'rgba(255,255,255,0.38)');
        gloss.addColorStop(1, 'rgba(255,255,255,0)');
        ctx.fillStyle = gloss;
        roundRect(-s / 2 + 3, top + 2, s - 6, s * 0.42, 10);
        ctx.fill();
        ctx.restore();

        // A scarf around the "neck", its end flapping behind.
        if (o.scarf) {
            ctx.fillStyle = o.scarf;
            roundRect(-s / 2 - 2, top + s - 13, s + 4, 8, 4);
            ctx.fill();
            ctx.beginPath();
            ctx.moveTo(-s / 2 + 2, top + s - 8);
            ctx.lineTo(-s / 2 - 12, top + s - 2 + Math.sin(w.phase * 2) * 4);
            ctx.lineTo(-s / 2 - 10, top + s + 5 + Math.sin(w.phase * 2) * 4);
            ctx.lineTo(-s / 2 + 6, top + s - 4);
            ctx.closePath();
            ctx.fill();
        }

        // Arm out to the broom, with a mitten.
        ctx.strokeStyle = '#5a2a0a';
        ctx.lineWidth = 4.5;
        ctx.beginPath();
        ctx.moveTo(s / 2 - 1, top + s * 0.6);
        ctx.lineTo(30, -34 - bob);
        ctx.stroke();
        if (o.mittens) {
            ctx.fillStyle = o.mittens;
            circle(30, -34 - bob, 5);
            circle(-s / 2 - 3, top + s * 0.62, 5); // the other hand, at its side
        }

        // Face, looking where it is going: shiny eyes, rosy cheeks, a smile.
        const ey = top + s * 0.42;
        ctx.fillStyle = '#fff';
        for (const ex of [-7, 9]) circle(ex, ey, 5.2);
        ctx.fillStyle = '#2a1405';
        for (const ex of [-5.4, 10.6]) circle(ex, ey + 0.6, 3);
        ctx.fillStyle = '#fff';
        for (const ex of [-4.4, 11.6]) circle(ex, ey - 0.6, 1.1);
        ctx.fillStyle = 'rgba(255,110,130,0.45)';
        for (const ex of [-13, 15]) {
            ctx.beginPath();
            ctx.ellipse(ex, ey + 7, 4, 2.6, 0, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.strokeStyle = '#2a1405';
        ctx.lineWidth = 2.4;
        ctx.beginPath();
        ctx.arc(2, ey + 6, 6, 0.15 * Math.PI, 0.85 * Math.PI);
        ctx.stroke();

        // Safety goggles for the fireworks.
        if (o.goggles) {
            ctx.strokeStyle = '#2b2b2b';
            ctx.lineWidth = 2.5;
            ctx.beginPath();
            ctx.moveTo(-s / 2, ey);
            ctx.lineTo(s / 2, ey);
            ctx.stroke();
            ctx.fillStyle = 'rgba(120,220,255,0.45)';
            ctx.strokeStyle = '#ff9f1c';
            ctx.lineWidth = 2;
            for (const ex of [-7, 9]) {
                roundRect(ex - 7, ey - 6, 14, 12, 5);
                ctx.fill();
                ctx.stroke();
            }
        }

        drawHat(o, s, top);
        ctx.restore();
    }

    /* ---- the loop ------------------------------------------------------ */

    function respawn(p, y) {
        Object.assign(p, MAKERS[S.cfg.effect](), { y });
    }

    function step(p, dt) {
        p.phase += 0.02 * dt;
        p.rot += p.vr * dt;
        if (p.mode === 'fall') {
            p.y += p.vy * dt;
            p.x += Math.sin(p.phase) * p.sway * 0.5 * dt;
            // Only the nearest settle, so the far ones don't land "in front" of the page.
            if (p.settles && p.z > 0.6 && piling() && p.y > H - groundAt(p.x) - 2) {
                land(p);
                respawn(p, rnd(-60, -20));
            } else if (p.y > H + 40) {
                respawn(p, rnd(-60, -20));
            } else if (p.y < -H * 0.6) {
                p.y += H * 1.5; // scrolled far above: comes back from below
            }
        } else if (p.mode === 'rise') {
            p.y -= p.vy * dt;
            p.x += Math.sin(p.phase) * p.sway * 0.4 * dt;
            if (p.y < -40) respawn(p, H + 30);
            else if (p.y > H + H * 0.6) p.y -= H * 1.5;
        } else if (p.mode === 'fly') {
            p.x += p.vx * dt;
            p.y += Math.sin(p.phase * 3) * 0.8 * dt;
            if ((p.vx > 0 && p.x > W + 60) || (p.vx < 0 && p.x < -60) || p.y < -80 || p.y > H + 80) respawn(p, rnd(0, H * 0.7));
        } else {
            p.vx += rnd(-0.03, 0.03) * dt;
            p.vy += rnd(-0.03, 0.03) * dt;
            p.vx = Math.max(-0.8, Math.min(0.8, p.vx));
            p.vy = Math.max(-0.6, Math.min(0.6, p.vy));
            p.x += p.vx * dt;
            p.y += p.vy * dt;
            if (p.x < -40) p.x = W + 30;
            if (p.x > W + 40) p.x = -30;
            if (p.y < -40) p.y = H + 30;
            if (p.y > H + 40) p.y = -30;
        }
    }

    function draw(p) {
        ctx.globalAlpha = p.alpha;
        if (p.kind === 'dot') {
            ctx.fillStyle = p.color;
            ctx.beginPath();
            ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2);
            ctx.fill();
            return;
        }
        ctx.save();
        ctx.translate(p.x, p.y);
        if (p.kind === 'confetti') {
            ctx.rotate(p.rot);
            ctx.scale(1, Math.cos(p.phase * 3));
            ctx.fillStyle = p.color;
            ctx.fillRect(-p.w / 2, -p.h / 2, p.w, p.h);
        } else {
            ctx.rotate(p.mode === 'fly' || p.mode === 'wander' ? Math.sin(p.phase * 2) * 0.25 : p.rot);
            if (p.mode === 'wander') ctx.scale(Math.abs(Math.sin(p.phase * 4)) * 0.4 + 0.6, 1);
            const img = sprite(p.char, p.size);
            const s = img.width / dpr;
            ctx.drawImage(img, -s / 2, -s / 2, s, s);
        }
        ctx.restore();
    }

    function frame(t) {
        raf = requestAnimationFrame(frame);
        const dt = last ? Math.min(3, (t - last) / 16.7) : 1;
        last = t;

        // Scrolling moves the particles with the page, the near ones more (parallax).
        const sy = window.scrollY;
        const scrolled = sy - scrollY;
        scrollY = sy;
        if (scrolled) {
            for (const p of parts) p.y -= scrolled * (0.25 + 0.75 * p.z);
            for (const s of sparks) s.y -= scrolled * 0.6;
        }

        ctx.clearRect(0, 0, W, H);
        for (const p of parts) {
            step(p, dt);
            draw(p);
        }
        if (S.cfg.effect === 'newyear') {
            flyRockets(dt);
            if (t > nextBurst) {
                burst();
                nextBurst = t + rnd(1200, 2800);
            }
            sparks = sparks.filter((s) => s.age < s.life);
            for (const s of sparks) {
                s.age += dt;
                s.vy += 0.035 * dt;
                s.vx *= 0.985;
                s.x += s.vx * dt;
                s.y += s.vy * dt;
                ctx.globalAlpha = Math.max(0, 1 - s.age / s.life);
                ctx.fillStyle = s.color;
                ctx.beginPath();
                ctx.arc(s.x, s.y, 2.4, 0, Math.PI * 2);
                ctx.fill();
            }
        }
        if (piling()) {
            drawPile();
            if (S.cfg.sweeper !== false) {
                if (!waffle && t > nextSweep && pileSize() > 20) startSweep(t);
                if (waffle) {
                    sweep(dt);
                    if (waffle) drawWaffle();
                }
            }
            drawDebris(dt);
        }
        ctx.globalAlpha = 1;
    }

    /* ---- page plumbing ------------------------------------------------ */

    function resize() {
        dpr = Math.min(2, window.devicePixelRatio || 1);
        W = window.innerWidth;
        H = window.innerHeight;
        canvas.width = Math.round(W * dpr);
        canvas.height = Math.round(H * dpr);
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        sprites.clear();
    }

    function start() {
        if (raf || !canvas || !canvas.isConnected || (!S.cfg.preview && (reduce.matches || isOff())) || !MAKERS[S.cfg.effect]) return;
        reset();
        last = 0;
        scrollY = window.scrollY;
        raf = requestAnimationFrame(frame);
    }

    function stop() {
        cancelAnimationFrame(raf);
        raf = 0;
        if (ctx) ctx.clearRect(0, 0, W, H);
    }

    function paintButton() {
        if (!button) return;
        const off = isOff();
        button.textContent = ICON[S.cfg.effect] || '✨';
        button.style.opacity = off ? '0.5' : '1';
        button.setAttribute('aria-pressed', off ? 'false' : 'true');
        button.title = (off ? S.cfg.labels?.on : S.cfg.labels?.off) || '';
        button.setAttribute('aria-label', button.title);
    }

    S.ensure = () => {
        if (!document.querySelector('[data-paywarr-seasons]')) {
            // This page has no effect (another page, or turned off): nothing runs.
            stop();
            canvas?.remove();
            button?.remove();
            return;
        }
        S.cfg = window.PaywarrSeasons || S.cfg;
        if (!canvas || !canvas.isConnected) {
            canvas = document.createElement('canvas');
            canvas.setAttribute('aria-hidden', 'true');
            canvas.style.cssText = 'position:fixed;inset:0;width:100vw;height:100vh;pointer-events:none;z-index:30';
            document.body.appendChild(canvas);
            ctx = canvas.getContext('2d');
            resize();
        }
        if (S.cfg.toggle && !reduce.matches && (!button || !button.isConnected)) {
            button = document.createElement('button');
            button.type = 'button';
            button.className = 'paywarr-seasons-toggle';
            button.style.cssText = 'position:fixed;left:16px;bottom:16px;z-index:31;width:40px;height:40px;border-radius:9999px;border:1px solid rgba(255,255,255,.18);background:rgba(15,12,30,.6);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);font-size:20px;line-height:1;cursor:pointer;display:flex;align-items:center;justify-content:center;box-shadow:0 6px 18px rgba(0,0,0,.3)';
            button.addEventListener('click', () => {
                const off = !isOff();
                setOff(off);
                off ? stop() : start();
                paintButton();
            });
            document.body.appendChild(button);
        }
        paintButton();
        // A new page can bring another effect (the admin changed it, or the date did).
        if (raf && S.effect !== S.cfg.effect) reset();
        S.effect = S.cfg.effect;
        start();
    };

    window.addEventListener('resize', () => {
        if (!canvas) return;
        resize();
        if (raf) reset();
    });
    reduce.addEventListener?.('change', () => {
        if (reduce.matches && !S.cfg.preview) {
            stop();
            button?.remove();
        } else {
            S.ensure();
        }
    });
    document.addEventListener('livewire:navigated', () => S.ensure());
    S.ensure();
})();
