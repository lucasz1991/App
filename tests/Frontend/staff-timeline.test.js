import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { parseHTML } from 'linkedom';
import { staffTimeline, timelineDayWidth, timelineDayOffset, timelineEventLanes, timelineRowLanes, timelineFocusOffset, timelineViewportBadge } from '../../resources/js/staff-timeline.js';
import { timelinePlanning } from '../../resources/js/timeline-planning-actions.js';

function planningFixture() {
    const events = [];
    const planner = timelinePlanning();
    Object.assign(planner, { $wire: { $id: 'qa', assignmentOpen: false }, $dispatch: (name, detail) => events.push({ name, detail }), $nextTick: (fn) => fn() });
    const cell = (user, date = '2027-05-13') => {
        const anchor = { dataset: { user: String(user), date }, isConnected: true, removeAttribute(name) { delete this[name]; }, contains: () => false };
        anchor.closest = () => anchor;
        return anchor;
    };
    return { planner, events, cell };
}

test('invalidating an already closed planner never dirties the Livewire child during period navigation', () => {
    const { planner } = planningFixture();
    let open = false;
    let writes = 0;
    Object.defineProperty(planner.$wire, 'assignmentOpen', { get: () => open, set: value => { open = value; writes++; } });
    planner.invalidate();
    planner.invalidate();
    assert.equal(writes, 0);
    open = true;
    planner.plannerVisible = true;
    planner.invalidate();
    assert.equal(writes, 1, 'an actual open server planning selection is still closed exactly once');
    assert.equal(open, false);
});

test('finishing a hover preview does not write assignmentOpen=false to an already closed child', async () => {
    const { planner, cell } = planningFixture();
    let writes = 0;
    Object.defineProperty(planner.$wire, 'assignmentOpen', { get: () => false, set: () => { writes++; } });
    const anchor = cell(2);
    planner.pending = { kind: 'hover', anchor, key: '2:2027-05-13', user: 2, date: '2027-05-13' };
    planner.request = async () => ({ state: 'empty', label: 'Keine offenen Dienste' });
    await planner.drain();
    assert.equal(writes, 0);
    assert.equal(planner.hoverCache.size, 1);
});

test('cell opens one anchored panel immediately; late closed results cannot reopen it', async () => {
    const { planner, cell, events } = planningFixture();
    let resolve;
    planner.request = () => new Promise((done) => { resolve = done; });
    planner.openPlanner({ target: cell(2) });
    assert.equal(planner.plannerVisible, true);
    assert.equal(planner.plannerLoading, true);
    assert.equal(events[0].detail.id, 'rt-dropdown-timeline-planner-qa');
    planner.closePlanner();
    resolve();
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.plannerVisible, false);
    assert.equal(planner.$wire.assignmentOpen, false);
    assert.equal(events.some((event) => event.name === 'rt-anchor-dropdown-focus'), false);
});

test('rapid cell changes serialize requests and only focus the latest selection', async () => {
    const { planner, cell, events } = planningFixture();
    const calls = [];
    const resolves = [];
    planner.request = (method, args) => { calls.push([method, args]); return new Promise((resolve) => resolves.push(resolve)); };
    planner.openPlanner({ target: cell(1) });
    planner.openPlanner({ target: cell(2) });
    planner.openPlanner({ target: cell(3) });
    assert.equal(calls.length, 1);
    resolves.shift()();
    await new Promise((done) => setImmediate(done));
    assert.deepEqual(calls.map((call) => call[1][0]), [1, 3]);
    resolves.shift()();
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.plannerLoading, false);
    assert.equal(events.filter((event) => event.name === 'rt-anchor-dropdown-focus').length, 1);
});

test('results stay hidden through the Livewire morph and a closed render cannot reveal stale content', async () => {
    const { planner, cell } = planningFixture();
    const ticks = [];
    planner.$nextTick = (fn) => ticks.push(fn);
    planner.request = async () => {};
    planner.openPlanner({ target: cell(1) });
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.plannerLoading, true);
    assert.equal(planner.plannerReady, false);
    ticks.shift()();
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.plannerReady, true);
    assert.equal(planner.plannerLoading, false);
    ticks.shift()();
    planner.openPlanner({ target: cell(2) });
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.plannerReady, false);
    planner.closePlanner();
    ticks.shift()();
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.plannerReady, false);
    assert.equal(planner.plannerVisible, false);
});

test('hover preview is debounced, cached, never opens an assignment and ignores obsolete anchors', async () => {
    const { planner, cell } = planningFixture();
    const first = cell(1), next = cell(2);
    let calls = 0;
    planner.request = async () => { calls++; return { state: 'suitable', label: '1 passend', detail: 'Vorläufig' }; };
    planner.hoverCell({ target: first, pointerType: 'touch' });
    assert.equal(planner.hoverAnchor, null);
    planner.hoverCell({ target: first, pointerType: 'mouse' });
    planner.clearHover();
    planner.hoverCell({ target: next, pointerType: 'mouse' });
    await new Promise((done) => setTimeout(done, 310));
    assert.equal(calls, 1);
    assert.equal(next.dataset.fit, 'suitable');
    assert.equal(first.dataset.fit, undefined);
    assert.equal(planner.plannerVisible, false);
    planner.clearHover();
    planner.hoverCell({ target: next, pointerType: 'mouse' });
    await new Promise((done) => setTimeout(done, 310));
    assert.equal(calls, 1);
    planner.invalidate();
    assert.equal(planner.hoverCache.size, 0);
    assert.equal(next.dataset.fit, undefined);
});

test('failed selection shows an error without leaving a permanent loading panel', async () => {
    const { planner, cell } = planningFixture();
    planner.request = async () => { throw new Error('offline'); };
    planner.openPlanner({ target: cell(1) });
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.plannerLoading, false);
    assert.match(planner.plannerError, /erneut versuchen/);
});

test('suggestion switch loads immediately, rejects duplicate clicks and waits for the confirmed render', async () => {
    const { planner } = planningFixture();
    const input = { checked: true, isConnected: true };
    const ticks = [];
    const calls = [];
    let resolve;
    planner.$wire.showSuggestions = false;
    planner.$nextTick = (callback) => ticks.push(callback);
    planner.request = (method, args) => {
        calls.push([method, args]);
        return new Promise((done) => { resolve = done; });
    };

    const pending = planner.changeSuggestions({ target: input });
    assert.equal(planner.suggestionsLoading, true);
    assert.equal(input.checked, false, 'native checkbox must not claim an unconfirmed state');
    await planner.changeSuggestions({ target: input });
    assert.deepEqual(calls, [['toggleSuggestions', []]]);

    resolve();
    await new Promise((done) => setImmediate(done));
    assert.equal(planner.suggestionsLoading, true, 'keep feedback until Livewire DOM morph');
    planner.$wire.showSuggestions = true;
    ticks.shift()();
    await pending;
    assert.equal(input.checked, true);
    assert.equal(planner.suggestionsLoading, false);
    assert.equal(planner.suggestionsError, '');
});

test('suggestion switch restores state on commit failure and can be retried', async () => {
    const { planner } = planningFixture();
    const input = { checked: false, isConnected: true };
    planner.$wire.showSuggestions = true;
    let hook;
    let fail;
    let cleaned = 0;
    planner.$wire.$hook = (event, callback) => {
        assert.equal(event, 'commit');
        hook = callback;
        return () => { cleaned++; };
    };
    planner.$wire.toggleSuggestions = () => new Promise(() => {});
    const pending = planner.changeSuggestions({ target: input });
    assert.equal(input.checked, true);
    hook({ commit: { calls: [{ method: 'previewCell' }] }, fail: () => assert.fail('unrelated commit must not reject toggle') });
    hook({ commit: { calls: [{ method: 'toggleSuggestions' }] }, fail: (callback) => { fail = callback; } });
    fail();
    await pending;
    assert.equal(planner.suggestionsLoading, false);
    assert.equal(input.checked, true);
    assert.equal(cleaned, 1);
    assert.match(planner.suggestionsError, /erneut schalten/);

    planner.$wire.toggleSuggestions = async () => { planner.$wire.showSuggestions = false; };
    await planner.changeSuggestions({ target: input });
    assert.equal(input.checked, false);
    assert.equal(planner.suggestionsError, '');
    assert.equal(cleaned, 2);
});

