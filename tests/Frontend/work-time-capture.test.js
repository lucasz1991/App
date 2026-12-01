import test from 'node:test';
import assert from 'node:assert/strict';
import { webcrypto } from 'node:crypto';
import { readFile } from 'node:fs/promises';
import { CaptureStore, encryptCapture, decryptCapture, projectCapture, workTimeCapture } from '../../resources/js/work-time-capture.js';

test('AES-GCM encrypts minimal event data and rejects changed ciphertext', async () => {
    const key = await webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    const payload = { action: 'start', title: 'Private Tätigkeit', sequence: 1 };
    const row = await encryptCapture(key, payload, webcrypto);
    assert.equal(JSON.stringify(row).includes(payload.title), false);
    assert.deepEqual(await decryptCapture(key, row, webcrypto), payload);
    row.ciphertext[0] ^= 1;
    await assert.rejects(() => decryptCapture(key, row, webcrypto));
});

test('a duty uses the same daily capture when starting or attaching offline', () => {
    const morning = { entry_capture_id: 'day', occurred_at: '2026-11-27T07:00:00Z', timezone: 'Europe/Berlin' };
    const duty = { assignment_id: 4, title: 'Dienst West' };
    const direct = projectCapture(null, { ...morning, ...duty, action: 'start_duty' });
    assert.equal(direct.day_clock, true);
    assert.equal(direct.active_duty.started_at, morning.occurred_at);
    assert.equal(direct.revision, 1);
    const started = projectCapture(null, { ...morning, action: 'start_day' });
    const marking = { ...morning, ...duty, action: 'attach_duty', revision: 1, occurred_at: '2026-11-27T09:00:00Z' };
    const attached = projectCapture(started, marking);
    assert.equal(attached.starts_at, started.starts_at);
    assert.equal(attached.capture_id, started.capture_id);
    assert.equal(attached.kind, 'work');
    assert.equal(attached.active_duty.started_at, marking.occurred_at);
    assert.deepEqual(attached.duty_assignment_ids, [4]);
    assert.deepEqual(projectCapture(attached, marking), attached);
});

test('each encryption has a new nonce', async () => {
    const key = await webcrypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
    const first = await encryptCapture(key, {}, webcrypto);
    const second = await encryptCapture(key, {}, webcrypto);
    assert.notDeepEqual(first.iv, second.iv);
});

test('offline projection follows one clock and revision sequence', () => {
    let state = projectCapture(null, { action: 'start', entry_capture_id: 'one', title: 'Dienst', occurred_at: '2027-01-01T08:00:00Z', timezone: 'Europe/Berlin' });
    assert.equal(state.revision, 1);
    state = projectCapture(state, { action: 'pause', entry_capture_id: 'one', revision: 1 });
    assert.equal(state.status, 'paused');
    assert.equal(state.revision, 2);
    assert.deepEqual(projectCapture(state, { action: 'stop', entry_capture_id: 'other', revision: 2 }), state);
    state = projectCapture(state, { action: 'stop', entry_capture_id: 'one', revision: 2, occurred_at: '2027-01-01T08:30:00Z' });
    assert.equal(state.status, 'completed');
    assert.equal(state.revision, 3);
});

