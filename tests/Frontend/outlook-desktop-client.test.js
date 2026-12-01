import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import vm from 'node:vm';
import { parseHTML } from 'linkedom';
import * as desktopClient from '../../resources/js/outlook-addin/desktop-client-view.js';
import * as preferencesView from '../../resources/js/outlook-addin/automatic-preferences-view.js';
import * as optionsView from '../../resources/js/outlook-addin/account-options-view.js';
import { isMobileComposeHost } from '../../resources/js/outlook-addin/compose-template.js';

const {
    DESKTOP_PAIRING_STORAGE_KEY, normalizeDesktopClientState, normalizePairingRequest, normalizePairingResult,
    createDesktopPairingStore, createDesktopClientSession, bindDesktopClientView, startDesktopClientArea,
} = desktopClient;

const own = 'employee@company.test';
const other = 'other@company.test';
const STATE_URL = 'https://app.company.test/api/outlook-addin/desktop-client';
const PAIRINGS_URL = 'https://app.company.test/api/outlook-addin/desktop-client/pairings';
const SETUP_URL = 'https://app.company.test/api/outlook-addin/desktop-client/setup';
const INSTALL_URL = 'https://app.company.test/railtime-app/download';
const PAIRING_ID = '6f1c2d3e-4b5a-4c6d-8e7f-0a1b2c3d4e5f';
const CONFIRM_URL = 'https://app.company.test/outlook-addin/geraet-koppeln/synthetic-nonce';
const KEY = `rtop_${'A'.repeat(40)}_-9`;
const SETUP_PAGE = `https://app.company.test/railtime-app/outlook/${PAIRING_ID}/setup#${'Z'.repeat(43)}`;
const OTHER_KEY = `rtop_${'b'.repeat(43)}`;
const fail = code => Object.assign(new Error(code), { code });
const tick = async () => { for (let i = 0; i < 80; i++) await Promise.resolve(); };
const state = (values = {}) => ({ schema: 1, account: 'installed', thisPc: 'unknown', deviceName: null, running: false,
    installUrl: INSTALL_URL, pairingAvailable: true, ...values });

function memoryStorage(entries = {}) {
    const map = new Map(Object.entries(entries));
    return { map, getItem: key => (map.has(key) ? map.get(key) : null), setItem: (key, value) => map.set(key, String(value)),
        removeItem: key => map.delete(key) };
}

function fakeClock(start = Date.parse('2026-11-27T10:00:00Z')) {
    const own = { now: start, timers: [], sequence: 0 };
    return {
        now: () => own.now,
        schedule: (callback, delay) => { own.sequence += 1; own.timers.push({ id: own.sequence, at: own.now + delay, callback }); return own.sequence; },
        cancel: (id) => { own.timers = own.timers.filter(timer => timer.id !== id); },
        pending: () => own.timers.length,
        async advance(ms) {
            own.now += ms;
            const due = own.timers.filter(timer => timer.at <= own.now);
            own.timers = own.timers.filter(timer => timer.at > own.now);
            due.forEach(timer => timer.callback());
            await tick();
        },
    };
}

function fakeServer(clock, values = {}) {
    const server = { requests: [], desktopClient: state(values), loadError: null, startError: null, pollQueue: [], authenticate: [] };
    server.request = async (url, options) => {
        server.requests.push({ url, options });
        if (url === STATE_URL) {
            if (server.loadError) throw server.loadError;
            return { desktopClient: typeof server.desktopClient === 'function' ? server.desktopClient(options) : server.desktopClient };
        }
        if (url === PAIRINGS_URL && options.method === 'POST') {
            if (server.startError) throw server.startError;
            return { pairing: { id: PAIRING_ID, url: CONFIRM_URL, expiresAt: new Date(clock.now() + 120000).toISOString(), pollAfterMs: 2500 } };
        }
        if (url === SETUP_URL && options.method === 'POST') {
            return { pairing: { id: PAIRING_ID, kind: 'setup', url: SETUP_PAGE, pairingKey: KEY,
                expiresAt: new Date(clock.now() + 1200000).toISOString(), pollAfterMs: 5000 } };
        }
        if (url === `${PAIRINGS_URL}/${PAIRING_ID}`) {
            const next = server.pollQueue.length ? server.pollQueue.shift() : { state: 'pending' };
            if (next instanceof Error) throw next;
            return { pairing: next };
        }
        throw fail('HTTP_404');
    };
    return server;
}

const blade = await readFile(new URL('../../resources/views/outlook-addin/taskpane.blade.php', import.meta.url), 'utf8');
const sectionStart = blade.indexOf('<section class="settings-card desktop-client"');
const sectionMarkup = blade.slice(sectionStart, blade.indexOf('</section>', sectionStart) + '</section>'.length);

