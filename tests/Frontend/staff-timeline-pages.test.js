import assert from 'node:assert/strict';
import test from 'node:test';
import { parseHTML } from 'linkedom';
import { bindStaffPages } from '../../resources/js/staff-timeline-pages.js';

test('a failed staff page is retried in place with the same cursor and without a status row', async t => {
    const { document, window } = parseHTML('<html><head><meta name="csrf-token" content="qa"></head><body><main><section data-staff-read-url="/timeline" data-staff-page="1"><div id="grid"><div data-staff-row="24"></div><div></div></div></section></main></body></html>');
    const root = document.querySelector('section');
    const grid = document.getElementById('grid');
    const existing = grid.firstElementChild;
    const cursor = { name: 'Person', id: 24 };
    root.dataset.staffNext = JSON.stringify(cursor);
    Object.assign(root, { scrollTop: 140, scrollHeight: 450, clientHeight: 210 });
    const waiting = new Map(), frames = new Map(), requests = [], writes = [];
    let timerId = 0;
    const globals = {
        document, window, navigator: { onLine: true },
        MutationObserver: window.MutationObserver,
        ResizeObserver: class { observe() {} disconnect() {} },
        requestAnimationFrame: callback => { frames.set(++timerId, callback); return timerId; },
        cancelAnimationFrame: id => frames.delete(id),
        setTimeout: (callback, delay) => { waiting.set(++timerId, { callback, delay }); return timerId; },
        clearTimeout: id => waiting.delete(id),
        fetch: async (_url, options) => {
            requests.push(JSON.parse(options.body));
            if (requests.length === 1) {
                return new Promise((_, reject) => options.signal.addEventListener('abort', () => reject(options.signal.reason), { once: true }));
            }
            if (requests.length === 2) throw new TypeError('Network interrupted');
            if (requests.length === 3) return new Response(null, { status: 503 });
            return Response.json({ html: '<div data-staff-row="24"></div><div></div><div data-staff-row="25"></div><div></div>', next: null });
        },
    };
    for (const [name, value] of Object.entries(globals)) {
        const previous = Object.getOwnPropertyDescriptor(globalThis, name);
        Object.defineProperty(globalThis, name, { configurable: true, writable: true, value });
        t.after(() => previous ? Object.defineProperty(globalThis, name, previous) : delete globalThis[name]);
    }
    const wire = {
        __instance: { el: document.querySelector('main'), snapshotEncoded: 'signed scope' },
        $hook: () => () => {},
        $set: (...args) => writes.push(args),
    };
    async function nextFrame() {
        for (const [id, callback] of [...frames]) { frames.delete(id); callback(); }
        await new Promise(resolve => setImmediate(resolve));
    }
    const dispose = bindStaffPages(root, root, grid, wire);
    try {
        await nextFrame();
        for (const delay of [15000, 500, 1000, 2000]) {
            assert.equal(root.dataset.staffNext, JSON.stringify(cursor));
            assert.equal(grid.children.length, 2);
            assert.equal(grid.querySelector('[role=status], button'), null);
            const [id, retry] = [...waiting].find(([, timer]) => timer.delay === delay);
            waiting.delete(id);
            retry.callback();
            await nextFrame();
        }
        assert.deepEqual(requests.map(request => request.after), [cursor, cursor, cursor, cursor]);
        assert.deepEqual([...grid.querySelectorAll('[data-staff-row]')].map(row => row.dataset.staffRow), ['24', '25']);
        assert.equal(grid.firstElementChild, existing);
        assert.equal(root.scrollTop, 140);
        assert.equal(root.dataset.staffNext, 'null');
        assert.deepEqual(writes, [['paginators.staffPage', 2, false]]);
    } finally {
        dispose();
    }
});