test('teleported switches use their explicit timeline owner, never the header owner or another timeline', async () => {
    const previousLivewire = globalThis.Livewire;
    const calls = [];
    const owners = {
        first: { showSuggestions: false, toggleSuggestions: async () => { calls.push('first'); owners.first.showSuggestions = true; } },
        second: { showSuggestions: true, toggleSuggestions: async () => { calls.push('second'); owners.second.showSuggestions = false; } },
    };
    globalThis.Livewire = { find: (id) => owners[id] };
    // Livewire exposes unknown properties as callable action fallbacks. Accessing
    // the destination header's magic would therefore call a nonexistent action.
    const headerWire = new Proxy({}, { get: () => assert.fail('teleported suggestion control read the header component') });
    try {
        const first = timelinePlanning('first');
        const second = timelinePlanning('second');
        for (const planner of [first, second]) {
            planner.$wire = headerWire;
            planner.$nextTick = (callback) => callback();
        }
        assert.equal(first.suggestionsEnabled, false);
        assert.equal(second.suggestionsEnabled, true);
        const firstInput = { checked: true, isConnected: true };
        await first.changeSuggestions({ target: firstInput });
        assert.equal(firstInput.checked, true);
        assert.equal(first.suggestionsEnabled, true);
        assert.equal(second.suggestionsEnabled, true);
        assert.deepEqual(calls, ['first']);

        const secondInput = { checked: false, isConnected: true };
        await second.changeSuggestions({ target: secondInput });
        assert.equal(secondInput.checked, false);
        assert.equal(second.suggestionsEnabled, false);
        assert.equal(first.suggestionsEnabled, true);
        assert.deepEqual(calls, ['first', 'second']);
    } finally {
        globalThis.Livewire = previousLivewire;
    }
});

test('disposed suggestion switch cannot start or repaint detached UI', async () => {
    const { planner } = planningFixture();
    const input = { checked: true, isConnected: true };
    planner.$wire.showSuggestions = false;
    let reject;
    planner.request = () => new Promise((resolve, fail) => { reject = fail; });
    const pending = planner.changeSuggestions({ target: input });
    planner.disposed = true;
    input.isConnected = false;
    reject(new Error('network failed after timeline was unmounted'));
    await pending;
    assert.equal(planner.suggestionsError, '');
    planner.request = () => assert.fail('unmounted component must not request');
    input.checked = true;
    await planner.changeSuggestions({ target: input });
    assert.equal(input.checked, true, 'unmounted component must not repaint a stale control');
});

test('responsive widths fit complete days, including narrow phones and single-day ranges', () => {
    for (const [available, minimum, days, expected] of [[1200, 190, 7, 200], [147, 190, 7, 147], [440, 190, 1, 440], [570, 190, 7, 190], [500, 190, 94, 250]]) {
        assert.equal(timelineDayWidth(available, minimum, days), expected);
        assert.equal(available % expected, 0);
    }
});

test('day navigation snaps to full columns and clamps both range edges', () => {
    assert.equal(timelineDayOffset(0, 200, -1, 400), 0);
    assert.equal(timelineDayOffset(0, 200, 1, 400), 200);
    assert.equal(timelineDayOffset(205, 200, 1, 400), 400);
    assert.equal(timelineDayOffset(400, 200, 1, 400), 400);
    assert.equal(timelineDayOffset(200, 200, -1, 400), 0);
});

test('short duty badges keep readable time text inside the day without stretching the colored duty', () => {
    const [start, finish] = timelineEventLanes([
        { start: 0, duration: 2, labelWidth: 76, lane: 0 },
        { start: 98, duration: 2, labelWidth: 76, lane: 0 },
    ], 200);
    assert.deepEqual(start, { lane: 0, labelOffset: 42, badgeWidth: 76 });
    assert.deepEqual(finish, { lane: 0, labelOffset: -38, badgeWidth: 76 });
});

test('long duty badges span the actual duration while full-day badges keep their text inside the edges', () => {
    const positions = timelineEventLanes([
        { start: 25, duration: 50, labelWidth: 76, lane: 0 },
        { start: 0, duration: 100, labelWidth: 60, lane: 1 },
    ], 240);
    assert.deepEqual(positions[0], { lane: 0, labelOffset: 60, badgeWidth: 120 });
    assert.deepEqual(positions[1], { lane: 1, labelOffset: 120, badgeWidth: 232 });
});

test('continuing duty badges meet period edges without the normal label inset', () => {
    const [before, after, both] = timelineEventLanes([
        { start: 0, duration: 10, labelWidth: 100, continuesBefore: true, lane: 0 },
        { start: 90, duration: 10, labelWidth: 100, continuesAfter: true, lane: 0 },
        { start: 0, duration: 100, labelWidth: 100, continuesBefore: true, continuesAfter: true, lane: 1 },
    ], 300);
    assert.equal(before.labelOffset - before.badgeWidth / 2, 0);
    assert.equal(270 + after.labelOffset + after.badgeWidth / 2, 300);
    assert.equal(both.badgeWidth, 300);
    assert.equal(both.labelOffset, 150);
});

test('overlapping readable time badges get separate compact lanes while separated duties share a lane', () => {
    const positions = timelineEventLanes([
        { start: 25, duration: 8, labelWidth: 80, lane: 0 },
        { start: 34, duration: 8, labelWidth: 80, lane: 0 },
        { start: 75, duration: 8, labelWidth: 80, lane: 0 },
    ], 240);
    assert.deepEqual(positions.map(position => position.lane), [0, 1, 0]);
});

test('true overlap lanes remain distinct regardless of label width and input order', () => {
    const positions = timelineEventLanes([
        { start: 50, duration: 25, labelWidth: 40, lane: 1 },
        { start: 25, duration: 50, labelWidth: 40, lane: 0 },
    ], 300);
    assert.deepEqual(positions.map(position => position.lane), [1, 0]);
});

function densityFixture(events, serverLanes = 1) {
    const { document } = parseHTML(`<div id="grid"><div class="rt-personnel-timeline-track" data-timeline-lanes="${serverLanes}" data-timeline-density="${serverLanes > 1 ? 'compact' : 'normal'}">
        ${events.map(event => `<div class="rt-personnel-timeline-event" data-time-start="${event.start}" data-time-width="${event.duration}" data-time-lane="${event.lane || 0}" style="--event-left:${event.start}%;--event-width:${event.duration}%"><span class="rt-personnel-timeline-time-text">08:00 – 10:00</span></div>`).join('')}
    </div></div>`);
    const timeline = staffTimeline();
    timeline.$refs = { timelineGrid: document.getElementById('grid') };
    const track = document.querySelector('.rt-personnel-timeline-track');
    for (const label of track.querySelectorAll('.rt-personnel-timeline-time-text')) label.getBoundingClientRect = () => ({ width: 90 });
    return { timeline, track, events: [...track.querySelectorAll('.rt-personnel-timeline-event')] };
}

function proposalDensityFixture(events, proposals, serverLanes = 1) {
    const fixture = densityFixture(events, serverLanes);
    fixture.track.insertAdjacentHTML('beforeend', '<div class="rt-timeline-proposals"></div>');
    const container = fixture.track.querySelector('.rt-timeline-proposals');
    container.innerHTML = proposals.map(proposal => '<div class="rt-timeline-proposal-shell" style="--proposal-left:' + proposal.start
        + '%;--proposal-width:' + proposal.duration + '%"><button class="rt-timeline-proposal"><i></i><span>' + (proposal.label || '06:00 – 08:00')
        + '</span><i></i><span class="rt-timeline-proposal-duration" aria-hidden="true"></span></button><div class="rt-timeline-proposal-ping"></div></div>').join('');
    for (const label of container.querySelectorAll('span:not([aria-hidden]), i')) {
        label.getBoundingClientRect = () => ({ width: label.tagName === 'I' ? 10 : 90 });
    }
    for (const button of container.querySelectorAll('button')) Object.defineProperty(button, 'clientLeft', { value: 1 });
    return { ...fixture, shells: [...container.querySelectorAll('.rt-timeline-proposal-shell')] };
}