function area({ values = {}, storage = memoryStorage(), mailbox = own, mobile = false, endpoints,
    installUrl = INSTALL_URL, openBrowserWindow } = {}) {
    const { document, window } = parseHTML(`<html><body><main>${sectionMarkup}</main></body></html>`);
    const clock = fakeClock();
    const server = fakeServer(clock, values);
    const context = { mailbox };
    const view = startDesktopClientArea(document, {
        endpoints: endpoints === undefined ? { state: STATE_URL, pairings: PAIRINGS_URL, setup: SETUP_URL } : endpoints,
        installUrl, openBrowserWindow, readMailbox: () => context.mailbox,
        authenticate: async (allowPopup) => { server.authenticate.push(allowPopup); return 'synthetic-token'; },
        request: server.request, isMobileHost: () => mobile, storage: () => storage,
        now: clock.now, schedule: clock.schedule, cancel: clock.cancel,
    });
    const q = name => document.querySelector(`[data-desktop-client-${name}]`);
    return { document, window, clock, server, storage, view, context, q, region: document.querySelector('[data-outlook-desktop-client]') };
}

const stored = storage => JSON.parse(storage.map.get(DESKTOP_PAIRING_STORAGE_KEY) ?? 'null');

test('Zustand, Kopplungsanfrage und Ergebnis werden streng begrenzt übernommen', () => {
    assert.deepEqual(normalizeDesktopClientState(state({ thisPc: 'paired', deviceName: ' PC-\u0007Werk 3 ', running: true })),
        { account: 'installed', thisPc: 'paired', deviceName: 'PC- Werk 3', running: true, installUrl: INSTALL_URL, pairingAvailable: true });
    assert.equal(normalizeDesktopClientState(state({ deviceName: 'Fremd', running: true })).deviceName, null, 'Name nur bei paired');
    assert.equal(normalizeDesktopClientState(state({ account: 'none', pairingAvailable: true })).pairingAvailable, false);
    assert.equal(normalizeDesktopClientState(state({ installUrl: 'http://app.company.test/railtime-app' })).installUrl, null);
    for (const bad of [null, [], { ...state(), schema: 2 }, state({ account: 'maybe' }), state({ thisPc: 'gone' })]) {
        assert.equal(normalizeDesktopClientState(bad), null);
    }
    const now = Date.parse('2026-11-27T10:00:00Z');
    const request = normalizePairingRequest({ id: PAIRING_ID, url: CONFIRM_URL, expiresAt: '2026-11-27T10:02:00Z', pollAfterMs: 2500 }, now);
    assert.deepEqual(request, { id: PAIRING_ID, url: CONFIRM_URL, pollAfterMs: 2500, deadline: now + 120000 });
    assert.equal(normalizePairingRequest({ id: PAIRING_ID, url: CONFIRM_URL, expiresAt: '2026-11-27T09:00:00Z', pollAfterMs: 50 }, now).deadline,
        now + 120000, 'falsch gehende PC-Uhr beendet die Anfrage nicht sofort');
    assert.equal(normalizePairingRequest({ id: PAIRING_ID, url: CONFIRM_URL, pollAfterMs: 50 }, now).pollAfterMs, 1000);
    assert.equal(normalizePairingRequest({ id: PAIRING_ID, url: 'javascript:alert(1)' }, now), null);
    assert.equal(normalizePairingRequest({ id: '../1', url: CONFIRM_URL }, now), null);
    assert.deepEqual(normalizePairingResult({ state: 'paired', pairingKey: KEY, deviceName: 'PC-1' }), { state: 'paired', pairingKey: KEY, deviceName: 'PC-1' });
    assert.equal(normalizePairingResult({ state: 'paired', pairingKey: 'rtop_kurz' }).pairingKey, null);
    assert.equal(normalizePairingResult({ state: 'pending', pairingKey: KEY }).pairingKey, null);
    assert.equal(normalizePairingResult({ state: 'done' }), null);
});

test('Speicher gilt nur für das eigene Postfach und übersteht fehlenden oder werfenden localStorage', () => {
    const storage = memoryStorage();
    const store = createDesktopPairingStore(() => storage);
    assert.equal(store.write(own, KEY), true);
    assert.deepEqual(stored(storage), { mailbox: own, key: KEY });
    assert.equal(store.read(own), KEY);
    assert.equal(store.read(other), null);
    store.clear(other);
    assert.equal(store.read(own), KEY, 'fremdes Postfach löscht nichts');
    store.clear(own);
    assert.equal(storage.map.size, 0);
    assert.equal(store.write(own, 'rtop_falsch'), false);
    storage.setItem(DESKTOP_PAIRING_STORAGE_KEY, '{kaputt');
    assert.equal(store.read(own), null);
    store.clear(own);
    assert.equal(storage.map.size, 0, 'unlesbarer Eintrag wird entfernt');
    const throwing = { getItem() { throw new Error('denied'); }, setItem() { throw new Error('quota'); }, removeItem() { throw new Error('denied'); } };
    for (const resolver of [() => throwing, () => { throw new Error('SecurityError'); }, () => undefined, null]) {
        const broken = createDesktopPairingStore(resolver);
        assert.equal(broken.read(own), null);
        assert.equal(broken.write(own, KEY), false);
        assert.doesNotThrow(() => broken.clear(own));
    }
});

