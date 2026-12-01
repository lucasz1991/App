import assert from 'node:assert/strict';
import test from 'node:test';
import { pageWindow, rowsThatFit, viewportPager } from '../../resources/js/viewport-pager.js';

const deferred = () => {
    let resolve;
    let reject;
    const promise = new Promise((accept, decline) => { resolve = accept; reject = decline; });
    return { promise, resolve, reject };
};

function runtime(t) {
    const names = ['window', 'document', 'ResizeObserver', 'MutationObserver', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle'];
    const descriptors = new Map(names.map(name => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
    const frames = new Map();
    const observers = [];
    const listeners = new Map();
    const fonts = deferred();
    let sequence = 0;
    const state = { desktop: false, gap: 0, frames, observers, listeners, fonts, focused: null };
    class Observer {
        constructor(callback) { this.callback = callback; this.disconnected = false; observers.push(this); }
        observe(element, options) { this.element = element; this.options = options; }
        disconnect() { this.disconnected = true; }
    }
    const replacements = {
        window: {
            addEventListener(name, callback) { listeners.set(name, callback); },
            removeEventListener(name, callback) { if (listeners.get(name) === callback) listeners.delete(name); },
            matchMedia: () => ({ matches: state.desktop }),
        },
        document: { activeElement: null, fonts: { ready: fonts.promise } },
        ResizeObserver: Observer,
        MutationObserver: Observer,
        requestAnimationFrame: callback => { frames.set(++sequence, callback); return sequence; },
        cancelAnimationFrame: id => frames.delete(id),
        getComputedStyle: () => ({ rowGap: `${state.gap}px` }),
    };
    for (const [name, value] of Object.entries(replacements)) Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
    t.after(() => {
        for (const name of names) {
            const descriptor = descriptors.get(name);
            if (descriptor) Object.defineProperty(globalThis, name, descriptor); else delete globalThis[name];
        }
    });
    state.flushFrames = () => { const pending = [...frames.values()]; frames.clear(); pending.forEach(callback => callback()); };
    state.focus = (element, options) => { state.focused = { element, options }; document.activeElement = element; };
    return state;
}

function harness(t, { count = 17, height = 216, itemHeight = 68, config = {}, total, serverPage = 1, serverSize = count } = {}) {
    const environment = runtime(t);
    const ticks = [];
    const calls = [];
    let rows = [];
    const list = {};
    const root = {
        dataset: { vpServerPage: String(serverPage), vpServerSize: String(serverSize) },
        contains(target) { return target === this || viewport.contains(target); },
    };
    if (total !== undefined) root.dataset.vpTotal = String(total);
    const viewport = {
        clientHeight: height, scrollTop: 79,
        querySelectorAll: () => rows,
        querySelector: () => list,
        contains(target) { return target === this || target === list || rows.some(row => row.contains(target)); },
        focus(options) { environment.focus(this, options); },
    };
    function replaceRows(size, prefix = 'row') {
        rows = Array.from({ length: size }, (_, index) => {
            const row = {
                id: `${prefix}-${index}`, textContent: `${prefix} ${index}`, hidden: false, height: Array.isArray(itemHeight) ? itemHeight[index] ?? 68 : itemHeight,
                getAttribute(name) { return name === 'wire:key' ? this.id : null; },
                getBoundingClientRect() { return { height: this.hidden ? 0 : this.height }; },
                closest: () => root,
                contains(target) { return target === this || target === this.control; },
                querySelector() { return this.control; },
            };
            row.control = {
                row,
                closest(selector) { return selector === '[data-viewport-item]' ? row : root; },
                focus(options) { environment.focus(this, options); },
            };
            return row;
        });
    }
    replaceRows(count);
    const component = viewportPager({ mobileRows: 3, desktopRows: 5, minHeight: 68, ...config });
    component.$el = root;
    component.$refs = { viewport };
    component.$nextTick = callback => ticks.push(callback);
    component.$wire = { async setPage(...arguments_) { calls.push(arguments_); } };
    return {
        component, root, viewport, calls, environment, replaceRows,
        rows: () => rows,
        visible: () => rows.filter(row => !row.hidden),
        flushTicks() { while (ticks.length) ticks.shift()(); },
    };
}

test('row fitting respects real tallest rows, gaps, configured limits and one-row fallback', () => {
    assert.equal(rowsThatFit([44, 71, 68], 236, 5, 8), 3);
    assert.equal(rowsThatFit([71, 68], 228, 5, 8), 2);
    assert.equal(rowsThatFit([14, 0, NaN, -4], 176, 5), 4);
    assert.equal(rowsThatFit([68, 68], 1000, 3), 3);
    assert.equal(rowsThatFit([120], 20, 3), 1);
    assert.equal(rowsThatFit([], 0, 0), 1);
});

test('collection windows beyond twelve rows expose every page and stop at both boundaries', () => {
    const states = Array.from({ length: 6 }, (_, localPage) => pageWindow({ loaded: 17, localPage, rows: 3 }));
    assert.deepEqual(states.map(state => [state.first, state.last]), [[1, 3], [4, 6], [7, 9], [10, 12], [13, 15], [16, 17]]);
    assert.equal(states[0].previous, false);
    assert.equal(states.at(-1).next, false);
    assert.equal(states.at(-1).previous, true);
    assert.equal(pageWindow({ loaded: 17, localPage: 90, rows: 3 }).localPage, 5);
    assert.deepEqual(pageWindow(), { localPage: 0, pages: 1, offset: 0, first: 0, last: 0, total: 0, previous: false, next: false });
});

test('native paginator windows retain global offsets and the partial final server page', () => {
    const middle = pageWindow({ loaded: 20, total: 45, serverPage: 2, serverSize: 20, localPage: 6, rows: 3 });
    assert.deepEqual([middle.first, middle.last, middle.previous, middle.next], [39, 40, true, true]);
    const final = pageWindow({ loaded: 5, total: 45, serverPage: 3, serverSize: 20, localPage: 1, rows: 3 });
    assert.deepEqual([final.first, final.last, final.previous, final.next], [44, 45, true, false]);
});

test('all seventeen collection rows stay reachable without a server call or trailing next page', async t => {
    const h = harness(t);
    h.component.refresh();
    const visited = [];
    do {
        visited.push(...h.visible().map(row => row.id));
        if (!h.component.range().next) break;
        await h.component.turn(1);
        h.flushTicks();
    } while (visited.length < 30);
    assert.deepEqual(visited, h.rows().map(row => row.id));
    assert.equal(h.component.caption(), '16–17 von 17');
    assert.equal(h.rows().length, 17);
    await h.component.turn(1);
    assert.equal(h.component.caption(), '16–17 von 17');
    for (let index = 0; index < 5; index++) await h.component.turn(-1);
    assert.equal(h.component.caption(), '1–3 von 17');
    await h.component.turn(-1);
    assert.equal(h.component.page, 0);
    assert.deepEqual(h.calls, []);
});

test('nested pager rows do not inflate the outer collection or get hidden by it', t => {
    const h = harness(t, { count: 4 });
    const nested = { hidden: false, closest: () => ({}), getBoundingClientRect: () => ({ height: 900 }) };
    const outer = h.rows();
    h.viewport.querySelectorAll = () => [...outer, nested];
    h.component.refresh();
    assert.equal(h.component.loaded, 4);
    assert.equal(h.component.pageSize, 3);
    assert.equal(nested.hidden, false);
    assert.equal(h.visible().length, 3);
});

test('mobile and desktop fitting preserve the previous page offset when dimensions change', t => {
    const h = harness(t, { height: 340 });
    h.component.refresh();
    h.component.page = 2;
    h.component.paint();
    assert.equal(h.component.range().offset, 6);
    h.environment.desktop = true;
    h.component.refresh();
    assert.equal(h.component.pageSize, 5);
    assert.equal(h.component.range().offset, 5);
    assert.equal(h.visible().some(row => row.id === 'row-6'), true);
    h.viewport.clientHeight = 70;
    h.component.refresh();
    assert.equal(h.component.pageSize, 1);
    assert.equal(h.component.range().offset, 5);
});

test('local paging focuses the first native row control without scrolling the document', async t => {
    const h = harness(t);
    h.component.refresh();
    await h.component.turn(1);
    h.flushTicks();
    assert.equal(h.environment.focused.element, h.rows()[3].control);
    assert.deepEqual(h.environment.focused.options, { preventScroll: true });
    assert.equal(h.viewport.scrollTop, 0);
    h.rows()[6].control = null;
    await h.component.turn(1);
    h.flushTicks();
    assert.equal(h.environment.focused.element, h.viewport);
});

test('a newly filtered or morphed local collection starts on its first page', t => {
    const h = harness(t);
    h.component.refresh();
    h.component.page = 4;
    h.component.paint();
    h.replaceRows(8, 'filtered');
    h.component.refresh();
    assert.equal(h.component.page, 0);
    assert.equal(h.component.caption(), '1–3 von 8');
    assert.deepEqual(h.visible().map(row => row.id), ['filtered-0', 'filtered-1', 'filtered-2']);
});

test('native server pagination loads only after local rows are exhausted and returns to the previous server page end', async t => {
    const h = harness(t, { count: 7, total: 17, serverSize: 7, config: { pageName: 'requestsPage' } });
    h.component.refresh();
    h.component.$wire.setPage = async (page, name) => {
        h.calls.push([page, name]);
        h.root.dataset.vpServerPage = String(page);
        h.replaceRows(page === 3 ? 3 : 7, `server-${page}`);
    };
    await h.component.turn(1);
    await h.component.turn(1);
    assert.equal(h.component.caption(), '7–7 von 17');
    assert.equal(h.calls.length, 0);
    await h.component.turn(1);
    assert.deepEqual(h.calls, [[2, 'requestsPage']]);
    assert.equal(h.component.caption(), '8–10 von 17');
    await h.component.turn(-1);
    assert.deepEqual(h.calls.at(-1), [1, 'requestsPage']);
    assert.equal(h.component.caption(), '7–7 von 17');
    assert.equal(h.component.page, 2);
});

test('server pending blocks duplicate requests and rejection preserves visible rows with a retryable error', async t => {
    const h = harness(t, { count: 3, total: 6, serverSize: 3, config: { pageName: 'timePage' } });
    h.component.refresh();
    let response = deferred();
    h.component.$wire.setPage = (page, name) => { h.calls.push([page, name]); return response.promise; };
    const first = h.component.turn(1);
    assert.equal(h.component.pending, true);
    await h.component.turn(1);
    assert.equal(h.calls.length, 1);
    response.reject(new Error('offline'));
    await first;
    assert.equal(h.component.pending, false);
    assert.match(h.component.error, /erneut versuchen/);
    assert.equal(h.component.caption(), '1–3 von 6');
    assert.equal(h.visible().length, 3);
    response = deferred();
    const retry = h.component.turn(1);
    assert.equal(h.component.error, '');
    h.root.dataset.vpServerPage = '2';
    h.replaceRows(3, 'retry');
    response.resolve();
    await retry;
    h.flushTicks();
    assert.equal(h.component.pending, false);
    assert.equal(h.component.caption(), '4–6 von 6');
    assert.equal(h.component.range().next, false);
});

test('a server page morph observed before the response settles retains the requested previous-page edge', async t => {
    const h = harness(t, { count: 7, total: 21, serverPage: 2, serverSize: 7, config: { pageName: 'calendarPage' } });
    h.component.refresh();
    const response = deferred();
    h.component.$wire.setPage = () => response.promise;
    const request = h.component.turn(-1);
    h.root.dataset.vpServerPage = '1';
    h.replaceRows(7, 'previous');
    h.component.refresh();
    assert.equal(h.component.caption(), '7–7 von 21');
    response.resolve();
    await request;
    assert.equal(h.component.caption(), '7–7 von 21');
});

test('resize, relevant morphs and loaded fonts coalesce; destruction disconnects and cancels stale work', async t => {
    const h = harness(t);
    h.component.init();
    h.flushTicks();
    assert.equal(h.environment.observers.length, 2);
    assert.equal(h.environment.frames.size, 1);
    h.environment.observers[0].callback([]);
    h.environment.observers[1].callback([{ type: 'childList', target: h.viewport }]);
    h.environment.listeners.get('resize')();
    h.environment.fonts.resolve();
    await Promise.resolve();
    assert.equal(h.environment.frames.size, 1);
    h.environment.flushFrames();
    assert.equal(h.component.loaded, 17);
    h.environment.observers[1].callback([{ type: 'childList', target: {} }]);
    assert.equal(h.environment.frames.size, 0);
    h.component.schedule();
    const stale = [...h.environment.frames.values()][0];
    const oldHidden = h.rows().map(row => row.hidden);
    h.component.destroy();
    assert.equal(h.environment.frames.size, 0);
    assert.equal(h.environment.listeners.size, 0);
    assert.equal(h.environment.observers.every(observer => observer.disconnected), true);
    h.replaceRows(2, 'detached');
    stale();
    assert.equal(h.component.loaded, 17);
    assert.deepEqual(oldHidden.slice(0, 3), [false, false, false]);
});

test('a hidden tab does not calculate rows from zero height or change its current page', t => {
    const h = harness(t);
    h.component.refresh();
    h.component.page = 2;
    h.component.paint();
    const visible = h.visible();
    h.viewport.clientHeight = 0;
    h.component.refresh();
    assert.equal(h.component.page, 2);
    assert.deepEqual(h.visible(), visible);
});

test('destroy before queued initialization or font resolution prevents later work', async t => {
    const h = harness(t);
    h.component.init();
    h.component.destroy();
    h.flushTicks();
    h.environment.fonts.resolve();
    await Promise.resolve();
    assert.equal(h.environment.frames.size, 0);
    assert.equal(h.environment.observers.every(observer => observer.disconnected), true);
});

test('a shrinking viewport keeps focus on a visible row or the pager viewport', t => {
    const h = harness(t);
    h.component.refresh();
    h.rows()[2].control.focus({ preventScroll: true });
    h.viewport.clientHeight = 70;
    h.component.refresh();
    h.flushTicks();
    const active = document.activeElement;
    assert.equal(active === h.viewport || h.visible().some(row => row.contains(active)), true, 'Resize must not leave keyboard focus inside a newly hidden row');
});

test('a server response arriving after destruction does not refresh detached rows', async t => {
    const h = harness(t, { count: 3, total: 6, serverSize: 3, config: { pageName: 'latePage' } });
    h.component.refresh();
    const response = deferred();
    h.component.$wire.setPage = () => response.promise;
    const request = h.component.turn(1);
    h.component.destroy();
    h.root.dataset.vpServerPage = '2';
    h.replaceRows(2, 'detached');
    response.resolve();
    await request;
    h.flushTicks();
    assert.equal(h.component.meta.serverPage, 1, 'A destroyed controller must ignore the late server response');
    assert.equal(h.environment.focused, null);
});