test('week minimum-width proposal collisions get separate lanes below colliding real duties while distant suggestions share a lane', () => {
    const { positions, proposalPositions, laneCount } = timelineRowLanes([
        { start: 32, duration: 3, labelWidth: 106, lane: 0 },
        { start: 32, duration: 3, labelWidth: 106, lane: 1 },
    ], [
        { start: 32.142857, duration: 1.190476, labelWidth: 136 },
        { start: 41.666667, duration: 4.761905, labelWidth: 136 },
        { start: 80, duration: 2, labelWidth: 136 },
    ], 630, 2);
    assert.deepEqual(positions.map(position => position.lane), [0, 1]);
    assert.deepEqual(proposalPositions.map(position => position.lane), [2, 3, 0]);
    assert.deepEqual(proposalPositions.map(position => position.badgeWidth), [140, 140, 140]);
    assert.equal(laneCount, 4);
    const reversed = timelineRowLanes([], [
        { start: 41.666667, duration: 4.761905, labelWidth: 136 },
        { start: 32.142857, duration: 1.190476, labelWidth: 136 },
    ], 630);
    assert.deepEqual(reversed.proposalPositions.map(position => position.lane), [1, 0], 'chronological packing does not depend on DOM input order');
});

test('Tag collision lanes and row height stay stable throughout panning even when readable badges move at viewport edges', () => {
    const events = [{ start: 45, duration: 8, labelWidth: 106 }];
    const proposals = [
        { start: 45, duration: 2, labelWidth: 136 },
        { start: 50, duration: 4, labelWidth: 136 },
        { start: 80, duration: 2, labelWidth: 136 },
    ];
    const views = [480, 490, 620, 720].map(from => timelineRowLanes(events, proposals, 1440, 1, { from, until: from + 240 }));
    assert.deepEqual(views.map(view => view.laneCount), [3, 3, 3, 3]);
    assert.ok(views.every(view => view.proposalPositions.every((position, index) => position.lane === views[0].proposalPositions[index].lane)));
    assert.notEqual(views[0].proposalPositions[0].labelOffset, views[2].proposalPositions[0].labelOffset, 'only the visible badge location changes while panning');
});

test('DOM loaded tracks measure real duties and proposal-only rows together, keeping exact strip coordinates and shrinking after removal', () => {
    const { timeline, track, events, shells } = proposalDensityFixture([{ start: 5, duration: 8 }], [
        { start: 32.142857, duration: 1.190476 },
        { start: 41.666667, duration: 4.761905, label: '22:00 – 06:00 →' },
    ]);
    const loaded = track.ownerDocument.createElement('div');
    loaded.className = 'rt-timeline-loaded-track';
    while (track.firstChild) loaded.append(track.firstChild);
    track.append(loaded);
    timeline.measureEventLabels(630);
    assert.deepEqual(shells.map(shell => Number(shell.style.getPropertyValue('--proposal-lane'))), [0, 1], 'regular duties elsewhere do not reserve empty proposal lanes');
    assert.equal(Number(events[0].style.getPropertyValue('--event-lane')), 0);
    assert.equal(Number(track.style.getPropertyValue('--timeline-lanes')), 2);
    assert.equal(track.dataset.timelineLanes, '1', 'server event lanes remain authoritative metadata');
    assert.equal(track.dataset.timelineDensity, 'compact');
    for (const [index, shell] of shells.entries()) {
        const left = parseFloat(shell.style.getPropertyValue('--proposal-badge-center')) - parseFloat(shell.style.getPropertyValue('--proposal-badge-width')) / 2;
        const stripLeft = left + 1 + parseFloat(shell.style.getPropertyValue('--proposal-badge-duration-left'));
        assert.ok(Math.abs(stripLeft - [32.142857, 41.666667][index] * 630 / 100) < .00001);
        assert.ok(Math.abs(parseFloat(shell.style.getPropertyValue('--proposal-badge-duration-width')) - [1.190476, 4.761905][index] * 630 / 100) < .00001);
        assert.equal(shell.style.getPropertyValue('--proposal-badge-duration-transform'), 'none');
    }
    const repeated = track.outerHTML;
    timeline.measureEventLabels(630);
    assert.equal(track.outerHTML, repeated, 'a repeated measure never drifts lanes or duration geometry');
    timeline.measureEventLabels(4200);
    assert.deepEqual(shells.map(shell => Number(shell.style.getPropertyValue('--proposal-lane'))), [0, 0], 'a wider zoom can reuse now-separated footprints');
    assert.equal(Number(track.style.getPropertyValue('--timeline-lanes')), 1);
    assert.equal(track.dataset.timelineDensity, 'normal');
    timeline.measureEventLabels(630);
    assert.deepEqual(shells.map(shell => Number(shell.style.getPropertyValue('--proposal-lane'))), [0, 1], 'resizing back restores only the required collision lane');
    events[0].remove();
    timeline.measureEventLabels(630);
    assert.deepEqual(shells.map(shell => Number(shell.style.getPropertyValue('--proposal-lane'))), [0, 1]);
    assert.equal(Number(track.style.getPropertyValue('--timeline-lanes')), 2);
    for (const shell of shells) shell.remove();
    timeline.measureEventLabels(630);
    assert.equal(Number(track.style.getPropertyValue('--timeline-lanes')), 1, 'empty rows return to native minimum height');
    assert.equal(track.dataset.timelineDensity, 'normal');
});

test('shared native row CSS grows proposal lanes without clipping their badges or outer ping and keeps names on the same grid row', () => {
    const eventCss = readFileSync(new URL('../../resources/css/operations-planning.css', import.meta.url), 'utf8');
    const proposalCss = readFileSync(new URL('../../resources/css/timeline-planning-actions.css', import.meta.url), 'utf8');
    assert.match(eventCss, /min-height:\s*max\(48px,\s*calc\(var\(--timeline-lanes, 1\) \* var\(--timeline-lane-height\) \+ var\(--timeline-lane-padding\)\)\)/);
    assert.match(proposalCss, /\.rt-personnel-timeline \.rt-personnel-timeline-track:has\(\.rt-timeline-proposal-shell\)\s*\{\s*--timeline-lane-padding:\s*12px/);
    const rule = proposalCss.match(/\.rt-timeline-proposal-shell\s*\{([^}]+)\}/)[1];
    assert.ok(rule.includes('var(--proposal-lane, 0) * var(--timeline-lane-height) + 2px'));
    assert.ok(rule.includes('height: 18px'));
    assert.ok(rule.includes('transform: translateX(-50%)'), 'vertical centering must not shift a measured lane by half a badge');
    const source = readFileSync(new URL('../../resources/views/livewire/operations/partials/staff-timeline-rows.blade.php', import.meta.url), 'utf8');
    assert.match(source, /rt-personnel-timeline-name[\s\S]*?<\/div>\s*<div class="rt-personnel-timeline-track"/, 'name and growing track remain siblings in the same native grid');
    for (const lanes of [1, 2, 3, 8]) {
        const rowHeight = Math.max(48, lanes * 22 + 12);
        const base = (rowHeight - lanes * 22) / 2;
        const firstBadgeTop = base + 2;
        const lastBadgeBottom = base + (lanes - 1) * 22 + 2 + 18;
        assert.ok(firstBadgeTop - 5 >= 0);
        assert.ok(lastBadgeBottom + 5 <= rowHeight);
        assert.ok(lastBadgeBottom <= rowHeight, 'all lane badges remain in the shared name/track grid row');
    }
});