test('Sitzung sendet nur Kontoeinstellungs-Kopfzeilen und den Schlüssel nur für das passende Postfach', async () => {
    const clock = fakeClock();
    const server = fakeServer(clock);
    const storage = memoryStorage({ [DESKTOP_PAIRING_STORAGE_KEY]: JSON.stringify({ mailbox: other, key: OTHER_KEY }) });
    let mailbox = own;
    const session = createDesktopClientSession({ readMailbox: () => mailbox, authenticate: async () => 'synthetic-token',
        request: server.request, endpoints: { state: STATE_URL, pairings: PAIRINGS_URL },
        store: createDesktopPairingStore(() => storage), now: clock.now });
    await session.load();
    const get = server.requests[0].options;
    assert.equal(get.method, 'GET');
    assert.equal(get.credentials, 'omit');
    assert.equal(get.cache, 'no-store');
    assert.equal(get.body, undefined);
    assert.deepEqual(get.headers, { Accept: 'application/json', Authorization: 'Bearer synthetic-token',
        'X-RailTime-Outlook-Context': 'account-settings', 'X-RailTime-Compose-Contract': 'native-signature-v1',
        'X-RailTime-Outlook-Mailbox': own });
    storage.setItem(DESKTOP_PAIRING_STORAGE_KEY, JSON.stringify({ mailbox: own, key: KEY }));
    await session.load();
    assert.equal(server.requests[1].options.headers['X-RailTime-Desktop-Pairing'], KEY);

    const pairing = await session.requestPairing();
    const post = server.requests[2].options;
    assert.equal(post.method, 'POST');
    assert.equal(post.body, '{}');
    assert.equal(post.headers['Content-Type'], 'application/json');
    assert.equal(post.headers['X-RailTime-Desktop-Pairing'], undefined);
    assert.equal(pairing.account, own);

    server.pollQueue.push({ state: 'paired', pairingKey: OTHER_KEY, deviceName: 'PC-1' });
    const result = await session.pollPairing(pairing);
    assert.equal(server.requests[3].url, `${PAIRINGS_URL}/${PAIRING_ID}`);
    assert.equal(server.requests[3].options.method, 'GET');
    assert.deepEqual(result, { state: 'paired', deviceName: 'PC-1', keyReceived: true, stored: true });
    assert.equal(JSON.stringify(result).includes(OTHER_KEY), false, 'der Schlüssel verlässt die Sitzung nicht');
    assert.deepEqual(stored(storage), { mailbox: own, key: OTHER_KEY });

    mailbox = other;
    server.pollQueue.push({ state: 'paired', pairingKey: KEY });
    const before = server.requests.length;
    await assert.rejects(session.pollPairing(pairing), { code: 'MAILBOX_MISMATCH' });
    assert.equal(server.requests.length, before, 'Postfachwechsel: keine Abfrage für das alte Konto');
    assert.deepEqual(stored(storage), { mailbox: own, key: OTHER_KEY });

    assert.throws(() => createDesktopClientSession({ readMailbox: () => own, authenticate: async () => 't', request: server.request,
        endpoints: { state: 'http://app.company.test/x', pairings: PAIRINGS_URL } }), { code: 'DESKTOP_CLIENT_UNAVAILABLE' });
});

test('revoked löscht den lokalen Schlüssel; ein später Postfachwechsel verwirft die Antwort', async () => {
    const clock = fakeClock();
    const server = fakeServer(clock, { thisPc: 'revoked' });
    const storage = memoryStorage({ [DESKTOP_PAIRING_STORAGE_KEY]: JSON.stringify({ mailbox: own, key: KEY }) });
    let mailbox = own;
    let release;
    const session = createDesktopClientSession({ readMailbox: () => mailbox, authenticate: async () => 'synthetic-token',
        request: (url, options) => (release ? new Promise(resolve => { const finish = release; release = null; finish(() => resolve(server.request(url, options))); }) : server.request(url, options)),
        endpoints: { state: STATE_URL, pairings: PAIRINGS_URL }, store: createDesktopPairingStore(() => storage) });
    const result = await session.load();
    assert.equal(result.thisPc, 'revoked');
    assert.equal(server.requests[0].options.headers['X-RailTime-Desktop-Pairing'], KEY);
    assert.equal(storage.map.has(DESKTOP_PAIRING_STORAGE_KEY), false);

    let resume;
    release = (go) => { resume = go; };
    const pending = session.load();
    await tick();
    mailbox = other;
    resume();
    await assert.rejects(pending, { code: 'MAILBOX_MISMATCH' });
});

test('Windows-Setup ist vor dem ersten Statusabruf und für ein Konto ohne App verfügbar', async () => {
    const h = area({ values: { account: 'none', pairingAvailable: false, installUrl: 'https://downloads.company.test/railtime-app' } });
    assert.equal(h.region.hidden, false);
    assert.equal(h.q('install').hidden, false, 'Download ist unabhängig von der Kontoprüfung');
    assert.equal(h.server.requests.length, 0, 'gelesen wird erst nach der Kontoprüfung');
    await h.view.refresh();
    assert.equal(h.region.hidden, false);
    assert.equal(h.region.dataset.state, 'install');
    assert.equal(h.q('status').textContent, 'Für dein Konto ist noch keine RailTime-App eingerichtet.');
    assert.equal(h.q('status').getAttribute('role'), 'status');
    const install = h.q('install');
    assert.equal(install.hidden, false);
    assert.equal(install.getAttribute('href'), INSTALL_URL);
    assert.equal(install.getAttribute('target'), '_blank');
    assert.equal(install.getAttribute('rel'), 'noopener noreferrer');
    assert.match(install.textContent, /Windows-Setup herunterladen ↗/);
    assert.equal(h.q('install-help').hidden, false);
    assert.equal(h.q('refresh').hidden, false);
    assert.equal(h.q('pair').hidden, true);
    assert.equal(h.q('forget').hidden, true);
    assert.equal(h.q('pending').hidden, true);
    assert.deepEqual(h.server.authenticate, [false], 'nie ein Anmeldefenster');
});

