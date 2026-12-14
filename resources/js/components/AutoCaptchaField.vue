<script setup lang="ts">
import { RefreshCw, ShieldCheck } from '@lucide/vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';

interface ChallengeResponse {
    algorithm: string;
    challenge: string;
    maxnumber: number;
    salt: string;
    signature: string;
    expires: number;
}

const props = withDefaults(
    defineProps<{
        enabled?: boolean;
        challengeUrl?: string;
    }>(),
    {
        enabled: true,
        challengeUrl: '/captcha/challenge',
    },
);

const payload = defineModel<string>({ default: '' });

const status = ref<'idle' | 'solving' | 'ready' | 'error'>(
    props.enabled ? 'solving' : 'ready',
);
const isReady = ref(!props.enabled);
const isSolving = ref(false);

let runId = 0;
let refreshTimer: ReturnType<typeof setTimeout> | null = null;

/**
 * Pure-JS SHA-256 fallback for older browsers or non-HTTPS LAN environments
 * where window.crypto.subtle is unavailable.
 */
function sha256Fallback(ascii: string): string {
    const rightRotate = (value: number, amount: number): number =>
        (value >>> amount) | (value << (32 - amount));

    const maxWord = Math.pow(2, 32);
    const words: number[] = [];
    const asciiBitLength = ascii.length * 8;

    const hash: number[] = [];
    const k: number[] = [];
    let primeCounter = 0;

    const isComposite: Record<number, number> = {};
    for (let candidate = 2; primeCounter < 64; candidate++) {
        if (!isComposite[candidate]) {
            for (let i = 0; i < 313; i += candidate) {
                isComposite[i] = candidate;
            }
            hash[primeCounter] = (Math.pow(candidate, 0.5) * maxWord) | 0;
            k[primeCounter++] = (Math.pow(candidate, 1 / 3) * maxWord) | 0;
        }
    }

    let str = ascii + '\x80';
    while ((str.length % 64) - 56) str += '\x00';
    for (let i = 0; i < str.length; i++) {
        const j = str.charCodeAt(i);
        words[i >> 2] |= j << (((3 - i) % 4) * 8);
    }
    words[words.length] = (asciiBitLength / maxWord) | 0;
    words[words.length] = asciiBitLength;

    for (let j = 0; j < words.length; ) {
        const w = words.slice(j, (j += 16));
        const oldHash = hash.slice(0);

        for (let i = 0; i < 64; i++) {
            const w15 = w[i - 15];
            const w2 = w[i - 2];

            const a = hash[0];
            const e = hash[4];
            const temp1 =
                hash[7] +
                (rightRotate(e, 6) ^ rightRotate(e, 11) ^ rightRotate(e, 25)) +
                ((e & hash[5]) ^ (~e & hash[6])) +
                k[i] +
                (w[i] =
                    i < 16
                        ? w[i]
                        : (w[i - 16] +
                              (rightRotate(w15, 7) ^
                                  rightRotate(w15, 18) ^
                                  (w15 >>> 3)) +
                              w[i - 7] +
                              (rightRotate(w2, 17) ^
                                  rightRotate(w2, 19) ^
                                  (w2 >>> 10))) |
                          0);
            const temp2 =
                (rightRotate(a, 2) ^ rightRotate(a, 13) ^ rightRotate(a, 22)) +
                ((a & hash[1]) ^ (a & hash[2]) ^ (hash[1] & hash[2]));

            hash.unshift((temp1 + temp2) | 0);
            hash[4] = (hash[4] + temp1) | 0;
            hash.pop();
        }

        for (let i = 0; i < 8; i++) {
            hash[i] = (hash[i] + oldHash[i]) | 0;
        }
    }

    let result = '';
    for (let i = 0; i < 8; i++) {
        for (let j = 3; j + 1; j--) {
            const b = (hash[i] >> (j * 8)) & 255;
            result += (b < 16 ? '0' : '') + b.toString(16);
        }
    }

    return result;
}

const encoder = new TextEncoder();

async function sha256Hex(input: string): Promise<string> {
    if (typeof window !== 'undefined' && window.crypto?.subtle) {
        const buffer = await window.crypto.subtle.digest(
            'SHA-256',
            encoder.encode(input),
        );
        const bytes = new Uint8Array(buffer);
        let hex = '';
        for (let i = 0; i < bytes.length; i++) {
            hex += bytes[i].toString(16).padStart(2, '0');
        }
        return hex;
    }

    return sha256Fallback(input);
}