test('proposal and combined row geometry survive unchanged morphs, but changed or removed proposals invalidate the measured row', () => {
    const { timeline, track, shells } = proposalDensityFixture([], [
        { start: 32, duration: 1.2 }, { start: 42, duration: 4.8 },
    ]);
    timeline.windowRoot = track.parentElement;
    timeline.windowDisposed = false;
    timeline.measureEventLabels(630);
    const incoming = track.cloneNode(true);
    incoming.style.setProperty('--timeline-lanes', '1');
    delete incoming.dataset.timelineDensity;
    for (const shell of incoming.querySelectorAll('.rt-timeline-proposal-shell')) {
        for (const name of ['--proposal-lane', '--proposal-badge-center', '--proposal-badge-width', '--proposal-badge-duration-left', '--proposal-badge-duration-width', '--proposal-badge-duration-transform']) shell.style.removeProperty(name);
    }
    timeline.preserveMorphGeometry({ el: track, toEl: incoming });
    assert.equal(Number(incoming.style.getPropertyValue('--timeline-lanes')), 2);
    assert.equal(incoming.dataset.timelineDensity, 'compact');
    const nextShell = incoming.querySelectorAll('.rt-timeline-proposal-shell')[1];
    timeline.preserveMorphGeometry({ el: shells[1], toEl: nextShell });
    assert.equal(Number(nextShell.style.getPropertyValue('--proposal-lane')), 1);
    assert.equal(nextShell.style.getPropertyValue('--proposal-badge-duration-transform'), 'none');
    incoming.querySelector('.rt-timeline-proposal-shell').remove();
    timeline.eventGeometryDirty = false;
    timeline.preserveMorphGeometry({ el: track, toEl: incoming });
    assert.equal(timeline.eventGeometryDirty, true, 'proposal-only track changes must not retain stale row geometry');
});

test('mixed event and proposal rows batch every width read before CSS writes and reuse widths while the Tag viewport pans', () => {
    const count = 20;
    const first = proposalDensityFixture([{ start: 25, duration: 2 }], [{ start: 34, duration: 2 }]);
    const grid = first.track.parentElement;
    for (let index = 1; index < count; index++) {
        grid.append(proposalDensityFixture([{ start: 25, duration: 2 }], [{ start: 34, duration: 2 }]).track);
    }
    let reads = 0, writes = 0;
    for (const label of grid.querySelectorAll('.rt-personnel-timeline-time-text, .rt-timeline-proposal > span:not([aria-hidden]), .rt-timeline-proposal > i')) {
        label.getBoundingClientRect = () => { reads++; return { width: label.tagName === 'I' ? 10 : 90 }; };
    }
    for (const element of grid.querySelectorAll('.rt-personnel-timeline-track, .rt-personnel-timeline-event, .rt-timeline-proposal-shell')) {
        const original = element.style.setProperty.bind(element.style);
        element.style.setProperty = (name, value) => {
            assert.equal(reads, count * 4, 'mixed-row measurements must finish all DOM width reads before any row write');
            writes++;
            original(name, value);
        };
    }
    first.timeline.$refs.timelineGrid = grid;
    first.timeline.measureEventLabels(1440, { from: 480, until: 720 });
    assert.equal(reads, count * 4);
    const previousWrites = writes;
    first.timeline.measureEventLabels(1440, { from: 490, until: 730 });
    assert.equal(reads, count * 4, 'viewport motion reuses both native and proposal label caches');
    assert.ok(writes >= previousWrites);
    const unchangedWrites = writes;
    first.timeline.measureEventLabels(1440, { from: 490, until: 730 });
    assert.equal(writes, unchangedWrites, 'unchanged viewport geometry causes no duplicate writes');
});

test('Tag badges keep a complete readable night-duty label inside the visible day without moving its true time', () => {
    const viewport = { from: 480, until: 720 };
    const [night] = timelineEventLanes([{ start: 45.833333333333336, duration: 16.666666666666668, labelWidth: 106 }], 1440, viewport);
    assert.equal(night.badgeWidth, 106);
    assert.ok(Math.abs(night.labelOffset - 7) < .00001);
    const position = timelineViewportBadge(660, 900, 106, viewport);
    assert.equal(position.center - position.badgeWidth / 2, 614);
    assert.equal(position.center + position.badgeWidth / 2, 720);
    assert.equal(position.durationLeft, 46);
    assert.equal(position.durationWidth, 240, 'the duration is still eight hours, not the readable two-hour intersection');
    const following = timelineViewportBadge(660, 900, 106, { from: 720, until: 960 });
    assert.equal(following.center - following.badgeWidth / 2, 720, 'a continued duty meets the left edge without a gap');
    assert.equal(timelineViewportBadge(960, 1100, 106, viewport), null, 'offscreen duties are not made visible artificially');
    assert.equal(timelineViewportBadge(660, 900, 106, { from: NaN, until: 720 }), null);
});

test('Tag geometry writes only readable event variables and keeps original start, width and lanes intact', () => {
    const { timeline, track, events: [event] } = densityFixture([{ start: 45.833333333333336, duration: 16.666666666666668 }]);
    timeline.measureEventLabels(1440, { from: 480, until: 720 });
    assert.equal(event.style.getPropertyValue('--time-badge-width'), '106px');
    assert.ok(Math.abs(parseFloat(event.style.getPropertyValue('--time-label-offset')) - 7) < .00001);
    assert.equal(event.style.getPropertyValue('--event-left'), '45.833333333333336%');
    assert.equal(event.style.getPropertyValue('--event-width'), '16.666666666666668%');
    assert.equal(track.style.getPropertyValue('--timeline-lanes'), 1);
    timeline.measureEventLabels(1440);
    assert.ok(Math.abs(parseFloat(event.style.getPropertyValue('--time-badge-width')) - 240) < .00001, 'Woche restores the unmodified full-duty geometry');
    assert.equal(timeline.eventViewportKey, null);
});

test('Tag suggestions use a readable clipped shell while their duration stays at the actual time, then Woche clears local overrides', () => {
    const { timeline, track } = densityFixture([]);
    track.innerHTML = `<div class="rt-timeline-proposal-shell" style="--proposal-left:45.833333333333336%;--proposal-width:16.666666666666668%">
        <button class="rt-timeline-proposal"><i></i><span>22:00 – 06:00 →</span><i></i><span class="rt-timeline-proposal-duration" aria-hidden="true"></span></button>
    </div>`;
    const shell = track.querySelector('.rt-timeline-proposal-shell');
    const button = shell.querySelector('button');
    Object.defineProperty(button, 'clientLeft', { value: 1 });
    let reads = 0;
    for (const label of button.querySelectorAll('span:not([aria-hidden]), i')) label.getBoundingClientRect = () => { reads++; return { width: label.tagName === 'I' ? 10 : 90 }; };
    timeline.measureEventLabels(1440, { from: 480, until: 720 });
    assert.equal(shell.style.getPropertyValue('--proposal-visible-width'), '136px');
    assert.equal(shell.style.getPropertyValue('--proposal-visible-center'), '652px');
    assert.equal(shell.style.getPropertyValue('--proposal-visible-duration-left'), '75px', 'strip origin corrects the button border to keep real 22:00');
    assert.ok(Math.abs(parseFloat(shell.style.getPropertyValue('--proposal-visible-duration-width')) - 240) < .00001);
    assert.equal(shell.style.getPropertyValue('--proposal-visible-duration-transform'), 'none');
    assert.equal(reads, 3);
    timeline.measureEventLabels(1440, { from: 490, until: 730 });
    assert.equal(reads, 3, 'a changed scroll anchor reuses text/icon widths instead of forcing per-row layout reads');
    assert.equal(shell.style.getPropertyValue('--proposal-left'), '45.833333333333336%');
    assert.equal(shell.style.getPropertyValue('--proposal-width'), '16.666666666666668%');
    timeline.measureEventLabels(1440);
    assert.equal(shell.style.getPropertyValue('--proposal-visible-center'), undefined);
    assert.equal(shell.style.getPropertyValue('--proposal-visible-width'), undefined);
    assert.equal(shell.style.getPropertyValue('--proposal-visible-duration-left'), undefined);
    assert.equal(shell.style.getPropertyValue('--proposal-visible-duration-width'), undefined);
});