test('nach dem Setup lassen sich Status und Kopplung erneut aufrufen, auch bei einer App auf einem anderen PC', async () => {
    const h = area({ values: { account: 'none', pairingAvailable: false } });
    await h.view.refresh();
    assert.equal(h.q('pair').hidden, true);

    h.server.desktopClient = state({ account: 'running' });
    h.q('refresh').click();
    await tick();
    assert.equal(h.region.dataset.state, 'pair');
    assert.equal(h.q('install').hidden, false);
    assert.equal(h.q('pair').hidden, false);
    assert.deepEqual(h.server.authenticate, [false, true]);
});

test('wenn Outlook den Browser nicht öffnet, bleibt der normale Downloadlink nutzbar', () => {
    for (const openBrowserWindow of [undefined, () => { throw Error('Unavailable'); }]) {
        const h = area({ openBrowserWindow });
        const event = new h.window.Event('click', { bubbles: true, cancelable: true });
        h.q('install').dispatchEvent(event);
        assert.equal(event.defaultPrevented, false);
        assert.equal(h.q('install').href, INSTALL_URL);
    }
});

test('Outlook startet die Einrichtung mit demselben Konto und zeigt die Verbindung automatisch an', async () => {
    const opened = [];
    const h = area({ openBrowserWindow: url => { opened.push(url); return true; } });
    h.server.desktopClient = state({ account: 'none', setupAvailable: true, pairingAvailable: false });
    await h.view.refresh();
    assert.match(h.q('install').textContent, /Mit Outlook einrichten/);
    assert.equal(h.q('refresh').hidden, true);

    h.q('install').click();
    await tick();
    assert.deepEqual(opened, [SETUP_PAGE]);
    assert.deepEqual(stored(h.storage), { mailbox: own, key: KEY });
    assert.equal(h.region.dataset.state, 'pairing');
    assert.match(h.q('status').textContent, /automatisch/);
    assert.equal(h.server.requests.find(request => request.url === SETUP_URL).options.headers['X-RailTime-Outlook-Mailbox'], own);

    h.server.desktopClient = state({ account: 'running', thisPc: 'paired', running: true,
        deviceName: 'Der verbundene PC', setupAvailable: true });
    h.server.pollQueue.push({ state: 'paired', deviceName: 'Der verbundene PC' });
    await h.clock.advance(5000);
    assert.equal(h.region.dataset.state, 'paired');
    assert.equal(h.q('status').textContent, 'Der verbundene PC ist mit Outlook gekoppelt.');
    assert.equal(h.q('refresh').hidden, true);
});

test('Koppeln: Bestätigungslink, Abfrage bis paired, Schlüssel speichern und Zustand neu lesen', async () => {
    const h = area();
    h.server.desktopClient = options => options.headers['X-RailTime-Desktop-Pairing'] === KEY
        ? state({ account: 'running', thisPc: 'paired', deviceName: 'PC-WERK-07', running: true }) : state({ account: 'running' });
    await h.view.refresh();
    assert.equal(h.region.dataset.state, 'pair');
    assert.match(h.q('status').textContent, /auf diesem PC bereits eingerichtet/);
    const pair = h.q('pair');
    assert.equal(pair.hidden, false);
    assert.equal(pair.textContent, 'Diesen PC koppeln');

    pair.click();
    await tick();
    assert.equal(h.region.dataset.state, 'pairing');
    const confirm = h.q('confirm');
    assert.equal(h.q('pending').hidden, false);
    assert.equal(confirm.getAttribute('href'), CONFIRM_URL);
    assert.equal(confirm.getAttribute('target'), '_blank');
    assert.equal(confirm.getAttribute('rel'), 'noopener noreferrer');
    assert.match(confirm.textContent, /In der RailTime-App bestätigen ↗/);
    assert.match(h.q('pending').textContent, /Gilt 2 Minuten/);
    assert.equal(pair.hidden, true);
    assert.equal(h.clock.pending(), 1, 'eine Abfrage geplant');

    h.server.pollQueue.push({ state: 'pending' }, { state: 'paired', pairingKey: KEY, deviceName: 'PC-WERK-07' });
    await h.clock.advance(2500);
    assert.equal(h.region.dataset.state, 'pairing');
    await h.clock.advance(2500);
    assert.deepEqual(stored(h.storage), { mailbox: own, key: KEY });
    assert.equal(h.region.dataset.state, 'paired');
    assert.equal(h.q('status').textContent, 'PC-WERK-07 ist mit Outlook gekoppelt.');
    assert.equal(h.q('install').hidden, true);
    assert.equal(h.q('running').textContent, 'App läuft');
    assert.equal(h.q('running').hidden, false);
    assert.equal(h.q('forget').hidden, false);
    const last = h.server.requests.at(-1);
    assert.equal(last.url, STATE_URL);
    assert.equal(last.options.headers['X-RailTime-Desktop-Pairing'], KEY);
    assert.equal(h.clock.pending(), 0, 'Abfrage beendet');
    assert.equal(h.q('feedback').textContent, '');
});

