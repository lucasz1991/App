const encoder = new TextEncoder();
const decoder = new TextDecoder();

const clockMessages = {
    start: 'Arbeitszeit gestartet',
    pause: 'Pause begonnen',
    resume: 'Arbeit fortgesetzt',
    stop: 'Arbeitszeit beendet',
};

function requestValue(request) {
    return new Promise((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

function transactionDone(transaction) {
    return new Promise((resolve, reject) => {
        transaction.oncomplete = () => resolve();
        transaction.onabort = transaction.onerror = () => reject(transaction.error || new Error('Zwischenspeicher nicht verfügbar.'));
    });
}

export async function encryptCapture(key, payload, cryptography = globalThis.crypto) {
    const iv = cryptography.getRandomValues(new Uint8Array(12));
    const ciphertext = await cryptography.subtle.encrypt({ name: 'AES-GCM', iv }, key, encoder.encode(JSON.stringify(payload)));
    return { iv: Array.from(iv), ciphertext: Array.from(new Uint8Array(ciphertext)) };
}

export async function decryptCapture(key, record, cryptography = globalThis.crypto) {
    const clear = await cryptography.subtle.decrypt({ name: 'AES-GCM', iv: new Uint8Array(record.iv) }, key, new Uint8Array(record.ciphertext));
    return JSON.parse(decoder.decode(clear));
}

export function projectCapture(base, event) {
    const startsDay = event.action === 'start_day' || event.action === 'start_duty';
    const duty = ['start_duty', 'attach_duty'].includes(event.action)
        ? { assignment_id: event.assignment_id, title: event.title, started_at: event.occurred_at }
        : null;
    if (startsDay) {
        return {
            capture_id: event.entry_capture_id, revision: 1, status: 'running', title: 'Arbeitszeit',
            work_context: 'internal', starts_at: event.occurred_at, timezone: event.timezone,
            pause_seconds: 0, paused_at: null, kind: 'work', activity_since: event.occurred_at,
            day_clock: true, active_duty: duty, duty_assignment_ids: duty ? [duty.assignment_id] : [],
        };
    }
    if (event.action === 'start') {
        return { capture_id: event.entry_capture_id, revision: 1, status: 'running', title: event.title || 'Dienst', work_context: event.work_context || 'shift', starts_at: event.occurred_at, timezone: event.timezone, pause_seconds: 0, paused_at: null, activity_since: event.occurred_at, kind: event.work_context === 'training' ? 'training' : (event.work_context === 'internal' ? 'internal' : 'work') };
    }
    if (! base || base.capture_id !== event.entry_capture_id || base.revision !== event.revision) return base;
    if (event.action === 'attach_duty') {
        return { ...base, day_clock: true, revision: base.revision + 1, active_duty: duty,
            duty_assignment_ids: [...new Set([...(base.duty_assignment_ids || []), duty.assignment_id])] };
    }
    const closingPause = ['resume', 'stop'].includes(event.action) && base.paused_at;
    const priorKind = base.kind === 'break' ? base.previous_kind : base.kind;
    const fallbackKind = !base.day_clock && ['internal', 'training'].includes(base.work_context) ? base.work_context : 'work';
    const nextKind = { activity: event.kind, pause: 'break', resume: priorKind || fallbackKind }[event.action] ?? base.kind;
    const history = [nextKind, priorKind, ...(base.recent_kinds || [])].filter(kind => kind && kind !== 'break');
    return { ...base, revision: base.revision + 1, status: { pause: 'paused', resume: 'running', stop: 'completed', submit: 'submitted' }[event.action] || base.status,
        ends_at: event.action === 'stop' ? event.occurred_at : base.ends_at,
        paused_at: event.action === 'pause' ? event.occurred_at : (closingPause ? null : base.paused_at),
        pause_seconds: (base.pause_seconds || 0) + (closingPause ? Math.max(0, Math.floor((Date.parse(event.occurred_at) - Date.parse(base.paused_at)) / 1000)) : 0),
        kind: nextKind,
        previous_kind: priorKind,
        activity_since: event.correct_activity || nextKind === base.kind ? base.activity_since : event.occurred_at,
        can_correct_activity: event.action === 'activity' ? (nextKind !== base.kind || base.can_correct_activity) : false,
        recent_kinds: [...new Set(history)] };
}

export class CaptureStore {
    constructor(database) { this.database = database; }

    static async open(indexed = globalThis.indexedDB) {
        const request = indexed.open('railtime-worktime-v2', 1);
        request.onupgradeneeded = () => {
            request.result.createObjectStore('events', { keyPath: 'id' }).createIndex('scope', 'scope');
            request.result.createObjectStore('meta', { keyPath: 'scope' });
        };
        return new CaptureStore(await requestValue(request));
    }

    async rows(scope) {
        const tx = this.database.transaction('events', 'readonly');
        return (await requestValue(tx.objectStore('events').index('scope').getAll(scope))).sort((a, b) => a.sequence - b.sequence);
    }

    async sequence(scope) {
        const tx = this.database.transaction('meta', 'readonly');
        return (await requestValue(tx.objectStore('meta').get(scope)))?.sequence || 0;
    }

    async append(record) {
        const tx = this.database.transaction(['events', 'meta'], 'readwrite');
        const done = transactionDone(tx);
        tx.objectStore('events').add(record);
        const previous = await requestValue(tx.objectStore('meta').get(record.scope));
        tx.objectStore('meta').put({ ...previous, scope: record.scope, sequence: record.sequence });
        await done;
    }

    async state(scope) {
        const tx = this.database.transaction('meta', 'readonly');
        return (await requestValue(tx.objectStore('meta').get(scope)))?.state || null;
    }

    async saveState(scope, state, sequence, settledIds = []) {
        const tx = this.database.transaction(settledIds.length ? ['meta', 'events'] : ['meta'], 'readwrite');
        const done = transactionDone(tx);
        const previous = await requestValue(tx.objectStore('meta').get(scope));
        tx.objectStore('meta').put({ ...previous, scope, state, sequence: Math.max(previous?.sequence || 0, sequence) });
        for (const id of settledIds) tx.objectStore('events').delete(id);
        await done;
    }

    async update(record) {
        const tx = this.database.transaction('events', 'readwrite');
        const done = transactionDone(tx);
        tx.objectStore('events').put(record);
        await done;
    }

    close() { this.database.close(); }
}

export function workTimeCapture(options) {
    return {
        ready: false, busy: false, syncing: false, offline: !navigator.onLine,
        clockFeedback: null, _feedbackTimer: null,
        pending: 0, conflicts: 0, localBookings: [], conflictEventKey: null, conflictReason: '', error: '', active: null, context: 'internal', title: '', trainingId: '', startDialogOpen: false,
        key: null, store: null, device: null, sequence: 0, scope: '', base: null, lastConflictMessage: '', lastSyncError: '',
        _online: null, _offline: null, _pagehide: null, _pageshow: null, _visibility: null, _connection: null,
        _channel: null, _timer: null, _destroyed: false, _generation: 0, _bootstrap: null, _accountBinding: '', now: Date.now(),

        async init() {
            this._accountBinding = document.querySelector('meta[name="rt-push-account-binding"]')?.content || '';
            this._online = () => { this.offline = false; void this.resume(); };
            this._offline = () => { this.offline = true; };
            this._pagehide = () => { this.clearKey(); };
            this._pageshow = event => { if (event.persisted) void this.resume(); };
            this._visibility = () => { if (document.visibilityState === 'visible') void this.resume(); };
            this._connection = event => {
                if (['session-required', 'account-changed'].includes(event.detail?.state)) {
                    this.clearKey();
                    this.error = 'Sitzung geändert. Erneut online anmelden.';
                } else if (event.detail?.state === 'ready') {
                    if (!this._accountBinding || event.detail.account_binding !== this._accountBinding
                        || document.querySelector('meta[name="rt-push-account-binding"]')?.content !== this._accountBinding) {
                        this.clearKey();
                        this.error = 'Sitzung geändert. Erneut online anmelden.';
                        return;
                    }
                    void (this.ready && this.key ? this.sync() : this.bootstrap());
                }
            };
            window.addEventListener('online', this._online);
            window.addEventListener('offline', this._offline);
            window.addEventListener('pagehide', this._pagehide);
            window.addEventListener('pageshow', this._pageshow);
            document.addEventListener('visibilitychange', this._visibility);
            window.addEventListener('railtime:app-connection-state', this._connection);
            await this.bootstrap();
        },

        clearKey() {
            clearTimeout(this._feedbackTimer);
            this.clockFeedback = null;
            this._generation += 1;
            this.key = null;
            this.ready = false;
            this.base = null;
            this.active = null;
            this.pending = 0;
            this.localBookings = [];
            this.conflicts = 0;
            this.conflictEventKey = null;
            this.conflictReason = '';
            this.lastConflictMessage = '';
            this.lastSyncError = '';
            this._bootstrap = null;
        },

        assertCurrent(generation) {
            if (!this._destroyed && generation === this._generation) return;
            const error = new Error('Erfassung unterbrochen. Gespeicherte Ereignisse bleiben erhalten.');
            error.interrupted = true;
            throw error;
        },

        async resume() {
            if (this._destroyed || document.visibilityState === 'hidden') return;
            if (!navigator.onLine) {
                this.offline = true;
                if (!this.key) this.error = 'Zum Anmelden online verbinden.';
                return;
            }
            // The shared lifecycle refreshes CSRF and verifies the same account
            // before emitting ready. The authorized bootstrap still checks ownership.
            if (window.RailtimeAppLifecycle?.recover) {
                await window.RailtimeAppLifecycle.recover();
                return;
            }
            await (this.ready && this.key ? this.sync() : this.bootstrap());
        },

        bootstrap() {
            if (this._bootstrap) return this._bootstrap;
            if (this._destroyed || document.visibilityState === 'hidden') return;
            if (!navigator.onLine) { this.error = 'Zum Anmelden online verbinden.'; return; }
            if (!globalThis.crypto?.subtle || !globalThis.indexedDB || !navigator.locks) {
                this.error = 'Offline-Erfassung wird von diesem Browser nicht unterstützt.'; return;
            }
            const generation = this._generation;
            const current = () => !this._destroyed && generation === this._generation;
            const task = (async () => { try {
                this.store ||= await CaptureStore.open();
                if (!current()) { if (this._destroyed) this.store.close(); return; }
                await navigator.locks.request('railtime-worktime-identity:' + options.actorId, async () => {
                    if (!current()) return;
                    const identityKey = 'railtime-worktime-device-' + options.actorId;
                    const response = await this.post(options.bootstrapUrl, { device_id: this.device || localStorage.getItem(identityKey) });
                    if (!current()) { response.key = null; return; }
                    this.assertIdentity(response);
                    const raw = Uint8Array.from(atob(response.key), value => value.charCodeAt(0));
                    response.key = null;
                    let key;
                    try { key = await crypto.subtle.importKey('raw', raw, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']); }
                    finally { raw.fill(0); }
                    if (!current()) return;
                    this.device = response.device_id;
                    localStorage.setItem(identityKey, this.device);
                    this.scope = options.actorId + ':' + this.device;
                    this.key = key;
                    this.base = response.active;
                    this.sequence = response.last_sequence;
                });
                if (!current() || !this.key) return;
                await navigator.locks.request('railtime-worktime:' + this.scope, async () => {
                    if (!current() || !this.key) return;
                    if (!await this.store.state(this.scope)) await this.store.saveState(this.scope, await encryptCapture(this.key, { active: this.base }), this.sequence);
                });
                if (!current() || !this.key) return;
                this.ready = true;
                this.offline = false;
                this.error = '';
                this._timer ||= setInterval(() => { this.now = Date.now(); }, 1000);
                if (!this._channel && globalThis.BroadcastChannel) {
                    this._channel = new BroadcastChannel('railtime-worktime:' + this.scope);
                    this._channel.onmessage = () => { void this.restore().catch(error => { if (!error.interrupted) this.error = 'Gespeicherte Erfassungen konnten nicht geladen werden.'; }); };
                }
                await this.sync();
            } catch (error) { if (current()) this.error = error.message || 'Zeituhr konnte nicht eingerichtet werden.'; }
            })().finally(() => { if (this._bootstrap === task) this._bootstrap = null; });
            this._bootstrap = task;
            return task;
        },

        async post(url, payload) {
            const generation = this._generation;
            const response = await fetch(url, { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: {
                'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            }, body: JSON.stringify(payload) });
            this.assertCurrent(generation);
            if (!response.ok) {
                if ([401, 403, 419].includes(response.status)) { this.clearKey(); this.error = 'Erneut online anmelden.'; }
                const error = new Error([401, 403, 419].includes(response.status) ? 'Erneut online anmelden.' : 'Synchronisation fehlgeschlagen. Ereignisse bleiben gespeichert.');
                error.status = response.status;
                throw error;
            }
            const state = await response.json();
            if (this._destroyed || generation !== this._generation) state.key = null;
            this.assertCurrent(generation);
            return state;
        },

        assertIdentity(state) {
            if (Number(state.actor_id) !== Number(options.actorId) || this.device && state.device_id !== this.device) {
                state.key = null;
                this.clearKey();
                const error = new Error('Sitzung geändert. Erneut online anmelden.');
                this.error = error.message;
                error.status = 403;
                throw error;
            }
        },

        async restore(generation = this._generation) {
            if (!this.key || !this.store) return;
            const key = this.key, scope = this.scope;
            const shared = await this.store.state(scope);
            this.assertCurrent(generation);
            const base = shared ? (await decryptCapture(key, shared)).active : this.base;
            const rows = await this.store.rows(scope);
            this.assertCurrent(generation);
            let active = base;
            const conflicts = [];
            const bookings = [];
            for (const row of rows) {
                const event = await decryptCapture(key, row);
                this.assertCurrent(generation);
                bookings.push({ id: row.id, action: event.action, at: event.occurred_at, timezone: event.timezone || options.timezone, conflict: row.status === 'conflict' });
                this.assertCurrent(generation);
                if (row.status === 'conflict') conflicts.push(event);
                else active = projectCapture(active, event);
            }
            this.base = base;
            this.localBookings = bookings;
            this.pending = rows.length - conflicts.length;
            this.conflicts = conflicts.length;
            this.conflictEventKey = conflicts.length === 1 ? conflicts[0].event_key : null;
            this.conflictReason = conflicts.length === 1 ? (conflicts[0].conflict_reason || '') : '';
            if (!this.conflicts && this.lastConflictMessage) {
                if (this.error === this.lastConflictMessage) this.error = '';
                this.lastConflictMessage = '';
            }
            this.active = active;
        },

        async refreshState(generation = this._generation) {
            const key = this.key, scope = this.scope, device = this.device;
            this.assertCurrent(generation);
            const rows = await this.store.rows(scope);
            this.assertCurrent(generation);
            const batches = rows.length ? Array.from({ length: Math.ceil(rows.length / 500) }, (_, i) => rows.slice(i * 500, (i + 1) * 500)) : [[]];
            const settledIds = [];
            let state;
            for (const batch of batches) {
                this.assertCurrent(generation);
                state = await this.post(options.bootstrapUrl, { device_id: device, event_keys: batch.map(row => row.id) });
                this.assertCurrent(generation);
                this.assertIdentity(state);
                state.key = null;
                if (!this.key || this._destroyed) return;
                for (const result of state.receipts || []) {
                    this.assertCurrent(generation);
                    const row = batch.find(item => item.id === result.event_key);
                    if (!row) continue;
                    if (['accepted', 'reviewed'].includes(result.status)) settledIds.push(row.id);
                    else if (result.status === 'conflict' && row.status !== 'conflict') {
                        const event = await decryptCapture(key, row);
                        const encrypted = await encryptCapture(key, { ...event, conflict_reason: result.reason });
                        this.assertCurrent(generation);
                        await this.store.update({ ...row, ...encrypted, status: 'conflict' });
                    }
                }
            }
            const sequence = Math.max(state.last_sequence, await this.store.sequence(scope));
            const encrypted = await encryptCapture(key, { active: state.active });
            this.assertCurrent(generation);
            this.base = state.active;
            this.sequence = sequence;
            await this.store.saveState(scope, encrypted, sequence, settledIds);
        },

        transferStatus() {
            const parts = [];
            if (this.offline) parts.push('Offline');
            if (!this.ready) parts.push(this._bootstrap ? 'Arbeitsuhr wird geladen' : 'Online-Anmeldung erforderlich');
            else if (this.syncing) parts.push('Übertragung läuft');
            else if (this.lastSyncError && !this.offline) parts.push('Synchronisation ausstehend');
            if (this.pending) parts.push(this.pending + ' auf diesem Gerät gespeichert');
            if (this.conflicts) parts.push(this.conflicts === 1 ? '1 Konflikt' : this.conflicts + ' Konflikte');
            return parts.length ? parts.join(' · ') : 'Synchronisiert';
        },

        elapsed() {
            if (!this.active) return '0:00';
            const stoppedAt = this.active.paused_at || this.active.ends_at;
            const end = stoppedAt ? Date.parse(stoppedAt) : this.now;
            const seconds = Math.max(0, Math.floor((end - Date.parse(this.active.starts_at)) / 1000) - (this.active.pause_seconds || 0));
            return Math.floor(seconds / 3600) + ':' + String(Math.floor(seconds / 60) % 60).padStart(2, '0');
        },

        canAttachDuty() {
            return !this.active || !['running', 'paused'].includes(this.active.status)
                || this.active.day_clock || ['internal', 'unplanned'].includes(this.active.work_context);
        },

        clockTime(instant) {
            return new Date(instant).toLocaleTimeString('de-DE', { hour: '2-digit', minute: '2-digit', timeZone: this.active?.timezone || options.timezone });
        },

        clockState(endedToday = false) {
            if (['running', 'paused'].includes(this.active?.status)) return this.active.status;
            if (!this.ready) return 'idle';
            if (endedToday || this.clockFeedback?.action === 'stop') return 'completed';
            if (this.active?.ends_at) {
                const day = new Intl.DateTimeFormat('de-DE', { timeZone: options.timezone });
                if (day.format(new Date(this.active.ends_at)) === day.format(this.now)) return 'completed';
            }
            return 'idle';
        },

        signalClockAction(action) {
            if (!clockMessages[action] || globalThis.document?.hidden) return;
            clearTimeout(this._feedbackTimer);
            this.clockFeedback = { action, message: clockMessages[action] };
            this._feedbackTimer = setTimeout(() => { this.clockFeedback = null; }, 1800);
            try {
                globalThis.window?.RTSound?.play('clock_' + action);
            } catch {
                // Audio output is optional even after a successful booking.
            }
        },

        async capture(detail) {
            if (!this.ready || !this.key || this.busy || this.conflicts) return;
            const generation = this._generation, key = this.key, scope = this.scope;
            const displayedClockId = this.active?.capture_id;
            const intendedDutyClock = detail.action === 'start_duty' && this.active && ['running', 'paused'].includes(this.active.status)
                ? this.active.capture_id : null;
            this.busy = true;
            this.error = '';
            let savedAction;
            try {
                await navigator.locks.request('railtime-worktime:' + scope, async () => {
                    this.assertCurrent(generation);
                    if (navigator.onLine) {
                        try { await this.refreshState(generation); }
                        catch (error) { if (error.interrupted || !this.key || error.status && error.status < 500) throw error; this.offline = true; }
                    }
                    await this.restore(generation);
                    const rows = await this.store.rows(scope);
                    this.assertCurrent(generation);
                    if (rows.some(row => row.status === 'conflict')) throw new Error('Offene Erfassungen zuerst prüfen.');
                    const sequence = Math.max(this.sequence, await this.store.sequence(scope)) + 1;
                    this.assertCurrent(generation);
                    const activeClock = this.active && ['running', 'paused'].includes(this.active.status);
                    let action = detail.action;
                    if (['pause', 'resume', 'stop'].includes(action)) {
                        if (!activeClock || displayedClockId && this.active.capture_id !== displayedClockId) {
                            throw new Error('Die Arbeitsuhr hat sich geändert. Bitte den aktuellen Stand prüfen.');
                        }
                        if (action === 'pause' && this.active.status === 'paused' || action === 'resume' && this.active.status === 'running') return;
                    }
                    if (action === 'start_duty' && (activeClock || intendedDutyClock)) action = 'attach_duty';
                    if (action === 'attach_duty') {
                        if (!activeClock) throw new Error('Die Arbeitszeit ist bereits beendet.');
                        if (intendedDutyClock && this.active.capture_id !== intendedDutyClock) throw new Error('Die Arbeitsuhr hat sich geändert. Bitte den Dienst erneut auswählen.');
                        if (!this.canAttachDuty()) throw new Error('Diese Zeiterfassung ist bereits einem eigenen Vorgang zugeordnet.');
                        if (this.active.status === 'paused') throw new Error('Bitte zuerst die Arbeit fortsetzen.');
                        if (this.active.duty_assignment_ids?.includes(detail.assignment_id)) return;
                    }
                    if (action === 'activity') {
                        if (this.active?.status !== 'running' || detail.entry_capture_id && detail.entry_capture_id !== this.active.capture_id) {
                            throw new Error('Die Arbeitsuhr hat sich geändert. Bitte den aktuellen Stand prüfen.');
                        }
                        if (detail.kind === this.active.kind) return;
                        if (detail.revision !== undefined && detail.revision !== this.active.revision) {
                            throw new Error('Der letzte Abschnitt hat sich geändert. Bitte die Tätigkeit erneut auswählen.');
                        }
                    }
                    const startsClock = ['start', 'start_day', 'start_duty'].includes(action);
                    if (startsClock && activeClock) throw new Error('Es läuft bereits eine Zeiterfassung.');
                    if (action === 'submit') {
                        for (const row of rows) {
                            const pending = await decryptCapture(key, row);
                            this.assertCurrent(generation);
                            if (pending.action === action && pending.entry_capture_id === detail.entry_capture_id && pending.revision === detail.revision) return;
                        }
                    }
                    // Both tabs share the device clock. Per-request server calibration can
                    // reorder rapid actions across tabs; untrusted clock drift is reviewed
                    // server-side rather than rewriting the captured source instant.
                    const at = new Date(Date.now());
                    const timezone = detail.timezone || this.active?.timezone || options.timezone;
                    const offsetText = new Intl.DateTimeFormat('en', { timeZone: timezone, timeZoneName: 'longOffset' }).formatToParts(at).find(part => part.type === 'timeZoneName').value;
                    const offsetMatch = /GMT([+-])(\d{2}):(\d{2})/.exec(offsetText);
                    const offset = offsetMatch ? (offsetMatch[1] === '-' ? -1 : 1) * (Number(offsetMatch[2]) * 60 + Number(offsetMatch[3])) : 0;
                    const event = { ...detail, action, event_key: crypto.randomUUID(), sequence, occurred_at: at.toISOString(), timezone, offset_minutes: offset,
                        entry_capture_id: startsClock ? crypto.randomUUID() : (detail.entry_capture_id || this.active?.capture_id),
                        revision: startsClock ? 0 : (detail.revision ?? this.active?.revision) };
                    if (!event.entry_capture_id || !Number.isInteger(event.revision)) throw new Error('Zeitstand neu laden.');
                    const encrypted = await encryptCapture(key, event);
                    this.assertCurrent(generation);
                    // Counter and encrypted event commit together; an encryption/quota failure creates no lost sequence.
                    await this.store.append({ ...encrypted, id: event.event_key, scope, sequence, status: 'pending' });
                    this.assertCurrent(generation);
                    this.sequence = sequence;
                    savedAction = startsClock ? 'start' : action;
                    this._channel?.postMessage('changed');
                });
                await this.restore(generation);
                this.assertCurrent(generation);
                await this.sync();
                this.assertCurrent(generation);
                if (savedAction && !this.conflicts && !this.error) this.signalClockAction(savedAction);
            } catch (error) { if (!error.interrupted && generation === this._generation) this.error = error.message || 'Erfassung nicht gespeichert.'; }
            finally { this.busy = false; }
        },

        async startGeneral(availableTrainingIds = []) {
            if (this.title.trim().length < 3) { this.error = 'Gib eine Tätigkeit mit mindestens drei Zeichen an.'; return; }
            if (this.context === 'training' && !availableTrainingIds.includes(Number(this.trainingId))) {
                this.error = 'Wähle eine aktuell laufende Schulung mit bestätigter Teilnahme.';
                return;
            }
            await this.capture({ action: 'start', work_context: this.context, title: this.title.trim(), ...(this.context === 'training' ? { training_session_id: Number(this.trainingId) } : {}) });
        },

        async sync() {
            if (!this.ready || !this.key || this.syncing || !navigator.onLine) return;
            const generation = this._generation, key = this.key, scope = this.scope, device = this.device;
            this.syncing = true;
            try {
                await navigator.locks.request('railtime-worktime:' + scope, async () => {
                    this.assertCurrent(generation);
                    await this.refreshState(generation);
                    for (let batch = 0; batch < 100; batch++) {
                    const rows = (await this.store.rows(scope)).filter(row => row.status !== 'conflict').slice(0, 50);
                    this.assertCurrent(generation);
                    if (!rows.length) break;
                    const events = [];
                    for (const row of rows) events.push(await decryptCapture(key, row));
                    this.assertCurrent(generation);
                    const response = await this.post(options.syncUrl, { device_id: device, events });
                    this.assertCurrent(generation);
                    let confirmedState = this.base;
                    const settledIds = [];
                    for (const result of response.results) {
                        this.assertCurrent(generation);
                        const row = rows.find(item => item.id === result.event_key);
                        if (!row) continue;
                        if (result.status === 'accepted') {
                            const event = events.find(item => item.event_key === result.event_key);
                            const projected = projectCapture(confirmedState, event);
                            if (projected && projected !== confirmedState) {
                                confirmedState = { ...projected, id: result.entry_id, revision: result.revision };
                            }
                            settledIds.push(row.id);
                        } else if (result.status === 'reviewed') {
                            settledIds.push(row.id);
                        } else if (result.status === 'conflict') {
                            const event = events.find(item => item.event_key === result.event_key);
                            const encrypted = await encryptCapture(key, { ...event, conflict_reason: result.reason });
                            this.assertCurrent(generation);
                            await this.store.update({ ...row, ...encrypted, status: 'conflict' });
                            this.lastConflictMessage = result.reason || 'Erfassung muss geprüft werden.';
                            this.error = this.lastConflictMessage;
                        }
                    }
                    if (settledIds.length) {
                        const encrypted = await encryptCapture(key, { active: confirmedState });
                        this.assertCurrent(generation);
                        await this.store.saveState(scope, encrypted, this.sequence, settledIds);
                        this.base = confirmedState;
                    }
                    if (response.results.some(result => result.status === 'awaiting') || response.results.every(result => !['accepted', 'conflict', 'reviewed'].includes(result.status))) break;
                    }
                    await this.refreshState(generation);
                    this.assertCurrent(generation);
                    this._channel?.postMessage('changed');
                });
                await this.restore(generation);
                this.assertCurrent(generation);
                this.offline = !navigator.onLine;
                if (this.lastSyncError && this.error === this.lastSyncError) this.error = '';
                this.lastSyncError = '';
                window.dispatchEvent(new CustomEvent('worktime-synced'));
            } catch (error) {
                if (error.interrupted || generation !== this._generation) return;
                this.offline = !navigator.onLine;
                this.error = navigator.onLine ? (error.status ? error.message : 'Verbindung unterbrochen. Ereignisse bleiben gespeichert.') : '';
                this.lastSyncError = this.error;
                if (this.key) {
                    try { await this.restore(generation); }
                    catch (restoreError) { if (!restoreError.interrupted) this.error = 'Gespeicherte Erfassungen konnten nicht geladen werden.'; }
                }
            } finally { this.syncing = false; }
        },

        destroy() {
            this._destroyed = true;
            window.removeEventListener('online', this._online);
            window.removeEventListener('offline', this._offline);
            window.removeEventListener('pagehide', this._pagehide);
            window.removeEventListener('pageshow', this._pageshow);
            document.removeEventListener('visibilitychange', this._visibility);
            window.removeEventListener('railtime:app-connection-state', this._connection);
            clearInterval(this._timer);
            this._channel?.close();
            this.clearKey();
            this.store?.close();
        },
    };
}