test('two label-collision lanes select compact density from the final client layout and resize back to normal', () => {
    const { timeline, track, events } = densityFixture([
        { start: 25, duration: 2 }, { start: 34, duration: 2 },
    ]);
    timeline.measureEventLabels(240);
    assert.equal(track.dataset.timelineLanes, '1', 'server lane metadata must not be rewritten');
    assert.equal(track.dataset.timelineDensity, 'compact');
    assert.equal(track.style.getPropertyValue('--timeline-lanes'), 2);
    assert.deepEqual(events.map(event => Number(event.style.getPropertyValue('--event-lane'))), [0, 1]);
    const repeated = track.outerHTML;
    timeline.measureEventLabels(240);
    assert.equal(track.outerHTML, repeated, 'repeated measurements must not drift or reallocate lanes');
    timeline.measureEventLabels(1400);
    assert.equal(track.dataset.timelineDensity, 'normal');
    assert.equal(track.style.getPropertyValue('--timeline-lanes'), 1);
    assert.deepEqual(events.map(event => Number(event.style.getPropertyValue('--event-lane'))), [0, 0]);
    assert.deepEqual(events.map(event => [event.style.getPropertyValue('--event-left'), event.style.getPropertyValue('--event-width')]), [['25%', '2%'], ['34%', '2%']]);
});

test('three real overlap lanes remain readable and every duty stays selectable without capping or hiding lanes', () => {
    const { timeline, track, events } = densityFixture([
        { start: 25, duration: 50, lane: 0 },
        { start: 26, duration: 45, lane: 1 },
        { start: 27, duration: 40, lane: 2 },
    ], 3);
    timeline.measureEventLabels(240);
    assert.equal(track.dataset.timelineDensity, 'compact');
    assert.equal(track.style.getPropertyValue('--timeline-lanes'), 3);
    assert.deepEqual(events.map(event => Number(event.style.getPropertyValue('--event-lane'))), [0, 1, 2]);
    assert.equal(track.querySelectorAll('.rt-personnel-timeline-event').length, 3);
    assert.ok(events.every(event => !event.hasAttribute('hidden') && event.style.getPropertyValue('display') !== 'none'));
    timeline.measureEventLabels(1400);
    assert.equal(track.style.getPropertyValue('--timeline-lanes'), 3);
    assert.equal(track.dataset.timelineDensity, 'compact', 'true interval conflicts cannot collapse just because labels have more width');
});

test('large label batches finish all layout reads before the first CSS write and do not rewrite unchanged geometry', () => {
    const count = 200;
    let reads = 0;
    let writes = 0;
    const style = () => {
        const values = new Map();
        return { getPropertyValue: name => values.get(name), setProperty(name, value) {
            assert.equal(reads, count, 'no CSS write may interrupt the batch of layout reads');
            writes++;
            values.set(name, String(value));
        } };
    };
    const tracks = Array.from({ length: count }, () => {
        const event = { dataset: { timeStart: '25', timeWidth: '2', timeLane: '0' }, style: style(),
            querySelector: () => ({ getBoundingClientRect() { reads++; return { width: 90 }; } }) };
        return { dataset: { timelineLanes: '1', timelineDensity: 'normal' }, style: style(),
            querySelectorAll: selector => selector === '.rt-personnel-timeline-event' ? [event] : [] };
    });
    const timeline = staffTimeline();
    timeline.$refs = { timelineGrid: { querySelectorAll: () => tracks } };
    timeline.measureEventLabels(240);
    assert.equal(reads, count);
    assert.equal(writes, count * 4);
    assert.equal(timeline.eventGeometryDirty, false);
    assert.equal(timeline.eventPeriodWidth, 240);
    const initialWrites = writes;
    reads = 0;
    timeline.measureEventLabels(240);
    assert.equal(reads, count);
    assert.equal(writes, initialWrites, 'the same widths and lanes require no repeated style writes');
});

test('unchanged resize and focus measurements reuse labels until content or scale invalidates geometry', () => {
    personnelHarness(({ timeline, root }) => {
        let reads = 0;
        for (const label of root.querySelectorAll('.rt-personnel-timeline-time-text')) {
            label.getBoundingClientRect = () => { reads++; return { width: 90 }; };
        }
        timeline.applyPersonnelMode();
        timeline.measure();
        const firstReads = reads;
        assert.ok(firstReads > 0);
        for (let index = 0; index < 40; index++) timeline.measure();
        assert.equal(reads, firstReads);
        timeline.eventGeometryDirty = true;
        timeline.measure();
        assert.equal(reads, firstReads * 2);
    });
});

function harness() {
    const timeline = staffTimeline();
    timeline.$refs = {
        timelineBody: { scrollLeft: 0, clientWidth: 1180, scrollWidth: 1580 },
        timelineHeader: { scrollLeft: 0 },
        timelineScrollbar: { scrollLeft: 0 },
    };
    return timeline;
}

function personnelHarness(run, { fullNameWidth = 180, clientWidth = 900, days = 7, deferredNativeScroll = false, compactDefault = false } = {}) {
    const { document, window } = parseHTML(`<!doctype html><html><body>
        <div id="timeline">
            <div data-timeline-person-column><button data-timeline-person-toggle>Toggle</button></div>
            <div id="person-one" data-timeline-person-column>
                <div data-rt-dropdown-root data-rt-dropdown-id="person-one-preview"><button id="person-button">Person</button></div>
            </div>
            <div id="person-two" data-timeline-person-column><button id="second-person-button">Person</button></div>
            <div id="timeline-grid">
                <div class="rt-personnel-timeline-track" data-timeline-lanes="1">
                    <div class="rt-personnel-timeline-event" data-time-start="25" data-time-width="1" data-time-lane="0"><span class="rt-personnel-timeline-time-text">08–10</span></div>
                    <div class="rt-personnel-timeline-event" data-time-start="27" data-time-width="1" data-time-lane="0"><span class="rt-personnel-timeline-time-text">10–12</span></div>
                </div>
                <button id="day-cell">Day</button>
            </div>
        </div>
        <div data-rt-dropdown-panel data-rt-dropdown-owner="person-one-preview">
            <button id="preview-action">Preview</button>
            <div data-rt-dropdown-root data-rt-dropdown-id="nested-preview"><button>Nested trigger</button></div>
        </div>
        <div data-rt-dropdown-panel data-rt-dropdown-owner="nested-preview"><button id="nested-action">Nested action</button></div>
        <div data-rt-dropdown-root data-rt-dropdown-id="unrelated-preview"></div>
        <div data-rt-dropdown-panel data-rt-dropdown-owner="unrelated-preview"><button id="unrelated-action">Other preview</button></div>
        <div data-timeline-person-column><button id="other-timeline-person">Other timeline</button></div>
    </body></html>`);
    const timeline = harness();
    const root = document.getElementById('timeline');
    const frames = new Map();
    let nextFrame = 0;
    let offset = 0;
    let footerOffset = 0;
    const activeWidth = () => root.getAttribute('data-personnel-compact') === 'true' ? 52 : fullNameWidth;
    const dayWidth = () => parseFloat(root.style.getPropertyValue('--timeline-day-width')) || 360;
    const body = {
        clientWidth,
        offsetWidth: clientWidth + 15,
        scrollTop: 144,
        scrollWrites: 0,
        get scrollWidth() { return Math.max(this.clientWidth, activeWidth() + days * dayWidth()); },
        get scrollLeft() {
            return deferredNativeScroll ? offset : offset = Math.max(0, Math.min(offset, this.scrollWidth - this.clientWidth));
        },
        set scrollLeft(value) { this.scrollWrites++; offset = Math.max(0, Math.min(value, this.scrollWidth - this.clientWidth)); },
        set nativeOffset(value) { offset = Math.max(0, Math.min(value, this.scrollWidth - this.clientWidth)); },
    };
    Object.assign(timeline, {
        $el: root,
        $nextTick: (callback) => callback(),
    });
    timeline.$refs.timelineBody = body;
    timeline.$refs.timelineScrollbar = {
        get scrollLeft() { return footerOffset = Math.max(0, Math.min(footerOffset, body.scrollWidth - body.clientWidth)); },
        set scrollLeft(value) { footerOffset = Math.max(0, Math.min(value, body.scrollWidth - body.clientWidth)); },
    };
    timeline.$refs.timelineGrid = document.getElementById('timeline-grid');
    for (const label of root.querySelectorAll('.rt-personnel-timeline-time-text')) {
        label.getBoundingClientRect = () => ({ width: 90 });
    }
    const overrides = {
        document,
        Element: window.Element,
        getComputedStyle: () => ({ getPropertyValue(name) {
            return ({ '--timeline-name-full-width': `${fullNameWidth}px`, '--timeline-name-width': `${activeWidth()}px`,
                '--timeline-personnel-default-compact': compactDefault ? '1' : '0',
                '--timeline-day-min-width': '260px', '--timeline-days': String(days) })[name] || root.style.getPropertyValue(name);
        } }),
        requestAnimationFrame: (callback) => { frames.set(++nextFrame, callback); return nextFrame; },
        cancelAnimationFrame: (id) => frames.delete(id),
    };
    const originals = Object.fromEntries(Object.keys(overrides).map((name) => [name, Object.getOwnPropertyDescriptor(globalThis, name)]));
    Object.assign(globalThis, overrides);
    try {
        run({ timeline, root, body, document, frames, setCompactDefault: (value) => { compactDefault = value; } });
    } finally {
        for (const [name, descriptor] of Object.entries(originals)) {
            if (descriptor) Object.defineProperty(globalThis, name, descriptor);
            else delete globalThis[name];
        }
    }
}