test('abgelehnte und abgelaufene Kopplung erklären sich ruhig und bieten den Knopf erneut an', async () => {
    for (const [result, sentence] of [[{ state: 'rejected' }, /abgelehnt/], [{ state: 'expired' }, /abgelaufen/]]) {
        const h = area();
        await h.view.refresh();
        h.q('pair').click();
        await tick();
        h.server.pollQueue.push(result);
        await h.clock.advance(2500);
        assert.equal(h.region.dataset.state, 'pair');
        assert.equal(h.q('pair').hidden, false);
        assert.equal(h.q('pending').hidden, true);
        assert.match(h.q('feedback').textContent, sentence);
        assert.equal(h.q('feedback').getAttribute('role'), 'status');
        assert.equal(h.storage.map.size, 0);
        assert.equal(h.clock.pending(), 0);
    }
});

test('Abfrage endet an expiresAt ohne weitere Anfrage und pausiert bei verborgenem Fenster', async () => {
    const h = area();
    await h.view.refresh();
    h.q('pair').click();
    await tick();
    const pollCount = () => h.server.requests.filter(request => request.url.endsWith(PAIRING_ID)).length;
    let visibility = 'hidden';
    Object.defineProperty(h.document, 'visibilityState', { configurable: true, get: () => visibility });
    h.document.dispatchEvent(new h.window.Event('visibilitychange'));
    assert.equal(h.clock.pending(), 0, 'verborgen: keine Abfrage geplant');
    await h.clock.advance(10000);
    assert.equal(pollCount(), 0);
    visibility = 'visible';
    h.document.dispatchEvent(new h.window.Event('visibilitychange'));
    await h.clock.advance(0);
    assert.equal(pollCount(), 1, 'sichtbar: Abfrage läuft weiter');
    for (let i = 0; i < 60; i++) await h.clock.advance(2500);
    const total = pollCount();
    // 120 s Gültigkeit, davon 10 s verborgen, Abstand 2,5 s: höchstens 45 Abfragen.
    assert.ok(total >= 40 && total <= 45, `nach expiresAt keine weiteren Abfragen (${total})`);
    assert.equal(h.region.dataset.state, 'pair');
    assert.match(h.q('feedback').textContent, /abgelaufen/);
    await h.clock.advance(10000);
    assert.equal(pollCount(), total);
});

test('Ablauf während das Fenster verborgen ist, wird beim Zurückkehren ohne Anfrage gemeldet', async () => {
    const h = area();
    await h.view.refresh();
    h.q('pair').click();
    await tick();
    let visibility = 'hidden';
    Object.defineProperty(h.document, 'visibilityState', { configurable: true, get: () => visibility });
    h.document.dispatchEvent(new h.window.Event('visibilitychange'));
    await h.clock.advance(121000);
    visibility = 'visible';
    h.document.dispatchEvent(new h.window.Event('visibilitychange'));
    await tick();
    assert.equal(h.server.requests.filter(request => request.url.endsWith(PAIRING_ID)).length, 0);
    assert.equal(h.region.dataset.state, 'pair');
    assert.match(h.q('feedback').textContent, /abgelaufen/);
});

test('gekoppelter PC zeigt Namen und Laufzustand; Vergessen löscht nur den lokalen Schlüssel', async () => {
    const storage = memoryStorage({ [DESKTOP_PAIRING_STORAGE_KEY]: JSON.stringify({ mailbox: own, key: KEY }) });
    const h = area({ storage });
    h.server.desktopClient = options => options.headers['X-RailTime-Desktop-Pairing'] === KEY
        ? state({ thisPc: 'paired', deviceName: 'PC-BUERO', running: false }) : state();
    await h.view.refresh();
    assert.equal(h.region.dataset.state, 'paired');
    assert.equal(h.q('status').textContent, 'PC-BUERO ist mit Outlook gekoppelt.');
    assert.equal(h.q('running').textContent, 'App ist gerade nicht gestartet');
    assert.equal(h.q('pair').hidden, true);
    const forget = h.q('forget');
    assert.equal(forget.tagName, 'BUTTON');
    assert.equal(forget.textContent, 'Kopplung auf diesem PC vergessen');
    const before = h.server.requests.length;
    forget.click();
    await tick();
    assert.equal(storage.map.has(DESKTOP_PAIRING_STORAGE_KEY), false);
    assert.equal(h.server.requests.slice(before).every(request => request.url === STATE_URL && request.options.method === 'GET'), true,
        'nur neu lesen, keine Server-Löschung');
    assert.equal(h.server.requests.at(-1).options.headers['X-RailTime-Desktop-Pairing'], undefined);
    assert.equal(h.region.dataset.state, 'pair');
    assert.equal(h.q('pair').hidden, false);
    assert.equal(h.q('running').hidden, true);
    assert.match(h.q('feedback').textContent, /vergessen/);
});

