const maximumSnowHeight = 200;

export function normalizeSnowIntensity(value) {
    const intensity = Number(value);
    return Number.isFinite(intensity) ? Math.min(200, Math.max(10, Math.round(intensity / 10) * 10)) : 100;
}

export function isSnowSeason(date = new Date()) {
    return [11, 0, 1].includes(date.getMonth());
}

export function initializeSeasonalSnow() {
    if (!isSnowSeason() || document.querySelector('[data-seasonal-snow]')) {
        return;
    }

    const canvas = document.createElement('canvas');
    const context = canvas.getContext('2d');
    if (!context) {
        return;
    }

    const userKey = document.querySelector('meta[name="seasonal-snow-user"]')?.content || 'guest';
    const preferenceKey = `forsageprint-seasonal-snow:${userKey}:enabled`;
    const intensityKey = `forsageprint-seasonal-snow:${userKey}:intensity`;
    const accumulationKey = `forsageprint-seasonal-snow:${userKey}:accumulation`;
    const controls = document.createElement('div');
    const button = document.createElement('button');
    const panel = document.createElement('div');
    const accumulationButton = document.createElement('button');
    const intensityLabel = document.createElement('label');
    const intensityHeading = document.createElement('span');
    const intensityText = document.createElement('span');
    const intensityOutput = document.createElement('output');
    const intensityInput = document.createElement('input');
    const motionHint = document.createElement('p');
    const motionPreference = window.matchMedia('(prefers-reduced-motion: reduce)');
    let enabled = true;
    let intensity = 100;
    let accumulationEnabled = true;
    let panelTimer = null;
    let printing = false;
    let width = 0;
    let height = 0;
    let snow = [];
    let flakes = [];
    let fragments = [];
    let frame = null;
    let lastFrame = 0;
    let lastScatter = 0;

    try {
        const savedEnabled = localStorage.getItem(preferenceKey)
            ?? (userKey === 'guest' ? localStorage.getItem('forsageprint-seasonal-snow-enabled') : null);
        enabled = savedEnabled !== 'false';
        const savedIntensity = localStorage.getItem(intensityKey);
        intensity = savedIntensity === null ? 100 : normalizeSnowIntensity(savedIntensity);
        accumulationEnabled = localStorage.getItem(accumulationKey) !== 'false';
    } catch {
        enabled = true;
    }

    canvas.className = 'seasonal-snow';
    canvas.dataset.seasonalSnow = '';
    canvas.setAttribute('aria-hidden', 'true');
    button.type = 'button';
    button.className = 'seasonal-snow-toggle';
    button.textContent = '❄';
    button.setAttribute('aria-controls', 'seasonal-snow-settings');
    button.setAttribute('aria-expanded', 'false');
    controls.className = 'seasonal-snow-controls';
    panel.id = 'seasonal-snow-settings';
    panel.className = 'seasonal-snow-settings';
    panel.hidden = true;
    panel.setAttribute('role', 'group');
    panel.setAttribute('aria-label', 'Налаштування снігопаду');
    accumulationButton.type = 'button';
    accumulationButton.className = 'seasonal-snow-accumulation';
    accumulationButton.textContent = 'Накопичення';
    intensityLabel.className = 'seasonal-snow-intensity';
    intensityHeading.className = 'seasonal-snow-intensity-heading';
    intensityText.textContent = 'Інтенсивність';
    intensityHeading.append(intensityText, intensityOutput);
    intensityInput.type = 'range';
    intensityInput.min = '10';
    intensityInput.max = '200';
    intensityInput.step = '10';
    intensityInput.setAttribute('aria-label', 'Інтенсивність снігопаду');
    intensityLabel.append(intensityHeading, intensityInput);
    motionHint.className = 'seasonal-snow-motion-hint';
    motionHint.textContent = 'Анімацію вимкнено налаштуванням зменшення руху на пристрої.';
    panel.append(accumulationButton, intensityLabel, motionHint);
    controls.append(button, panel);
    document.body.append(canvas, controls);

    const isActive = () => enabled && isSnowSeason() && !motionPreference.matches && !printing;
    const snowAt = position => snow[Math.min(snow.length - 1, Math.max(0, Math.round(position / 8)))] || 0;
    const createFlake = (throughout = false) => ({
        x: Math.random() * width,
        y: throughout ? Math.random() * height : -12,
        radius: 1 + Math.random() * 2.3,
        speed: 18 + Math.random() * 30,
        phase: Math.random() * Math.PI * 2,
        opacity: 0.35 + Math.random() * 0.5,
        crystal: Math.random() < 0.22,
    });

    function updateFlakeCount() {
        const baseCount = Math.min(100, Math.max(24, Math.round(width / 16)));
        const count = Math.min(160, Math.max(6, Math.round(baseCount * intensity / 100))) * 5;
        if (flakes.length > count) flakes.length = count;
        while (flakes.length < count) flakes.push(createFlake(true));
    }

    function setPanelOpen(open) {
        window.clearTimeout(panelTimer);
        panel.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
    }

    function storePreference(key, value) {
        try {
            localStorage.setItem(key, String(value));
        } catch {
            return;
        }
    }

    function clearAccumulation() {
        snow.fill(0);
        fragments = [];
        context.clearRect(0, Math.max(0, height - maximumSnowHeight - 2), width, maximumSnowHeight + 2);
    }

    function resize() {
        const previousWidth = width;
        const previousSnow = snow;
        width = document.documentElement.clientWidth;
        height = window.innerHeight;
        const scale = Math.min(window.devicePixelRatio || 1, 1.5);
        canvas.width = Math.round(width * scale);
        canvas.height = Math.round(height * scale);
        context.setTransform(scale, 0, 0, scale, 0, 0);
        snow = Array.from({length: Math.ceil(width / 8) + 1}, (_, index) => {
            const previousIndex = Math.round(index * 8 / Math.max(1, width) * previousWidth / 8);
            return Math.min(maximumSnowHeight, previousSnow[previousIndex] || 0);
        });
        flakes = [];
        updateFlakeCount();
        fragments = [];
    }

    function deposit(position, radius) {
        if (!accumulationEnabled) return;
        const center = Math.round(position / 8);
        for (let offset = -3; offset <= 3; offset++) {
            const index = center + offset;
            if (index >= 0 && index < snow.length) {
                snow[index] = Math.min(maximumSnowHeight, snow[index] + radius * 0.12 * (1 - Math.abs(offset) / 4));
            }
        }
    }

    function drawFlake(flake) {
        context.globalAlpha = flake.opacity;
        context.beginPath();
        if (flake.crystal) {
            for (let branch = 0; branch < 3; branch++) {
                const angle = branch * Math.PI / 3;
                const horizontal = Math.cos(angle) * flake.radius * 1.7;
                const vertical = Math.sin(angle) * flake.radius * 1.7;
                context.moveTo(flake.x - horizontal, flake.y - vertical);
                context.lineTo(flake.x + horizontal, flake.y + vertical);
            }
            context.stroke();
        } else {
            context.arc(flake.x, flake.y, flake.radius, 0, Math.PI * 2);
            context.fill();
        }
    }

    function animate(timestamp) {
        frame = null;
        if (!isActive() || document.hidden) {
            return;
        }
        if (lastFrame && timestamp - lastFrame < 1000 / 30) {
            frame = window.requestAnimationFrame(animate);
            return;
        }

        const elapsed = lastFrame ? Math.min((timestamp - lastFrame) / 1000, 0.1) : 0;
        lastFrame = timestamp;
        context.clearRect(0, 0, width, height);
        context.fillStyle = '#c5dced';
        context.strokeStyle = '#b8d3e8';
        context.lineWidth = 0.9;

        if (accumulationEnabled) {
            snow = snow.map((depth, index) => {
                const neighbors = ((snow[index - 1] ?? depth) + (snow[index + 1] ?? depth)) / 2;
                return Math.min(maximumSnowHeight, depth + elapsed * 0.035 * intensity / 100 + (neighbors - depth) * elapsed * 0.4);
            });
        }
        for (let index = 0; index < flakes.length; index++) {
            const flake = flakes[index];
            flake.phase += elapsed * 0.7;
            flake.x += (Math.sin(flake.phase) * 8 + 3) * elapsed;
            flake.y += flake.speed * elapsed;
            if (flake.x > width + 10) flake.x = -10;
            if (flake.x < -10) flake.x = width + 10;
            if (flake.y >= height - snowAt(flake.x)) {
                deposit(flake.x, flake.radius);
                flakes[index] = createFlake();
            } else {
                drawFlake(flake);
            }
        }

        if (accumulationEnabled) {
            context.globalAlpha = 0.85;
            context.beginPath();
            context.moveTo(0, height);
            snow.forEach((depth, index) => context.lineTo(index * 8, height - depth));
            context.lineTo(width, height);
            context.closePath();
            const gradient = context.createLinearGradient(0, height - maximumSnowHeight, 0, height);
            gradient.addColorStop(0, '#ffffff');
            gradient.addColorStop(1, '#dcecf8');
            context.fillStyle = gradient;
            context.strokeStyle = '#dbeafe';
            context.fill();
            context.stroke();
        }

        context.fillStyle = '#c5dced';
        fragments = fragments.filter(fragment => fragment.life > 0 && fragment.y < height + 10);
        for (const fragment of fragments) {
            fragment.life -= elapsed;
            fragment.x += fragment.velocityX * elapsed;
            fragment.y += fragment.velocityY * elapsed;
            fragment.velocityY += 130 * elapsed;
            context.globalAlpha = Math.max(0, Math.min(0.9, fragment.life));
            context.beginPath();
            context.arc(fragment.x, fragment.y, fragment.radius, 0, Math.PI * 2);
            context.fill();
        }
        context.globalAlpha = 1;
        frame = window.requestAnimationFrame(animate);
    }

    function scatter(event) {
        if (!isActive() || !accumulationEnabled || document.hidden || controls.contains(event.target) || height - event.clientY > maximumSnowHeight + 16) {
            return;
        }
        const timestamp = performance.now();
        if (timestamp - lastScatter < 60 || height - event.clientY > snowAt(event.clientX) + 12) {
            return;
        }
        lastScatter = timestamp;
        const center = Math.round(event.clientX / 8);
        const remainingDepth = Math.max(0, height - event.clientY);
        for (let offset = -6; offset <= 6; offset++) {
            const index = center + offset;
            if (index < 0 || index >= snow.length || snow[index] < 0.5) continue;
            const removableDepth = Math.max(0, snow[index] - remainingDepth);
            const removed = removableDepth * (1 - Math.abs(offset) / 7);
            snow[index] -= removed;
            if (fragments.length < 140 && removed > 0.5) {
                fragments.push({
                    x: index * 8,
                    y: height - snow[index] - removed / 2,
                    radius: 1 + Math.random() * 2.5,
                    velocityX: offset * 15 + (Math.random() - 0.5) * 70,
                    velocityY: -35 - Math.random() * 85,
                    life: 0.6 + Math.random() * 0.7,
                });
            }
        }
    }

    function refresh() {
        const active = isActive();
        controls.hidden = !isSnowSeason() || printing;
        if (controls.hidden || document.hidden) setPanelOpen(false);
        accumulationButton.setAttribute('aria-pressed', String(accumulationEnabled));
        accumulationButton.title = accumulationEnabled ? 'Вимкнути накопичення снігу' : 'Увімкнути накопичення снігу';
        intensityInput.disabled = motionPreference.matches;
        intensityInput.value = String(intensity);
        intensityInput.setAttribute('aria-valuetext', `${intensity}%`);
        intensityOutput.value = `${intensity}%`;
        motionHint.hidden = !motionPreference.matches;
        button.setAttribute('aria-pressed', String(active));
        const label = active ? 'Вимкнути сніг. Наведіть для налаштувань.' : 'Увімкнути сніг. Наведіть для налаштувань.';
        button.title = label;
        button.setAttribute('aria-label', label);
        canvas.hidden = !active;
        if (frame !== null) {
            window.cancelAnimationFrame(frame);
            frame = null;
        }
        lastFrame = 0;
        if (active && !document.hidden) frame = window.requestAnimationFrame(animate);
    }

    button.addEventListener('click', () => {
        enabled = !enabled;
        storePreference(preferenceKey, enabled);
        if (!enabled) {
            clearAccumulation();
            context.clearRect(0, 0, width, height);
        }
        refresh();
        setPanelOpen(true);
    });
    controls.addEventListener('pointerenter', event => {
        if (event.pointerType === 'mouse') setPanelOpen(true);
    });
    controls.addEventListener('pointerleave', () => {
        panelTimer = window.setTimeout(() => {
            if (!controls.contains(document.activeElement)) setPanelOpen(false);
        }, 200);
    });
    controls.addEventListener('focusin', () => setPanelOpen(true));
    controls.addEventListener('focusout', event => {
        if (!controls.contains(event.relatedTarget)) setPanelOpen(false);
    });
    controls.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            event.stopPropagation();
            button.focus();
            setPanelOpen(false);
        }
    });
    document.addEventListener('pointerdown', event => {
        if (!controls.contains(event.target)) setPanelOpen(false);
    }, {passive: true});
    accumulationButton.addEventListener('click', () => {
        accumulationEnabled = !accumulationEnabled;
        storePreference(accumulationKey, accumulationEnabled);
        if (!accumulationEnabled) clearAccumulation();
        refresh();
    });
    intensityInput.addEventListener('input', () => {
        intensity = normalizeSnowIntensity(intensityInput.value);
        storePreference(intensityKey, intensity);
        updateFlakeCount();
        refresh();
    });
    window.addEventListener('storage', event => {
        if (event.key === preferenceKey || event.key === null) {
            enabled = event.newValue !== 'false';
            refresh();
        }
        if (event.key === intensityKey || event.key === null) {
            intensity = event.newValue === null ? 100 : normalizeSnowIntensity(event.newValue);
            updateFlakeCount();
            refresh();
        }
        if (event.key === accumulationKey || event.key === null) {
            accumulationEnabled = event.newValue !== 'false';
            if (!accumulationEnabled) clearAccumulation();
            refresh();
        }
    });
    window.addEventListener('resize', resize, {passive: true});
    window.addEventListener('pointermove', scatter, {passive: true});
    window.addEventListener('pointerdown', scatter, {passive: true});
    document.addEventListener('visibilitychange', refresh);
    motionPreference.addEventListener('change', refresh);
    window.addEventListener('beforeprint', () => { printing = true; refresh(); });
    window.addEventListener('afterprint', () => { printing = false; refresh(); });
    window.setInterval(refresh, 60000);
    resize();
    refresh();
}

if (typeof window !== 'undefined' && typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeSeasonalSnow, {once: true});
    } else {
        initializeSeasonalSnow();
    }
}