test('responsive defaults start tablet and phone columns compact without changing the existing day scale', () => {
    for (const [clientWidth, fullNameWidth] of [[794, 180], [390, 124], [320, 170]]) {
        personnelHarness(({ timeline, root, body }) => {
            timeline.applyPersonnelMode();
            timeline.measure();
            assert.equal(timeline.personnelCompact, true);
            assert.equal(root.dataset.personnelCompact, 'true');
            const expectedDay = timelineDayWidth(clientWidth - fullNameWidth, 260, 7);
            assert.equal(root.style.getPropertyValue('--timeline-day-width'), `${expectedDay}px`);
            assert.equal(body.scrollTop, 144);
            assert.equal(body.scrollWrites, 0, 'the responsive default must not scroll the timeline');
        }, { clientWidth, fullNameWidth, compactDefault: true });
    }
});

test('the initial responsive mode changes only through the header even across resize and horizontal input', () => {
    personnelHarness(({ timeline, root, body, setCompactDefault }) => {
        timeline.applyPersonnelMode();
        assert.equal(timeline.personnelCompact, false);
        setCompactDefault(true);
        timeline.measure();
        timeline.applyPersonnelMode();
        assert.equal(root.dataset.personnelCompact, 'false');
        timeline.togglePersonnelColumn();
        timeline.applyPersonnelMode();
        assert.equal(timeline.personnelCompact, true);
        assert.equal(timeline.personnelExplicit, true);
        for (const compact of [false, true, false, true]) {
            setCompactDefault(compact);
            timeline.measure();
            timeline.applyPersonnelMode();
            assert.equal(root.dataset.personnelCompact, 'true', 'viewport changes must not undo a deliberate collapse');
        }
        body.scrollLeft = 100;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelExplicit, true);
        assert.equal(timeline.personnelCompact, true, 'native horizontal input keeps the manual mode');
        setCompactDefault(false);
        timeline.measure();
        timeline.applyPersonnelMode();
        assert.equal(root.dataset.personnelCompact, 'true');
    });
});

test('touch, hover and keyboard focus have no personnel width handlers', () => {
    personnelHarness(({ timeline }) => {
        timeline.applyPersonnelMode();
        assert.equal(Object.hasOwn(timeline, 'pointerPersonnel'), false);
        assert.equal(Object.hasOwn(timeline, 'focusPersonnel'), false);
        assert.equal(timeline.personnelCompact, true);
        timeline.togglePersonnelColumn();
        assert.equal(timeline.personnelCompact, false);
        timeline.togglePersonnelColumn();
        assert.equal(timeline.personnelCompact, true);
    }, { compactDefault: true });
});

test('horizontal and vertical native scrolling never alter the personnel mode', () => {
    const timeline = harness();
    const body = timeline.$refs.timelineBody;
    assert.equal(timeline.personnelCompact, false);
    body.scrollTop = 180;
    timeline.syncHorizontal(body);
    assert.equal(timeline.compactRequested, false);
    body.scrollLeft = .25;
    timeline.syncHorizontal(body);
    assert.equal(timeline.compactRequested, false);
    body.scrollLeft = 120;
    timeline.syncHorizontal(body);
    assert.equal(timeline.personnelCompact, false);
    body.scrollTop = 360;
    timeline.syncHorizontal(body);
    assert.equal(timeline.personnelCompact, false);
    body.scrollLeft = 100;
    timeline.syncHorizontal(body);
    assert.equal(timeline.personnelCompact, false);
    body.scrollLeft = 101;
    timeline.syncHorizontal(body);
    assert.equal(timeline.personnelCompact, false);
});

test('collapsed staff remains collapsed through both horizontal intent directions', () => {
    personnelHarness(({ timeline }) => {
        timeline.setCompactRequested(true);
        for (const direction of [-1, 1]) {
            timeline.holdHorizontalIntent(direction);
            assert.equal(timeline.personnelCompact, true);
        }
        timeline.finishHorizontalIntent();
    });
});

test('manual staff mode has no temporary hover or focus state', () => {
    personnelHarness(({ timeline }) => {
        timeline.setCompactRequested(true);
        assert.equal(Object.hasOwn(timeline, 'personnelHovered'), false);
        assert.equal(Object.hasOwn(timeline, 'personnelFocused'), false);
        assert.equal(timeline.personnelCompact, true);
    });
});

test('each explicit header toggle permanently alternates the current staff mode', () => {
    personnelHarness(({ timeline }) => {
        timeline.setCompactRequested(true);
        timeline.togglePersonnelColumn();
        assert.equal(timeline.personnelCompact, false);
        timeline.togglePersonnelColumn();
        assert.equal(timeline.personnelCompact, true);
    });
});

test('compact mode retains day scale, event badge lanes and vertical position across repeated measurements', () => {
    personnelHarness(({ timeline, root, body }) => {
        timeline.applyPersonnelMode();
        timeline.measure();
        assert.equal(root.style.getPropertyValue('--timeline-day-width'), '360px');
        body.scrollLeft = 200;
        timeline.syncHorizontal(body, false);
        const track = timeline.$refs.timelineGrid.querySelector('.rt-personnel-timeline-track');
        const eventStyles = () => [...track.querySelectorAll('.rt-personnel-timeline-event')].map(event => event.getAttribute('style'));
        const originalEvents = eventStyles();
        const originalLanes = track.style.getPropertyValue('--timeline-lanes');
        assert.equal(Number(originalLanes), 2);
        const originalWrites = body.scrollWrites;
        timeline.setCompactRequested(true);
        timeline.applyPersonnelMode();
        timeline.measure();
        assert.equal(root.dataset.personnelCompact, 'true');
        assert.equal(root.style.getPropertyValue('--timeline-day-width'), '360px');
        assert.deepEqual(eventStyles(), originalEvents);
        assert.equal(track.style.getPropertyValue('--timeline-lanes'), originalLanes);
        assert.equal(body.scrollLeft, 200);
        assert.equal(body.scrollTop, 144);
        assert.equal(body.scrollWrites, originalWrites, 'layout must not restart native scrolling');
        timeline.setCompactRequested(false);
        timeline.applyPersonnelMode();
        timeline.measure();
        assert.equal(root.dataset.personnelCompact, 'false');
        assert.equal(root.style.getPropertyValue('--timeline-day-width'), '360px');
        assert.deepEqual(eventStyles(), originalEvents);
        assert.equal(body.scrollTop, 144);
    });
});

