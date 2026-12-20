// OFF-4, OFF-11, D7, D11: every sale either completes online or lands in the device outbox under the same checkout key,
// and one loop sends the outbox to the server, oldest first, one sale at a time. No Background Sync API.
const FIRST_WAIT = 2000;
const LAST_WAIT = 60000;
const DAY = 24 * 3600 * 1000;

/** The receipt number of a sale completed on the device, until the server gives it a TRX number. */
export const receiptNumber = (key) => `OFF-${key.slice(0, 8).toUpperCase()}`;

/** OFF-11: whole hours since the catalog was made, once that is more than 24 hours; else null. */
export const staleHours = (generatedAt, now = Date.now()) => {
    const age = now - Date.parse(generatedAt);
    return age > DAY ? Math.floor(age / 3600000) : null;
};

const post = (fetch, url, csrf, body) => fetch(url, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': csrf },
    body: JSON.stringify(body),
    signal: AbortSignal.timeout(20000),
    // A redirect (a deactivated or signed-out user sent to /login) must not be followed: the login page answers 200.
    redirect: 'manual',
});

const signedOut = (response) => response?.type === 'opaqueredirect' || response?.status === 401 || response?.status === 419;

// Only the app's own JSON answer counts as recorded: a 2xx page (login, captive portal) or JSON without a number does not.
const recorded = async (response) => {
    const answer = await response.json().catch(() => null);
    return typeof answer?.number === 'string' ? answer : null;
};

/**
 * Ruling M4-9: POST /pos/checkout once. Only the app's 2xx answer (sent) and 422 (refused) are definite; anything else
 * (network error, timeout, 5xx, 401, 419, a redirect, a 2xx that is not the app's answer) or the browser being offline
 * queues the sale as it is, so the server records its key once.
 * @param {{key: string, body: object, products: Array, receipt?: object}} sale  an outbox record
 * @returns {Promise<{status: 'sent'|'refused', answer: object} | {status: 'queued', signin: boolean} | {status: 'failed'}>}
 */
export async function submitSale(sale, { fetch, outbox, url, csrf, online = true }) {
    let response = null;
    if (online) {
        try {
            response = await post(fetch, url, csrf, sale.body);
        } catch {
            // no answer: queued below
        }
        if (response?.status === 422) return { status: 'refused', answer: await response.json().catch(() => ({})) };
        const answer = response?.ok ? await recorded(response) : null;
        if (answer) return { status: 'sent', answer };
    }
    try {
        await outbox.add(sale);
    } catch {
        return { status: 'failed' }; // not stored: the cart stays and keeps its key
    }
    return { status: 'queued', signin: signedOut(response) };
}

/**
 * The sync loop: inside the 'takar-sync' Web Lock, so two tabs on one device never send the same sale twice (Review
 * Focus 1). The app's 201/200 answer removes the sale, its 422 marks it rejected, 401/419 or a redirect pause in state
 * 'signin' until resume() (Review Focus 2), anything else (including a 2xx or 422 that is not the app's JSON) retries
 * after 2 s, doubling to 60 s. A sale leaves the outbox only on the server's word. States: idle | sending | retrying | signin.
 */
export function startSyncLoop({
    fetch, outbox, url, csrf, locks = globalThis.navigator?.locks, lockName = 'takar-sync',
    sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms)), onChange = () => {}, onSent = () => {}, onDrained = () => {},
}) {
    let state = 'idle';
    let wait = FIRST_WAIT;
    let failures = 0; // consecutive 'retry' answers for the oldest sale
    let again = false;
    let running = null;
    let poke = () => {}; // cuts a backoff wait short when the loop is woken

    const set = (next) => {
        state = next;
        onChange(next, failures);
    };

    async function attempt(body) {
        let response;
        try {
            response = await post(fetch, url, csrf(), body);
        } catch {
            return 'retry';
        }
        if (signedOut(response)) return 'signin';
        if (response.ok) return (await recorded(response))?.status ? 'sent' : 'retry';
        if (response.status !== 422) return 'retry';
        const reason = (await response.json().catch(() => null))?.reason_code;
        return reason ? { rejected: reason } : 'retry';
    }

    async function drain() {
        let sent = 0;
        while (state !== 'signin') {
            const sale = await outbox.oldest();
            if (!sale) {
                failures = 0;
                set('idle');
                if (sent) onDrained();
                return;
            }
            set('sending');
            const result = await attempt(sale.body);
            if (result === 'signin') return set('signin');
            if (result === 'retry') {
                failures++;
                set('retrying');
                await Promise.race([sleep(wait), new Promise((resolve) => (poke = resolve))]);
                wait = Math.min(wait * 2, LAST_WAIT);
            } else if (result === 'sent') {
                failures = 0;
                await outbox.markSent(sale.key);
                onSent(sale);
                wait = FIRST_WAIT;
                sent++;
            } else {
                failures = 0;
                await outbox.markRejected(sale.key, result.rejected);
            }
        }
    }

    /** Send what is waiting. Calls while a run is going make it look again before it stops. */
    function wake() {
        again = true;
        poke();
        running ??= (async () => {
            while (again && state !== 'signin') {
                again = false;
                await (locks ? locks.request(lockName, drain) : drain());
            }
        })().finally(() => (running = null)); // .finally runs after the assignment, even when the run ends at once
        return running;
    }

    const loop = {
        wake,
        /** After signing in again: send what waited. */
        resume() {
            failures = 0; // the count belongs to the session that just ended
            if (state === 'signin') set('idle');
            else onChange(state, 0); // the till learns the reset now
            return wake();
        },
        /** A checkout got 401/419: the session is gone, so stop until the Kasir signs in again. */
        signin: () => set('signin'),
        get state() {
            return state;
        },
    };
    wake();
    return loop;
}

/**
 * Ruling M4-10: the capture-phase submit listener for forms marked data-unsent-guard (sign-out, the tutup kasir count).
 * While sales are unsent the form is refused with its message (":count" filled in) shown in its [data-unsent-refusal];
 * otherwise it is submitted again, once, past this guard, so Livewire's wire:submit still runs.
 */
export async function guardUnsent(event, counts) {
    const form = event.target;
    if (!form.dataset?.unsentGuard) return;
    if (form.dataset.unsentPass) {
        delete form.dataset.unsentPass;
        return;
    }
    event.preventDefault();
    event.stopPropagation();
    let unsent = 0;
    try {
        unsent = (await counts()).unsent;
    } catch {
        // no IndexedDB on this browser: no sales can be waiting on it
    }
    const note = form.querySelector('[data-unsent-refusal]');
    note.hidden = unsent === 0;
    if (unsent > 0) {
        note.lastElementChild.textContent = form.dataset.unsentGuard.replace(':count', unsent);
        return;
    }
    form.dataset.unsentPass = '1';
    form.requestSubmit(event.submitter);
}