test('revoked entfernt den Schlüssel und bietet Koppeln wie ungekoppelt an', async () => {
    const storage = memoryStorage({ [DESKTOP_PAIRING_STORAGE_KEY]: JSON.stringify({ mailbox: own, key: KEY }) });
    const h = area({ storage, values: { thisPc: 'revoked' } });
    await h.view.refresh();
    assert.equal(storage.map.has(DESKTOP_PAIRING_STORAGE_KEY), false);
    assert.equal(h.region.dataset.state, 'pair');
    assert.equal(h.q('pair').hidden, false);
});

test('Fehler zeigen einen ruhigen Satz ohne Alarm; Knopf bleibt nach gescheitertem Start nutzbar', async () => {
    const h = area();
    h.server.loadError = fail('HTTP_503');
    await h.view.refresh();
    assert.equal(h.region.hidden, false);
    assert.equal(h.region.dataset.state, 'error');
    assert.equal(h.q('feedback').textContent, 'Der Zustand der RailTime-App konnte gerade nicht geprüft werden.');
    assert.equal(h.q('feedback').getAttribute('role'), 'status');
    assert.equal(h.q('feedback').dataset.tone, undefined, 'nicht als Fehler markiert');
    assert.equal(h.q('pair').hidden, true);
    assert.equal(h.q('install').hidden, false);
    assert.equal(h.q('refresh').disabled, false);

    h.server.loadError = null;
    await h.view.refresh();
    assert.equal(h.region.dataset.state, 'pair');
    assert.equal(h.q('feedback').textContent, '');

    h.server.loadError = new TypeError('Failed to fetch');
    await h.view.refresh();
    assert.equal(h.region.dataset.state, 'pair', 'bekannter Zustand bleibt sichtbar');
    assert.match(h.q('feedback').textContent, /nicht aktualisiert/);

    h.server.loadError = null;
    h.server.startError = fail('HTTP_500');
    h.q('pair').click();
    await tick();
    assert.equal(h.region.dataset.state, 'pair');
    assert.equal(h.q('pair').hidden, false);
    assert.equal(h.q('pair').disabled, false);
    assert.match(h.q('feedback').textContent, /nicht gestartet/);
    assert.equal(h.clock.pending(), 0);
});

test('vorübergehende Abfragefehler werden wiederholt, drei in Folge oder 401/404 beenden ruhig', async () => {
    const h = area();
    await h.view.refresh();
    h.q('pair').click();
    await tick();
    h.server.pollQueue.push(new TypeError('Failed to fetch'), fail('HTTP_503'), { state: 'pending' }, fail('REQUEST_TIMEOUT'),
        fail('HTTP_502'), fail('HTTP_500'));
    for (let i = 0; i < 3; i++) await h.clock.advance(2500);
    assert.equal(h.region.dataset.state, 'pairing', 'zwei Fehler, dann pending: läuft weiter');
    for (let i = 0; i < 3; i++) await h.clock.advance(2500);
    assert.equal(h.region.dataset.state, 'pair');
    assert.match(h.q('feedback').textContent, /nicht geprüft/);
    assert.equal(h.clock.pending(), 0);

    for (const [code, sentence] of [['HTTP_401', /nicht geprüft/], ['HTTP_404', /abgelaufen/]]) {
        const next = area();
        await next.view.refresh();
        next.q('pair').click();
        await tick();
        next.server.pollQueue.push(fail(code));
        await next.clock.advance(2500);
        assert.equal(next.region.dataset.state, 'pair', code);
        assert.match(next.q('feedback').textContent, sentence);
        assert.equal(next.clock.pending(), 0);
    }
});

test('paired ohne Schlüssel speichert nichts und liest neu; fehlender Speicher wird erklärt', async () => {
    const h = area();
    await h.view.refresh();
    h.q('pair').click();
    await tick();
    h.server.pollQueue.push({ state: 'paired', deviceName: 'PC-1' });
    await h.clock.advance(2500);
    assert.equal(h.storage.map.size, 0);
    assert.equal(h.server.requests.at(-1).url, STATE_URL);
    assert.equal(h.region.dataset.state, 'pair');
    assert.match(h.q('feedback').textContent, /anderen Outlook-Fenster/);

    const broken = { getItem: () => null, setItem() { throw new Error('quota'); }, removeItem() {} };
    const n = area({ storage: broken });
    await n.view.refresh();
    n.q('pair').click();
    await tick();
    n.server.pollQueue.push({ state: 'paired', pairingKey: KEY, deviceName: 'PC-1' });
    await n.clock.advance(2500);
    assert.equal(n.region.dataset.state, 'pair');
    assert.match(n.q('feedback').textContent, /nicht gespeichert/);
});

test('ohne Adressen oder auf Mobilgeräten bleibt der Bereich verborgen und es wird nichts angefragt', async () => {
    for (const options of [{ endpoints: null }, { endpoints: { state: STATE_URL } }, { installUrl: null },
        { installUrl: 'https://another-origin.example/railtime-app/download' },
        { endpoints: { state: 'http://app.company.test/x', pairings: PAIRINGS_URL } }, { mobile: true }]) {
        const h = area(options);
        assert.equal(h.view, null);
        assert.equal(h.region.hidden, true);
        assert.equal(h.server.requests.length, 0);
    }
    const { document } = parseHTML('<html><body><main></main></body></html>');
    assert.equal(startDesktopClientArea(document, { endpoints: { state: STATE_URL, pairings: PAIRINGS_URL }, installUrl: INSTALL_URL }), null);
    const unbound = bindDesktopClientView(document, { session: {} });
    await unbound.refresh();
    assert.equal(unbound.state(), 'hidden');
});