test('native right-edge clamping becomes a layout baseline and cannot be interpreted as a leftward gesture', () => {
    personnelHarness(({ timeline, root, body, frames }) => {
        timeline.applyPersonnelMode();
        body.scrollLeft = body.scrollWidth - body.clientWidth;
        timeline.syncHorizontal(body, false);
        assert.equal(body.scrollLeft, 1800);
        const originalWrites = body.scrollWrites;
        timeline.setCompactRequested(true);
        timeline.applyPersonnelMode();
        assert.equal(root.dataset.personnelCompact, 'true');
        assert.equal(body.scrollLeft, 1672);
        assert.equal(timeline.$refs.timelineHeader.scrollLeft, 1672);
        assert.equal(timeline.$refs.timelineScrollbar.scrollLeft, 1672);
        timeline.syncHorizontal(body); // native event generated by the layout clamp
        assert.equal(timeline.personnelCompact, true);
        assert.equal(timeline.canScrollRight, false);
        assert.equal(body.scrollWrites, originalWrites);
        assert.equal(frames.size, 0, 'mode changes need no second layout frame');
        body.scrollLeft = 1652; // actual user scroll left after the clamp
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, true);
        timeline.applyPersonnelMode();
        assert.equal(body.scrollLeft, 1652);
        assert.equal(timeline.canScrollRight, true);
    });
});

test('delayed native end snapping after collapse and expansion does not reverse personnel mode or replay a clamped footer mirror', () => {
    personnelHarness(({ timeline, root, body }) => {
        const scrollbar = timeline.$refs.timelineScrollbar;
        timeline.applyPersonnelMode();
        timeline.measure();
        body.nativeOffset = 1800;
        timeline.syncHorizontal(body);
        timeline.setCompactRequested(true);
        assert.equal(timeline.personnelCompact, true);
        timeline.applyPersonnelMode();
        assert.equal(root.dataset.personnelCompact, 'true');
        assert.equal(body.scrollLeft, 1800, 'the body has not applied its native layout correction yet');
        assert.equal(scrollbar.scrollLeft, 1672, 'the footer may already be clamped to its smaller range');
        timeline.measure(); // ResizeObserver may measure before the pending native body scroll.
        timeline.syncHorizontal(scrollbar);
        assert.equal(body.scrollLeft, 1800, 'a clamped mirrored footer event must not restart the body scroll');
        assert.equal(body.scrollWrites, 0);
        body.nativeOffset = 1672;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, true, 'delayed native collapse adjustment must not expand staff');
        assert.equal(timeline.$refs.timelineHeader.scrollLeft, 1672);
        assert.equal(scrollbar.scrollLeft, 1672);

        timeline.setCompactRequested(false);
        timeline.applyPersonnelMode();
        assert.equal(root.dataset.personnelCompact, 'false');
        assert.equal(body.scrollLeft, 1672, 'the expanded range snaps to its end in a later native event');
        timeline.measure();
        body.nativeOffset = 1800;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, false, 'delayed native expansion adjustment must not collapse staff');
        assert.equal(timeline.$refs.timelineHeader.scrollLeft, 1800);
        assert.equal(scrollbar.scrollLeft, 1800);
        assert.equal(body.scrollWrites, 0);

        body.nativeOffset = 1780;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, false);
        body.nativeOffset = 1800;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, false, 'ordinary user input keeps the manual expansion');
        timeline.applyPersonnelMode();
        body.nativeOffset = 1672;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, false);
        body.nativeOffset = 1652;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, false, 'actual user left input keeps the manual expansion');
        assert.equal(body.scrollTop, 144);
        assert.equal(root.style.getPropertyValue('--timeline-day-width'), '360px');
    }, { deferredNativeScroll: true });
});

test('measurement rebases horizontal position without inventing a direction or removing an active compact preference', () => {
    personnelHarness(({ timeline, body }) => {
        body.scrollLeft = 240;
        timeline.measure();
        assert.equal(timeline.personnelCompact, false);
        timeline.setCompactRequested(true);
        body.scrollLeft = 220;
        timeline.measure();
        assert.equal(timeline.personnelCompact, true);
        body.scrollLeft = 210;
        timeline.syncHorizontal(body);
        assert.equal(timeline.personnelCompact, true);
    });
});

test('mobile day sizing preserves both ordinary and workload-enabled full staff widths in compact mode', () => {
    for (const [fullNameWidth, expected] of [[124, 196], [170, 150]]) {
        personnelHarness(({ timeline, root }) => {
            timeline.applyPersonnelMode();
            timeline.measure();
            assert.equal(root.style.getPropertyValue('--timeline-day-width'), `${expected}px`);
            timeline.setCompactRequested(true);
            timeline.applyPersonnelMode();
            timeline.measure();
            assert.equal(root.style.getPropertyValue('--timeline-day-width'), `${expected}px`);
        }, { clientWidth: 320, fullNameWidth });
    }
});

test('body scroll mirrors header and footer, with honest edge indicators', () => {
    const timeline = harness();
    const { timelineBody: body, timelineHeader: header, timelineScrollbar: scrollbar } = timeline.$refs;
    timeline.syncHorizontal(body);
    assert.equal(timeline.canScrollLeft, false);
    assert.equal(timeline.canScrollRight, true);
    for (const offset of [200, 400, 0]) {
        body.scrollLeft = offset;
        timeline.syncHorizontal(body);
        assert.equal(header.scrollLeft, offset);
        assert.equal(scrollbar.scrollLeft, offset);
        assert.equal(timeline.canScrollLeft, offset > 0);
        assert.equal(timeline.canScrollRight, offset < 400);
    }
});

test('mirrored footer events do not cancel smooth body scrolling; native footer input still works', () => {
    const timeline = harness();
    const { timelineBody: body, timelineScrollbar: scrollbar } = timeline.$refs;
    body.scrollLeft = 80;
    timeline.syncHorizontal(body);
    timeline.setCompactRequested(false);
    body.scrollLeft = 100; // next animation frame, before the mirrored event arrives
    timeline.syncHorizontal(scrollbar);
    assert.equal(body.scrollLeft, 100);
    assert.equal(timeline.personnelCompact, false, 'mirrored event must not be interpreted as a new user direction');
    timeline.syncHorizontal(body);
    assert.equal(timeline.personnelCompact, false);
    scrollbar.scrollLeft = 300; // user moves the bottom scrollbar
    timeline.syncHorizontal(scrollbar);
    assert.equal(body.scrollLeft, 300);
    assert.equal(timeline.$refs.timelineHeader.scrollLeft, 300);
    scrollbar.scrollLeft = 200;
    timeline.syncHorizontal(scrollbar);
    assert.equal(body.scrollLeft, 200);
    assert.equal(timeline.personnelCompact, false);
});

test('non-overflowing ranges show neither direction indicator', () => {
    const timeline = harness();
    timeline.$refs.timelineBody.scrollWidth = 1180;
    timeline.syncHorizontal(timeline.$refs.timelineBody);
    assert.equal(timeline.canScrollLeft, false);
    assert.equal(timeline.canScrollRight, false);
});

test('destroy disconnects observers and cancels pending layout work', () => {
    const timeline = harness();
    let disconnected = false;
    let contentDisconnected = false;
    let cancelled;
    timeline.observer = { disconnect() { disconnected = true; } };
    timeline.contentObserver = { disconnect() { contentDisconnected = true; } };
    timeline.resizeFrame = 12;
    const previous = globalThis.cancelAnimationFrame;
    globalThis.cancelAnimationFrame = (id) => { cancelled = id; };
    try { timeline.destroy(); } finally { globalThis.cancelAnimationFrame = previous; }
    assert.equal(disconnected, true);
    assert.equal(contentDisconnected, true);
    assert.equal(cancelled, 12);
});