function clearRefreshTimer(): void {
    if (refreshTimer !== null) {
        clearTimeout(refreshTimer);
        refreshTimer = null;
    }
}

async function solveChallenge(
    data: ChallengeResponse,
    activeRun: number,
): Promise<number | null> {
    const chunkSize = 1500;

    for (let n = 0; n <= data.maxnumber; n++) {
        if (activeRun !== runId) {
            return null;
        }

        const hash = await sha256Hex(`${data.salt}${n}`);
        if (hash === data.challenge) {
            return n;
        }

        if (n > 0 && n % chunkSize === 0) {
            await new Promise((resolve) => setTimeout(resolve, 0));
        }
    }

    return null;
}

async function fetchAndSolve(): Promise<void> {
    if (!props.enabled) {
        status.value = 'ready';
        isReady.value = true;
        isSolving.value = false;
        return;
    }

    clearRefreshTimer();
    const activeRun = ++runId;
    payload.value = '';
    isReady.value = false;
    isSolving.value = true;
    status.value = 'solving';

    try {
        const response = await fetch(props.challengeUrl, {
            method: 'GET',
            headers: { Accept: 'application/json' },
            cache: 'no-store',
        });

        if (!response.ok) {
            throw new Error('Failed to fetch security challenge');
        }

        const challenge = (await response.json()) as ChallengeResponse;
        const solvedNumber = await solveChallenge(challenge, activeRun);

        if (activeRun !== runId) {
            return;
        }

        if (solvedNumber === null) {
            throw new Error('Unable to solve security challenge');
        }

        const encoded = btoa(
            JSON.stringify({
                algorithm: challenge.algorithm,
                challenge: challenge.challenge,
                number: solvedNumber,
                salt: challenge.salt,
                signature: challenge.signature,
            }),
        );

        payload.value = encoded;
        isReady.value = true;
        isSolving.value = false;
        status.value = 'ready';

        // Refresh automatically 30s before expiry so idle users never get stuck.
        const msUntilRefresh = Math.max(
            15000,
            (challenge.expires - Math.floor(Date.now() / 1000) - 30) * 1000,
        );
        refreshTimer = setTimeout(() => {
            if (activeRun === runId) {
                void fetchAndSolve();
            }
        }, msUntilRefresh);
    } catch {
        if (activeRun !== runId) {
            return;
        }

        payload.value = '';
        isReady.value = false;
        isSolving.value = false;
        status.value = 'error';
    }
}

function reset(): void {
    void fetchAndSolve();
}

defineExpose({ reset, isReady, isSolving });

onMounted(() => {
    void fetchAndSolve();
});

onBeforeUnmount(() => {
    runId++;
    clearRefreshTimer();
});
</script>

<template>
    <div>
        <!-- Honeypot anti-bot field (hidden from real users) -->
        <input
            type="text"
            name="website_url"
            value=""
            tabindex="-1"
            autocomplete="off"
            aria-hidden="true"
            class="sr-only"
        />

        <!-- Solved self-hosted Proof-of-Work payload -->
        <input
            v-if="enabled"
            type="hidden"
            name="captcha_payload"
            :value="payload"
        />

        <!-- Non-interactive, subtle security status (zero clicks required) -->
        <div
            v-if="enabled && status === 'error'"
            class="flex items-center justify-between gap-2 rounded-xl border border-amber-300/80 bg-amber-50/80 px-3 py-2 text-xs text-amber-800 dark:border-amber-500/30 dark:bg-amber-950/30 dark:text-amber-300"
        >
            <span>Verifikasi keamanan gagal dimuat. Periksa koneksi lalu coba lagi.</span>
            <button
                type="button"
                class="inline-flex shrink-0 cursor-pointer items-center gap-1 rounded-lg bg-amber-600 px-2.5 py-1 text-[11px] font-semibold text-white hover:bg-amber-700"
                @click="reset"
            >
                <RefreshCw class="size-3" />
                Coba Lagi
            </button>
        </div>

        <div
            v-else-if="enabled && status === 'ready'"
            class="flex items-center gap-1.5 text-[11px] text-muted-foreground"
        >
            <ShieldCheck class="size-3.5 text-emerald-600 dark:text-emerald-400" />
            <span>Dilindungi verifikasi keamanan otomatis</span>
        </div>
    </div>
</template>