test('offline state never persists a key and observers/handlers are removed', async () => {
    const source = await readFile(new URL('../../resources/js/work-time-capture.js', import.meta.url), 'utf8');
    assert.equal(/localStorage\.setItem\([^\n]*(key|encryption)/.test(source), false);
    assert.match(source, /importKey\('raw', raw, \{ name: 'AES-GCM' \}, false/);
    assert.match(source, /window\.removeEventListener\('online'/);
    assert.match(source, /window\.removeEventListener\('offline'/);
    assert.match(source, /window\.removeEventListener\('pagehide'/);
    assert.equal(/touchmove|ResizeObserver|MutationObserver/.test(source), false);
});

test('client clock controls use boolean disabled bindings and survive Livewire refresh', async () => {
    const view = await readFile(new URL('../../resources/views/operations/partials/work-clock.blade.php', import.meta.url), 'utf8');
    assert.match(view, /data-worktime-capture wire:ignore/);
    assert.equal(view.includes('x-bind:disabled="busy || !ready || conflicts"'), false);
    assert.match(view, /x-bind:disabled="busy \|\| !ready \|\| conflicts > 0"/);
    assert.match(view, /:show-offline="false"/);
    assert.equal(view.includes('active.status ==='), false);
    assert.match(view, /x-show\.important="active\?\.status === 'paused'"/);
});

test('two tabs retain device source instants without request-specific server clock offsets', async () => {
    const originalNavigator = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    const originalNow = Date.now;
    let instant = Date.parse('2026-10-04T12:00:00Z');
    Object.defineProperty(globalThis, 'navigator', {configurable:true,value:{onLine:false,locks:{request:async (_name,callback)=>callback()}}});
    Date.now = () => instant;
    try {
        const key = await webcrypto.subtle.generateKey({name:'AES-GCM',length:256},false,['encrypt','decrypt']);
        const rows = [];
        const store = {state:async()=>null,rows:async()=>rows,sequence:async()=>rows.at(-1)?.sequence||0,append:async row=>rows.push(row)};
        const options = {actorId:1,timezone:'Europe/Berlin'};
        const first = Object.assign(workTimeCapture(options),{ready:true,key,store,scope:'shared',serverOffset:500});
        const second = Object.assign(workTimeCapture(options),{ready:true,key,store,scope:'shared',serverOffset:-900});
        await first.capture({action:'start',work_context:'internal',title:'Source clock'});
        instant += 100;
        await second.capture({action:'pause'});
        const events = await Promise.all(rows.map(row=>decryptCapture(key,row,webcrypto)));
        assert.equal(events[0].occurred_at,'2026-10-04T12:00:00.000Z');
        assert.equal(events[1].occurred_at,'2026-10-04T12:00:00.100Z');
        assert.equal(events[1].revision,1);
        assert.equal(events[1].sequence,2);
    } finally {
        Date.now=originalNow;
        if(originalNavigator) Object.defineProperty(globalThis,'navigator',originalNavigator);
        else delete globalThis.navigator;
    }
});

async function captureRuntime(t, { realSync = false } = {}) {
    const globals = ['navigator', 'window', 'document', 'localStorage', 'indexedDB', 'BroadcastChannel', 'fetch', 'CustomEvent'];
    const descriptors = new Map(globals.map(name => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
    const originalOpen = CaptureStore.open;
    const windowLike = new EventTarget();
    let reloads = 0;
    windowLike.location = { reload: () => reloads++ };
    const documentLike = new EventTarget();
    documentLike.visibilityState = 'visible';
    const metas = { 'csrf-token': { content: 'fresh-csrf' }, 'rt-push-account-binding': { content: 'account-one' } };
    documentLike.querySelector = selector => metas[/meta\[name="([^"]+)"\]/.exec(selector)?.[1]] || null;
    const storage = new Map();
    const locks = new Map();
    const browserNavigator = { onLine: true, locks: { request: (name, callback) => {
        const next = (locks.get(name) || Promise.resolve()).catch(() => {}).then(callback);
        locks.set(name, next);
        return next;
    } } };
    class DetailEvent extends Event { constructor(name, options = {}) { super(name); this.detail = options.detail; } }
    const values = { navigator: browserNavigator, window: windowLike, document: documentLike,
        localStorage: { getItem: name => storage.get(name) || null, setItem: (name, value) => storage.set(name, value) },
        indexedDB: {}, BroadcastChannel: undefined, CustomEvent: DetailEvent };
    for (const [name, value] of Object.entries(values)) Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    const rawKey = new Uint8Array(32).fill(7);
    const key = await webcrypto.subtle.importKey('raw', rawKey, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']);
    const rows = [];
    let savedState = null;
    let sequence = 0;
    const store = { rows: async () => rows, state: async () => savedState, sequence: async () => sequence,
        saveState: async (_scope, state, nextSequence, settledIds = []) => {
            savedState = state;
            sequence = Math.max(sequence, nextSequence);
            for (const id of settledIds) {
                const index = rows.findIndex(row => row.id === id);
                if (index !== -1) rows.splice(index, 1);
            }
        }, close: () => {},
        append: async row => { rows.push(row); sequence = row.sequence; },
        update: async row => { rows[rows.findIndex(existing => existing.id === row.id)] = row; } };
    CaptureStore.open = async () => store;
    const calls = [];
    let actor = 1;
    let active = null;
    let serverSequence = 0;
    let responder = null;
    const response = data => ({ ok: true, status: 200, json: async () => data });
    globalThis.fetch = async (url, options) => {
        const payload = JSON.parse(options.body);
        calls.push({ url, payload, csrf: options.headers['X-CSRF-TOKEN'], ready: component.ready, generation: component._generation });
        if (responder) return responder(url, payload);
        if (url === '/capture/sync') {
            active = projectCapture(active, payload.events[0]);
            serverSequence = payload.events.at(-1).sequence;
            return response({ results: payload.events.map(event => ({ event_key: event.event_key, status: 'accepted', entry_id: 9, revision: active.revision })) });
        }
        return response({ actor_id: actor, device_id: 'device-one', key: Buffer.from(rawKey).toString('base64'),
            active, last_sequence: serverSequence, receipts: [] });
    };
    const component = workTimeCapture({ actorId: 1, timezone: 'Europe/Berlin', bootstrapUrl: '/capture/bootstrap', syncUrl: '/capture/sync' });
    let syncs = 0;
    if (!realSync) component.sync = async () => { syncs++; await component.restore(); };
    t.after(() => {
        component.destroy();
        CaptureStore.open = originalOpen;
        for (const name of globals) {
            const descriptor = descriptors.get(name);
            if (descriptor) Object.defineProperty(globalThis, name, descriptor); else delete globalThis[name];
        }
    });
    await component.init();
    return { component, key, store, rows, calls, storage, windowLike, documentLike, browserNavigator, metas,
        reloads: () => reloads, syncs: () => syncs, actor: value => { actor = value; }, respond: callback => { responder = callback; }, response,
        emit: (state, account_binding = 'account-one') => windowLike.dispatchEvent(new DetailEvent('railtime:app-connection-state', { detail: { state, account_binding } })) };
}

test('offline projection exposes pending work and only links directly to a single local conflict', async t => {
    const { component, key, rows } = await captureRuntime(t);
    const start = { action: 'start', work_context: 'internal', entry_capture_id: 'entry', occurred_at: '2026-11-18T08:00:00Z' };
    const conflict = { event_key: 'first-conflict', conflict_reason: 'Dienst geändert.' };
    rows.push({ id: 'start', status: 'pending', ...await encryptCapture(key, start) });
    rows.push({ id: 'first-conflict', status: 'conflict', ...await encryptCapture(key, conflict) });
    component.offline = true;
    await component.restore();
    assert.equal(component.active.status, 'running');
    assert.equal(component.transferStatus(), 'Offline · 1 auf diesem Gerät gespeichert · 1 Konflikt');
    assert.deepEqual(component.localBookings.map(item => [item.id, item.conflict]), [['start', false], ['first-conflict', true]]);
    assert.equal(component.conflictEventKey, conflict.event_key);
    assert.equal(component.conflictReason, conflict.conflict_reason);

    rows.push({ id: 'second-conflict', status: 'conflict', ...await encryptCapture(key, { event_key: 'second-conflict' }) });
    await component.restore();
    assert.equal(component.conflicts, 2);
    assert.equal(component.conflictEventKey, null);
    assert.equal(component.conflictReason, '');
});

test('a failed refresh never displays a successful transfer and a retry clears the connection warning', async t => {
    const runtime = await captureRuntime(t, { realSync: true });
    runtime.respond(async () => { throw new TypeError('Connection lost'); });
    await runtime.component.sync();
    assert.notEqual(runtime.component.transferStatus(), 'Synchronisiert');
    assert.match(runtime.component.error, /Verbindung/);
    runtime.respond(null);
    await runtime.component.sync();
    assert.equal(runtime.component.transferStatus(), 'Synchronisiert');
    assert.equal(runtime.component.error, '');
});

test('the paused duration stays fixed when sub-second starts fall just below a minute boundary', async t => {
    const { component } = await captureRuntime(t);
    component.active = { starts_at: '2026-11-27T08:00:00.900Z', paused_at: '2026-11-27T08:02:00.100Z', pause_seconds: 60 };
    for (const instant of ['08:05:00.000', '08:05:00.500', '08:15:09.999']) {
        component.now = Date.parse('2026-11-27T' + instant + 'Z');
        assert.equal(component.elapsed(), '0:00');
    }
});

test('an accepted clock start stays visible when the response to the final state refresh is lost', async t => {
    const runtime = await captureRuntime(t, { realSync: true });
    runtime.browserNavigator.onLine = false;
    await runtime.component.capture({ action: 'start_day' });
    const expected = runtime.component.active.capture_id;
    runtime.browserNavigator.onLine = true;
    let accepted = false;
    runtime.respond(async (url, payload) => {
        if (url === '/capture/sync') {
            accepted = true;
            return runtime.response({ results: [{ event_key: payload.events[0].event_key, status: 'accepted', entry_id: 9, revision: 1 }] });
        }
        if (accepted) throw new TypeError('Connection lost');
        return runtime.response({ actor_id: 1, device_id: 'device-one', active: null, last_sequence: 0, receipts: [] });
    });
    await runtime.component.sync();
    assert.equal(accepted, true);
    assert.equal(runtime.rows.length, 0);
    assert.equal(runtime.component.active?.capture_id, expected);
    assert.equal(runtime.component.active?.status, 'running');
});

test('a delayed stop cannot stop the next clock and parallel pause clicks create only one event', async t => {
    const runtime = await captureRuntime(t);
    runtime.browserNavigator.onLine = false;
    const running = { capture_id: 'current', revision: 1, status: 'running', starts_at: new Date().toISOString(), timezone: 'Europe/Berlin' };
    await runtime.store.saveState(runtime.component.scope, await encryptCapture(runtime.key, { active: running }), 0);
    runtime.component.active = { ...running, capture_id: 'previous' };
    await runtime.component.capture({ action: 'stop' });
    assert.equal(runtime.rows.length, 0);
    assert.equal(runtime.component.active.capture_id, 'current');

    await runtime.component.capture({ action: 'pause' });
    runtime.component.active = running; // another tab still shows the old pause button
    await runtime.component.capture({ action: 'pause' });
    assert.equal(runtime.rows.length, 1);
    assert.equal(runtime.component.active.status, 'paused');
});

test('clock cues follow saved local transitions once, including offline stop and resume', async t => {
    const { component, browserNavigator, windowLike, store } = await captureRuntime(t);
    browserNavigator.onLine = false;
    const sounds = [];
    windowLike.RTSound = { play: event => sounds.push(event) };
    for (const action of ['start_day', 'pause', 'pause', 'resume', 'stop']) {
        await component.capture({ action });
    }
    await component.restore();
    assert.equal(component.clockState(), 'completed');
    assert.equal(component.clockFeedback.message, 'Arbeitszeit beendet');
    assert.deepEqual(sounds, ['clock_start', 'clock_pause', 'clock_resume', 'clock_stop']);
    store.append = async () => { throw new Error('Speicher voll'); };
    await component.capture({ action: 'start_day' });
    assert.equal(component.error, 'Speicher voll');
    assert.equal(sounds.length, 4);
    component.clearKey();
    assert.equal(component.clockFeedback, null);
});

test('server conflicts and subsequent sync do not acknowledge a clock action with a sound', async t => {
    const runtime = await captureRuntime(t, { realSync: true });
    const sounds = [];
    runtime.windowLike.RTSound = { play: event => sounds.push(event) };
    runtime.respond(async (url, payload) => url === '/capture/sync'
        ? runtime.response({ results: [{ event_key: payload.events[0].event_key, status: 'conflict', reason: 'Prüfung' }] })
        : runtime.response({ actor_id: 1, device_id: 'device-one', active: null, last_sequence: 0, receipts: [] }));
    await runtime.component.capture({ action: 'start_day' });
    await runtime.component.sync();
    assert.equal(runtime.component.conflicts, 1);
    assert.deepEqual(sounds, []);
    assert.equal(runtime.component.clockFeedback, null);
});

test('BFCache return reboots the same account securely without reloading or losing form state', async t => {
    const runtime = await captureRuntime(t);
    const { component, windowLike, metas } = runtime;
    component.title = 'Unsubmitted title';
    component.context = 'training';
    component.trainingId = '7';
    component.startDialogOpen = true;
    windowLike.RailtimeAppLifecycle = { recover: async () => { metas['csrf-token'].content = 'resumed-csrf'; runtime.emit('ready'); return true; } };
    windowLike.dispatchEvent(new Event('pagehide'));
    assert.equal(component.key, null);
    assert.equal(component.ready, false);
    const pageshow = new Event('pageshow');
    pageshow.persisted = true;
    windowLike.dispatchEvent(pageshow);
    await component._bootstrap;
    assert.equal(component.ready, true);
    assert.equal(runtime.calls.length, 2);
    assert.equal(runtime.calls.at(-1).csrf, 'resumed-csrf');
    assert.equal(runtime.syncs(), 2);
    assert.equal(runtime.reloads(), 0);
    assert.equal(component.title, 'Unsubmitted title');
    assert.equal(component.context, 'training');
    assert.equal(component.trainingId, '7');
    assert.equal(component.startDialogOpen, true);
    assert.deepEqual([...runtime.storage.values()], ['device-one']);
});

test('offline BFCache return keeps encrypted events and waits for authorized online recovery', async t => {
    const runtime = await captureRuntime(t);
    const event = { action: 'start', entry_capture_id: 'one', event_key: 'one', sequence: 1, title: 'Offline draft', occurred_at: '2026-10-12T08:00:00Z' };
    runtime.rows.push({ ...await encryptCapture(runtime.key, event), id: 'one', sequence: 1, scope: '1:device-one', status: 'pending' });
    runtime.windowLike.dispatchEvent(new Event('pagehide'));
    runtime.browserNavigator.onLine = false;
    await runtime.component.resume();
    assert.equal(runtime.component.key, null);
    assert.equal(runtime.component.ready, false);
    assert.equal(runtime.calls.length, 1);
    assert.equal(runtime.rows.length, 1);
    assert.equal(runtime.reloads(), 0);
    runtime.browserNavigator.onLine = true;
    await runtime.component.resume();
    assert.equal(runtime.component.ready, true);
    assert.equal(runtime.component.active.title, 'Offline draft');
});

test('recovery refuses another account or changed account binding before restoring or replaying outbox', async t => {
    const runtime = await captureRuntime(t);
    runtime.windowLike.dispatchEvent(new Event('pagehide'));
    runtime.emit('ready', 'other-account');
    assert.equal(runtime.calls.length, 1);
    assert.equal(runtime.component.key, null);
    runtime.actor(2);
    runtime.emit('ready');
    await runtime.component._bootstrap;
    assert.equal(runtime.calls.length, 2);
    assert.equal(runtime.syncs(), 1);
    assert.equal(runtime.component.ready, false);
    assert.equal(runtime.component.key, null);
    assert.match(runtime.component.error, /Sitzung geändert/);
    assert.equal(runtime.calls.some(call => call.url === '/capture/sync'), false);
});

test('pagehide and destroy invalidate an in-flight key bootstrap and late responses cannot restore readiness', async t => {
    const runtime = await captureRuntime(t);
    runtime.component.clearKey();
    let release;
    runtime.respond(() => new Promise(resolve => { release = resolve; }));
    const pending = runtime.component.bootstrap();
    await new Promise(resolve => setImmediate(resolve));
    runtime.windowLike.dispatchEvent(new Event('pagehide'));
    runtime.component.destroy();
    release(runtime.response({ actor_id: 1, device_id: 'device-one', key: Buffer.alloc(32, 7).toString('base64'), active: null, last_sequence: 0 }));
    await pending;
    assert.equal(runtime.component.ready, false);
    assert.equal(runtime.component.key, null);
    assert.equal(runtime.syncs(), 1);
    runtime.emit('ready');
    assert.equal(runtime.calls.length, 2);
});

test('authorized resume sends the existing encrypted owned outbox exactly once', async t => {
    const runtime = await captureRuntime(t, { realSync: true });
    const event = { action: 'start', entry_capture_id: 'entry-one', event_key: 'event-one', sequence: 1, revision: 0,
        title: 'Previously captured', occurred_at: '2026-10-12T08:00:00Z', timezone: 'Europe/Berlin' };
    await runtime.store.append({ ...await encryptCapture(runtime.key, event), id: event.event_key, sequence: 1, scope: '1:device-one', status: 'pending' });
    runtime.windowLike.dispatchEvent(new Event('pagehide'));
    const first = runtime.component.bootstrap();
    const second = runtime.component.bootstrap();
    assert.equal(first, second);
    await first;
    assert.equal(runtime.component.ready, true);
    assert.equal(runtime.component.active.title, 'Previously captured');
    assert.equal(runtime.rows.length, 0);
    const submissions = runtime.calls.filter(call => call.url === '/capture/sync');
    assert.equal(submissions.length, 1);
    assert.deepEqual(submissions[0].payload.events, [event]);
    runtime.emit('session-required');
    assert.equal(runtime.component.ready, false);
    assert.equal(runtime.component.key, null);
    await runtime.component.capture({ action: 'stop' });
    assert.equal(runtime.calls.filter(call => call.url === '/capture/sync').length, 1);
});

test('an interrupted old sync cannot use a newly bootstrapped key or publish stale state', async t => {
    const runtime = await captureRuntime(t, { realSync: true });
    const event = { action: 'start', entry_capture_id: 'entry-race', event_key: 'event-race', sequence: 1, revision: 0,
        title: 'Before suspension', occurred_at: '2026-10-12T08:00:00Z', timezone: 'Europe/Berlin' };
    await runtime.store.append({ ...await encryptCapture(runtime.key, event), id: event.event_key, sequence: 1, scope: '1:device-one', status: 'pending' });
    const readRows = runtime.store.rows;
    let reads = 0;
    let release;
    runtime.store.rows = async scope => {
        if (++reads === 2) await new Promise(resolve => { release = resolve; });
        return readRows(scope);
    };
    const oldSync = runtime.component.sync();
    for (let spin = 0; !release && spin < 30; spin++) await new Promise(resolve => setImmediate(resolve));
    assert.equal(typeof release, 'function');
    runtime.windowLike.dispatchEvent(new Event('pagehide'));
    const resumedGeneration = runtime.component._generation;
    const resumed = runtime.component.bootstrap();
    for (let spin = 0; !runtime.component.key && spin < 30; spin++) await new Promise(resolve => setImmediate(resolve));
    assert.ok(runtime.component.key);
    assert.equal(runtime.component.ready, false);
    release();
    await oldSync;
    await resumed;
    const submissions = runtime.calls.filter(call => call.url === '/capture/sync');
    assert.equal(submissions.length, 1);
    assert.equal(submissions[0].ready, true);
    assert.equal(submissions[0].generation, resumedGeneration);
    assert.equal(runtime.component.ready, true);
    assert.equal(runtime.component.syncing, false);
    assert.equal(runtime.component.active.title, 'Before suspension');
    assert.equal(runtime.rows.length, 0);
});
