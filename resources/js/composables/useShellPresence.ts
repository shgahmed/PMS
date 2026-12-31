import { onMounted, onUnmounted } from 'vue';

const SOUND_GAP_MS = 90;

/** Fixed backdrop glow that follows the cursor, plus a light tick on menu hover. */
export function useShellPresence() {
    let audio: AudioContext | null = null;
    let unlocked = false;
    let lastSound = 0;
    let lastTarget: EventTarget | null = null;
    const reduceMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const unlock = () => {
        unlocked = true;
        audio ??= new AudioContext();
        if (audio.state === 'suspended') void audio.resume();
    };

    const tick = () => {
        if (!unlocked) return;
        const now = performance.now();
        if (now - lastSound < SOUND_GAP_MS) return;
        lastSound = now;
        audio ??= new AudioContext();
        const osc = audio.createOscillator();
        const gain = audio.createGain();
        osc.type = 'sine';
        osc.frequency.value = 720;
        gain.gain.value = 0.018;
        osc.connect(gain);
        gain.connect(audio.destination);
        osc.start();
        gain.gain.exponentialRampToValueAtTime(0.0001, audio.currentTime + 0.05);
        osc.stop(audio.currentTime + 0.06);
    };

    const onMove = (event: PointerEvent) => {
        if (reduceMotion()) return;
        const root = document.documentElement;
        root.style.setProperty('--cursor-x', `${event.clientX}px`);
        root.style.setProperty('--cursor-y', `${event.clientY}px`);
    };

    const onOver = (event: PointerEvent) => {
        const target = (event.target as HTMLElement | null)?.closest(
            '[data-sidebar="menu-button"], [data-sidebar="menu-sub-button"], .ep-app-header a, .ep-app-header button',
        );
        if (!target || target === lastTarget) return;
        lastTarget = target;
        tick();
    };

    const onOut = (event: PointerEvent) => {
        const next = event.relatedTarget as Node | null;
        if (lastTarget instanceof Node && next && lastTarget.contains(next)) return;
        lastTarget = null;
    };

    onMounted(() => {
        document.documentElement.style.setProperty('--cursor-x', '50vw');
        document.documentElement.style.setProperty('--cursor-y', '20vh');
        window.addEventListener('pointerdown', unlock, { passive: true });
        window.addEventListener('keydown', unlock);
        window.addEventListener('pointermove', onMove, { passive: true });
        window.addEventListener('pointerover', onOver, { passive: true });
        window.addEventListener('pointerout', onOut, { passive: true });
    });

    onUnmounted(() => {
        window.removeEventListener('pointerdown', unlock);
        window.removeEventListener('keydown', unlock);
        window.removeEventListener('pointermove', onMove);
        window.removeEventListener('pointerover', onOver);
        window.removeEventListener('pointerout', onOut);
        void audio?.close();
    });
}