test('a focused day outside the visible days is scrolled to its start, a visible one stays put', () => {
    // 7 days à 200px, 3 visible, currently at Monday.
    assert.equal(timelineFocusOffset(5, 200, 0, 600, 800), 800);
    assert.equal(timelineFocusOffset(4, 200, 0, 600, 800), 800);
    assert.equal(timelineFocusOffset(1, 200, 0, 600, 800), null);
    assert.equal(timelineFocusOffset(2, 200, 0, 600, 800), null);
    assert.equal(timelineFocusOffset(0, 200, 400, 600, 800), 0);
    assert.equal(timelineFocusOffset(-1, 200, 0, 600, 800), null);
    assert.equal(timelineFocusOffset(3, 0, 0, 600, 800), null);
    assert.equal(timelineFocusOffset(1, 200, 250, 600, 800), null, 'left partial overlap stays still');
    assert.equal(timelineFocusOffset(4, 200, 250, 600, 800), null, 'right partial overlap stays still');
    assert.equal(timelineFocusOffset(1, 200, 399.9, 200, 800), 200, 'a subpixel border sliver must not suppress revealing the actual day');
    assert.equal(timelineFocusOffset(3, 200, 400.1, 200, 800), 600);
    assert.equal(timelineFocusOffset(1, 200, 399, 200, 800), 200, 'a single border pixel is not usable day content');
    assert.equal(timelineFocusOffset(1, 200, 398.9, 200, 800), null, 'a genuinely visible partial day stays still');
    assert.equal(timelineFocusOffset(1, 200, 400, 200, 800), 200, 'touching edges without overlap is offscreen');
    assert.equal(timelineFocusOffset(3, NaN, 0, 600, 800), null);
});

function distributionFocusHarness(run, { reduced = true } = {}) {
    personnelHarness(({ timeline, root, body, document }) => {
        root.dataset.timelinePeriodOwner = 'distribution-owner';
        let dates = Array.from({ length: 7 }, (_, index) => `2026-10-${String(5 + index).padStart(2, '0')}`);
        const header = { scrollLeft: 0, clientWidth: 720,
            querySelectorAll: () => dates.map(date => ({ dataset: { timelineDate: date } })) };
        timeline.$refs.timelineHeader = header;
        const scrolls = [];
        const directions = [];
        body.scrollTo = options => { scrolls.push(options); body.scrollLeft = options.left; };
        timeline.holdHorizontalIntent = direction => directions.push(direction);
        const previous = Object.getOwnPropertyDescriptor(globalThis, 'matchMedia');
        globalThis.matchMedia = () => ({ matches: reduced });
        const click = (shiftId = 81, date = '2026-10-10', selected = false, owner = 'distribution-owner') =>
            timeline.requestDistributionFocus({ owner, shiftId, date, selected });
        const confirm = (shiftId = 81, date = '2026-10-10') => {
            root.dataset.timelineFocusShiftId = String(shiftId);
            root.dataset.timelineFocusDate = date;
        };
        try {
            timeline.measure();
            run({ timeline, root, body, document, header, scrolls, directions, click, confirm,
                setDates: values => { dates = values; } });
        } finally {
            timeline.destroy();
            if (previous) Object.defineProperty(globalThis, 'matchMedia', previous);
            else delete globalThis.matchMedia;
        }
    });
}

test('restored server selection and sidebar hover never create automatic timeline focus', () => {
    distributionFocusHarness(({ timeline, document, confirm, scrolls }) => {
        confirm();
        const sidebarItem = document.createElement('button');
        document.body.append(sidebarItem);
        for (const type of ['pointerover', 'pointerout']) {
            sidebarItem.dispatchEvent(new document.defaultView.Event(type));
            timeline.measure();
        }
        assert.equal(scrolls.length, 0, 'a focused server render without an actual sidebar click must not scroll');
        assert.equal(Object.hasOwn(timeline, 'distributionFocusIntent'), false);
    });
});

test('a sidebar click navigates immediately before server confirmation and later renders never replay it', () => {
    distributionFocusHarness(({ timeline, body, document, click, confirm, scrolls, directions, setDates }) => {
        assert.equal(click(), true);
        assert.deepEqual(scrolls, [{ left: 1800, behavior: 'instant' }]);
        assert.equal(body.scrollLeft, 1800, 'presentation moves before any ranking/selection response');
        assert.deepEqual(directions, [], 'focus navigation does not create a personnel-direction preference');
        confirm();
        timeline.measure();
        assert.equal(scrolls.length, 1);
        body.scrollLeft = 0;
        setDates(['2026-10-06', '2026-10-07', '2026-10-08', '2026-10-09', '2026-10-10', '2026-10-11']);
        const sidebarItem = document.createElement('button');
        document.body.append(sidebarItem);
        sidebarItem.dispatchEvent(new document.defaultView.Event('pointerover'));
        timeline.measure();
        timeline.measure();
        assert.equal(scrolls.length, 1, 'changed scaffold indices, hover-induced layout and later morphs cannot replay a consumed click');
        assert.equal(body.scrollLeft, 0);
    });
});

test('different clicked shifts on one day and deselect-then-reselect may navigate anew without waiting for server state', () => {
    distributionFocusHarness(({ timeline, body, click, confirm, scrolls }) => {
        click(); confirm(); timeline.measure();
        body.scrollLeft = 0;
        click(82); confirm(82); timeline.measure();
        assert.equal(scrolls.length, 2, 'same date does not deduplicate a different clicked shift');
        click(82, '2026-10-10', true);
        body.scrollLeft = 0;
        timeline.measure();
        assert.equal(scrolls.length, 2, 'deselection never scrolls');
        click(82); timeline.measure();
        assert.equal(scrolls.length, 3, 'reselecting after deselection may focus again');
    });
});

test('absent dates and zero-size geometry are ignored without a server-confirmed replay; a new valid click still works', () => {
    distributionFocusHarness(({ timeline, body, header, click, confirm, scrolls, setDates }) => {
        setDates(['2026-10-05']);
        click(); confirm();
        timeline.measure();
        assert.equal(scrolls.length, 0);
        setDates(Array.from({ length: 7 }, (_, index) => `2026-10-${String(5 + index).padStart(2, '0')}`));
        header.clientWidth = 0;
        click();
        timeline.measure();
        assert.equal(scrolls.length, 0);
        header.clientWidth = 720;
        timeline.measure();
        assert.equal(scrolls.length, 0, 'later valid geometry cannot retry a consumed click automatically');
        click();
        assert.deepEqual(scrolls, [{ left: 1800, behavior: 'instant' }]);
        assert.equal(body.scrollTop, 144);
    }, { reduced: true });
});

test('full and genuinely visible partial-edge days cause absolutely no scroll or personnel-mode change', () => {
    for (const [offset, date] of [[0, '2026-10-06'], [500, '2026-10-06'], [500, '2026-10-08'],
        [718.9, '2026-10-06'], [721.1, '2026-10-09']]) {
        distributionFocusHarness(({ timeline, body, click, confirm, scrolls, directions }) => {
            body.scrollLeft = offset;
            const writes = body.scrollWrites;
            const compact = timeline.compactRequested;
            click(81, date);
            assert.equal(body.scrollLeft, offset);
            assert.equal(body.scrollWrites, writes);
            assert.equal(scrolls.length, 0);
            assert.deepEqual(directions, []);
            assert.equal(timeline.compactRequested, compact);
            body.scrollLeft = 1800;
            confirm(81, date); timeline.measure();
            assert.equal(scrolls.length, 0, 'manual movement and delayed confirmation cannot retry a visible click');
        });
    }
});

test('unscoped or malformed sidebar focus requests cannot navigate and disposed timelines ignore late clicks', () => {
    distributionFocusHarness(({ timeline, click, scrolls }) => {
        for (const values of [[81, '2026-10-10', false, 'another-owner'], [0], [-1], ['81'], [1.5],
            [81, '2026-02-30'], [81, '2026-10-10', undefined], [81, '2026-10-10', 'false']]) {
            // Missing selected must be tested explicitly rather than filled by the helper's default.
            const [shiftId, date = '2026-10-10', selected = false, owner = 'distribution-owner'] = values;
            if (values.length === 3 && values[2] === undefined) {
                assert.equal(timeline.requestDistributionFocus({ owner, shiftId, date }), false);
            } else assert.equal(click(shiftId, date, selected, owner), false);
            assert.equal(scrolls.length, 0);
        }
        click();
        assert.equal(click(81, '2026-10-10', false, 'another-owner'), false);
        assert.equal(scrolls.length, 1, 'another timeline must not navigate this one');
        timeline.destroy();
        assert.equal(click(), false, 'detached timelines ignore late clicks');
    });
});