test('Blade: eigene, verborgene Karte nur im Kontoeinstellungs-Modus mit Statusregionen und sicheren Links', () => {
    assert.ok(sectionStart > 0);
    assert.equal((blade.match(/data-outlook-desktop-client\b/g) || []).length, 1);
    const settingsIf = blade.lastIndexOf('@if ($accountSettingsMode)', sectionStart);
    const settingsEnd = blade.indexOf('@endif', sectionStart);
    assert.ok(settingsIf > blade.indexOf('</section>', blade.indexOf('id="outlook-settings-heading"')), 'unterhalb der bestehenden Einstellungen');
    assert.ok(settingsEnd > sectionStart && !blade.slice(settingsIf, sectionStart).includes('@endif'), 'nur im Kontoeinstellungs-Modus');
    const { document } = parseHTML(sectionMarkup);
    const region = document.querySelector('[data-outlook-desktop-client]');
    assert.equal(region.hidden, true);
    assert.equal(document.querySelector('#outlook-desktop-client-heading').textContent, 'RailTime-App auf diesem PC');
    for (const name of ['status', 'feedback']) {
        const element = document.querySelector(`[data-desktop-client-${name}]`);
        assert.equal(element.getAttribute('role'), 'status');
        assert.equal(element.getAttribute('aria-live'), 'polite');
    }
    for (const link of document.querySelectorAll('a')) {
        assert.equal(link.getAttribute('target'), '_blank');
        assert.equal(link.getAttribute('rel'), 'noopener noreferrer');
        assert.equal(link.hasAttribute('href'), false, 'Adresse setzt erst das Skript');
    }
    assert.doesNotMatch(sectionMarkup, /style=|onclick=|<script/);
    assert.doesNotMatch(blade, /RailTime installieren|RailTime öffnen|data-outlook-dialog-open/);
});

const source = await readFile(new URL('../../resources/js/outlook-addin/taskpane.js', import.meta.url), 'utf8');
async function taskpaneHarness({ desktop = true, platform = 'PC', invalidDesktop = false,
    preferencesUnavailable = false, storage = memoryStorage() } = {}) {
    const bladeSettings = `<p data-outlook-settings-status></p><button data-outlook-settings-connect disabled>Connect</button>
        <a data-outlook-profile-settings href="https://app.company.test/user/profile?tab=outlook">Profile</a>
        <section data-outlook-automatic-region><p data-automatic-account></p><p data-automatic-feedback></p>
        ${['newMessages', 'replies'].flatMap(group => ['signature', 'template'].map(field => `<input disabled type="checkbox" data-automatic-setting data-automatic-group="${group}" data-automatic-field="${field}">`)).join('')}
        </section>${sectionMarkup}`;
    const { document, window } = parseHTML(`<html><head><meta name="railtime-outlook-config-url" content="https://app.company.test/outlook-addin/config.json"></head><body>
        <main data-outlook-addin-taskpane data-outlook-context="settings" aria-busy="true">${bladeSettings}</main></body></html>`);
    const state_ = { requests: [], openedWindows: [], messageTouches: 0 };
    const received = new Proxy({}, { get() { state_.messageTouches++; throw Error('Selected message must stay opaque'); } });
    const mailbox = { userProfile: { emailAddress: own }, diagnostics: { hostName: platform === 'iOS' ? 'OutlookIOS' : 'Outlook' },
        get item() { state_.messageTouches++; return received; } };
    const ui = { openBrowserWindow(url) { assert.equal(this, ui); state_.openedWindows.push(url); } };
    const office = { HostType: { Outlook: 'Outlook' }, context: { platform, mailbox, ui, requirements: { isSetSupported: () => true } },
        onReady(callback) { callback({ host: 'Outlook' }); } };
    class InteractionRequiredAuthError extends Error {}
    const binding = { schema: 1, mailboxAddress: own, senderAddress: own, allowedSenderAddresses: [own] };
    const config = { ready: true, marker: 'RT-SIGNATURE-MANAGED-V1', auth: { clientId: 'synthetic-client',
        authority: 'https://login.microsoftonline.com/synthetic-tenant', scopes: ['api://test/identity'] },
        endpoints: { bootstrap: 'https://app.company.test/api/outlook-addin/bootstrap',
            accountPreferences: 'https://app.company.test/api/outlook-addin/account-preferences',
            ...(desktop ? { desktopClient: invalidDesktop ? 'http://app.company.test/api/outlook-addin/desktop-client' : STATE_URL,
                desktopClientPairings: PAIRINGS_URL } : {}) },
        urls: { profileSettings: 'https://app.company.test/user/profile?tab=outlook', ...(desktop ? { desktopClientInstall: INSTALL_URL } : {}) } };
    const context = vm.createContext({ ...preferencesView, ...optionsView, startDesktopClientArea, isMobileComposeHost,
        document, window, Office: office, localStorage: storage,
        URL, URLSearchParams, AbortController, setTimeout, clearTimeout, console,
        location: { search: '' }, InteractionRequiredAuthError,
        createNestablePublicClientApplication: async () => ({ getAllAccounts: () => [],
            acquireTokenSilent: async () => ({ accessToken: 'synthetic-token' }),
            acquireTokenPopup: async () => ({ accessToken: 'synthetic-token' }) }),
        fetch: async (url, options) => {
            state_.requests.push({ url, options });
            if (String(url).includes('/bootstrap')) throw Error('No compose bootstrap in account settings');
            if (url === STATE_URL) return { ok: true, json: async () => ({ desktopClient: state({ account: 'none', pairingAvailable: false }) }) };
            if (String(url).includes('config.json')) return { ok: true, json: async () => config };
            if (preferencesUnavailable) return { ok: false, status: 503 };
            return { ok: true, json: async () => ({ automaticInsertionPreferences: { schema: 2, revision: '1'.repeat(64),
                newMessages: { signature: true, template: false }, replies: { signature: false, template: true } }, binding }) };
        },
    });
    vm.runInContext(source.replace(/^import\s[\s\S]*?\sfrom\s['"][^'"]+['"];\r?$/gm, '').replace(/^export /gm, ''), context);
    for (let i = 0; i < 4; i++) await tick();
    return { state: state_, context, document, window, region: document.querySelector('[data-outlook-desktop-client]') };
}

