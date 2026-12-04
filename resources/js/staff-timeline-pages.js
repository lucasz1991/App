// Read against the last signed Livewire state without joining or changing a UI commit.
export async function readStaffTimeline(wire, read, args, signal) {
    const component = wire.__instance;
    const url = component.el.querySelector('[data-staff-read-url]').dataset.staffReadUrl;
    const token = document.querySelector('meta[name="csrf-token"]')?.content
        || document.querySelector('[data-csrf]')?.dataset.csrf || window.livewireScriptConfig?.csrf;
    const response = await fetch(url, {
        method: 'POST', credentials: 'same-origin', signal,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify({ read, snapshot: component.snapshotEncoded, ...args }),
    });
    if (!response.ok || response.redirected) {
        const error = new Error('Zeitleiste konnte nicht gelesen werden');
        error.status = response.redirected ? 401 : response.status;
        const retryAfter = response.headers.get('Retry-After');
        error.retryAfter = retryAfter && (/^\d+$/.test(retryAfter) ? Number(retryAfter) * 1000 : Date.parse(retryAfter) - Date.now());
        throw error;
    }
    return response.json();
}

// The cursor identifies the last acknowledged person in (name, id) order.
// A parent render owns the grid again as soon as its commit starts.
export function bindStaffPages(root, body, grid, wire) {
    let flight = null, retryTimer = null, frame = null, commits = 0, failures = 0, disposed = false, stopped = false;
    const nearEnd = () => body.scrollHeight - body.clientHeight - body.scrollTop <= body.clientHeight;
    function cancel() {
        clearTimeout(retryTimer);
        retryTimer = null;
        flight?.abort();
        flight = null;
    }
    function schedule() {
        if (frame !== null || disposed) return;
        frame = requestAnimationFrame(() => { frame = null; void load(); });
    }
    async function load() {
        const cursor = root.dataset.staffNext;
        if (disposed || commits || stopped || retryTimer !== null || flight || !cursor || cursor === 'null'
            || document.hidden || !navigator.onLine || root.dataset.contentLoading === 'true' || !nearEnd()) return;
        const controller = new AbortController();
        flight = controller;
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            const after = JSON.parse(cursor);
            const page = await readStaffTimeline(wire, 'rows', { after }, controller.signal);
            if (flight !== controller || !root.isConnected || root.dataset.contentLoading === 'true' || root.dataset.staffNext !== cursor) return;
            if (typeof page.html !== 'string' || (page.next !== null && (!Number.isInteger(page.next?.id)
                || typeof page.next.name !== 'string' || (page.next.name === after.name && page.next.id === after.id)))) throw new Error('Ungültiger Folgeblock');
            const buffer = document.createElement('template');
            buffer.innerHTML = page.html;
            // Employees renamed during pagination may cross a cursor. Keep their existing DOM and keyboard focus.
            const known = new Set([...grid.querySelectorAll(':scope > [data-staff-row]')].map(el => el.dataset.staffRow));
            const persons = buffer.content.querySelectorAll('[data-staff-row]');
            if (!persons.length && page.next !== null) throw new Error('Zeilen fehlen');
            for (const person of persons) {
                if (known.has(person.dataset.staffRow)) {
                    person.nextElementSibling?.remove();
                    person.remove();
                } else known.add(person.dataset.staffRow);
            }
            if (buffer.content.querySelector('[data-staff-row]')) {
                grid.append(buffer.content);
                const number = Number(root.dataset.staffPage) + 1;
                root.dataset.staffPage = String(number);
                wire.$set('paginators.staffPage', number, false);
            }
            root.dataset.staffNext = JSON.stringify(page.next);
            failures = 0;
            schedule();
        } catch (error) {
            if (flight !== controller) return;
            if ([400, 401, 403, 405, 419, 422].includes(error.status)) {
                stopped = true;
                return;
            }
            const backoff = Math.min(30000, 500 * 2 ** Math.min(failures++, 6));
            retryTimer = setTimeout(() => { retryTimer = null; schedule(); }, Math.max(backoff, error.retryAfter || 0));
        } finally {
            clearTimeout(timeout);
            if (flight === controller) flight = null;
        }
    }
    function resume() {
        if (document.hidden || !navigator.onLine) { cancel(); return; }
        stopped = false;
        clearTimeout(retryTimer);
        retryTimer = null;
        schedule();
    }
    const unbindCommit = wire.$hook('commit', ({ succeed, fail }) => {
        commits++;
        cancel();
        // Livewire runs the morph in a microtask after the response hooks.
        const finish = () => setTimeout(() => {
            commits--; stopped = false; failures = 0; schedule();
        }, 0);
        succeed(finish);
        fail(finish);
    });
    const scope = new MutationObserver(() => {
        if (root.dataset.contentLoading === 'true') cancel();
        else schedule();
    });
    scope.observe(root, { attributes: true, attributeFilter: ['data-content-loading', 'data-staff-next'] });
    const resized = new ResizeObserver(schedule);
    resized.observe(body);
    body.addEventListener('scroll', schedule, { passive: true });
    document.addEventListener('visibilitychange', resume);
    window.addEventListener('online', resume);
    window.addEventListener('offline', resume);
    schedule();
    return () => {
        disposed = true;
        cancel();
        if (frame !== null) cancelAnimationFrame(frame);
        resized.disconnect();
        scope.disconnect();
        unbindCommit?.();
        body.removeEventListener('scroll', schedule);
        document.removeEventListener('visibilitychange', resume);
        window.removeEventListener('online', resume);
        window.removeEventListener('offline', resume);
    };
}