test('Aufgabenbereich übernimmt die drei optionalen Adressen und zeigt den Bereich nach der Kontoprüfung', async () => {
    const h = await taskpaneHarness();
    const desktop = h.state.requests.find(request => request.url === STATE_URL);
    assert.ok(desktop, 'Zustand wird gelesen');
    assert.equal(desktop.options.credentials, 'omit');
    assert.equal(desktop.options.cache, 'no-store');
    assert.equal(desktop.options.headers['X-RailTime-Outlook-Context'], 'account-settings');
    assert.equal(desktop.options.headers['X-RailTime-Compose-Contract'], 'native-signature-v1');
    assert.equal(desktop.options.headers['X-RailTime-Outlook-Mailbox'], own);
    assert.equal(h.region.hidden, false);
    assert.equal(h.region.dataset.state, 'install');
    assert.equal(h.document.querySelector('[data-desktop-client-install]').getAttribute('href'), INSTALL_URL);
    assert.ok([...h.document.querySelectorAll('[data-automatic-setting]')].every(input => !input.disabled), 'Einstellungen unberührt');
    assert.equal(h.state.messageTouches, 0);
    const config = h.context.validateConfig({ ready: true, marker: 'M', auth: { clientId: 'c', authority: 'https://login.microsoftonline.com/t', scopes: ['s'] },
        endpoints: { bootstrap: 'https://app.company.test/b', desktopClient: STATE_URL, desktopClientPairings: PAIRINGS_URL },
        urls: { desktopClientInstall: INSTALL_URL } });
    assert.equal(config.endpoints.desktopClient, STATE_URL);
    assert.equal(config.endpoints.desktopClientPairings, PAIRINGS_URL);
    assert.equal(config.urls.desktopClientInstall, INSTALL_URL);
});

test('der Klick in Outlook öffnet den geschützten Setup-Link selbst bei ausgefallenen Kontoeinstellungen', async () => {
    const h = await taskpaneHarness({ preferencesUnavailable: true });
    const link = h.document.querySelector('[data-desktop-client-install]');
    assert.equal(h.region.dataset.state, 'setup');
    assert.equal(link.hidden, false);
    const event = new h.window.Event('click', { bubbles: true, cancelable: true });
    link.dispatchEvent(event);
    assert.deepEqual(h.state.openedWindows, [INSTALL_URL]);
    assert.equal(event.defaultPrevented, true);
    assert.equal(h.state.requests.some(request => request.url === INSTALL_URL), false);
    assert.equal(h.state.messageTouches, 0);
});

test('fehlende, ungültige Adressen oder ein mobiles Outlook lassen den Bereich verborgen, ohne die Einstellungen zu stören', async () => {
    for (const options of [{ desktop: false }, { invalidDesktop: true }, { platform: 'iOS' }]) {
        const h = await taskpaneHarness(options);
        assert.equal(h.region.hidden, true, JSON.stringify(options));
        assert.equal(h.state.requests.some(request => String(request.url).includes('desktop-client')), false);
        assert.ok([...h.document.querySelectorAll('[data-automatic-setting]')].every(input => !input.disabled));
        assert.match(h.document.querySelector('[data-outlook-settings-status]').textContent, /Verbunden/);
    }
    const h = await taskpaneHarness({ desktop: false });
    const config = h.context.validateConfig({ ready: true, marker: 'M', auth: { clientId: 'c', authority: 'https://login.microsoftonline.com/t', scopes: ['s'] },
        endpoints: { bootstrap: 'https://app.company.test/b', desktopClient: 'http://unsicher.test/x', desktopClientPairings: '' }, urls: { desktopClientInstall: 'ftp://x' } });
    assert.equal(config.endpoints.desktopClient, null);
    assert.equal(config.endpoints.desktopClientPairings, null);
    assert.equal(config.urls.desktopClientInstall, null);
});
