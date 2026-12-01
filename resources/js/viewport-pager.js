const integer = (value, fallback = 0) => Number.isFinite(Number(value)) ? Math.max(0, Math.floor(Number(value))) : fallback;

export function rowsThatFit(heights, available, maximum = 3, gap = 0) {
    const height = Math.max(44, ...heights.filter(value => Number.isFinite(value) && value > 0));
    return Math.max(1, Math.min(Math.max(1, integer(maximum, 3)), Math.floor((Math.max(0, available) + gap) / (height + gap))));
}

export function pageWindow({ loaded = 0, total = loaded, serverPage = 1, serverSize = loaded, localPage = 0, rows = 3 } = {}) {
    loaded = integer(loaded); total = integer(total); rows = Math.max(1, integer(rows, 3));
    serverPage = Math.max(1, integer(serverPage, 1)); serverSize = Math.max(1, integer(serverSize, loaded || 1));
    const pages = Math.max(1, Math.ceil(loaded / rows));
    localPage = Math.min(integer(localPage), pages - 1);
    const offset = localPage * rows;
    const first = loaded ? (serverPage - 1) * serverSize + offset + 1 : 0;
    const last = loaded ? Math.min(total, first + Math.min(rows, loaded - offset) - 1) : 0;
    return { localPage, pages, offset, first, last, total, previous: localPage > 0 || serverPage > 1, next: offset + rows < loaded || serverPage * serverSize < total };
}

/** Presentation only: pages authorized rows already returned by the native paginator. */
export function viewportPager(config = {}) {
    return {
        page: 0, pageSize: 3, loaded: 0, meta: { total: 0, serverPage: 1, serverSize: 1 }, pending: false, error: '',
        _destroyed: false, _frame: null, _observer: null, _resize: null, _onResize: null, _serverDirection: 0, _signature: '',
        init() {
            this.pageSize = Math.max(1, integer(config.mobileRows, 3));
            this._onResize = () => this.schedule();
            window.addEventListener('resize', this._onResize);
            this._resize = new ResizeObserver(() => this.schedule());
            this._resize.observe(this.$refs.viewport);
            this._observer = new MutationObserver(records => {
                if (records.some(record => record.type === 'attributes' || this.$refs.viewport.contains(record.target))) this.schedule();
            });
            this._observer.observe(this.$el, { childList: true, subtree: true, characterData: true, attributes: true,
                attributeFilter: ['data-vp-total', 'data-vp-server-page', 'data-vp-server-size'] });
            document.fonts?.ready.then(() => { if (!this._destroyed) this.schedule(); });
            this.$nextTick(() => { if (!this._destroyed) this.schedule(); });
        },
        nodes() { return [...this.$refs.viewport.querySelectorAll('[data-viewport-item]')].filter(node => node.closest('[data-viewport-pager]') === this.$el); },
        schedule() {
            if (this._destroyed || this._frame !== null) return;
            this._frame = requestAnimationFrame(() => { this._frame = null; if (!this._destroyed) this.refresh(); });
        },
        refresh() {
            if (this._destroyed) return;
            const viewport = this.$refs.viewport;
            if (!viewport || viewport.clientHeight < 1) return;
            const nodes = this.nodes();
            const focusedIndex = nodes.findIndex(node => node.contains(document.activeElement));
            const available = viewport.clientHeight;
            const hidden = nodes.map(node => node.hidden);
            nodes.forEach(node => { node.hidden = false; });
            const heights = nodes.map(node => node.getBoundingClientRect().height);
            const list = viewport.querySelector('[data-viewport-items]');
            const gap = list ? parseFloat(getComputedStyle(list).rowGap) || 0 : 0;
            nodes.forEach((node, index) => { node.hidden = hidden[index]; });
            const previousOffset = this.page * this.pageSize;
            const maximum = window.matchMedia('(min-width: 768px)').matches ? config.desktopRows : config.mobileRows;
            this.pageSize = rowsThatFit(heights.length ? heights : [Number(config.minHeight) || 68], available, maximum || 3, gap);
            const oldServer = this.meta.serverPage;
            this.loaded = nodes.length;
            this.meta = {
                total: integer(this.$el.dataset.vpTotal, nodes.length),
                serverPage: Math.max(1, integer(this.$el.dataset.vpServerPage, 1)),
                serverSize: config.pageName ? Math.max(1, integer(this.$el.dataset.vpServerSize, nodes.length || 1)) : Math.max(1, nodes.length),
            };
            const signature = nodes.map(node => node.getAttribute('wire:key') || node.id || node.textContent.trim()).join('|');
            if (oldServer !== this.meta.serverPage) {
                this.page = this._serverDirection < 0 ? Math.max(0, Math.ceil(nodes.length / this.pageSize) - 1) : 0;
                this._serverDirection = 0;
            } else if (this._signature && this._signature !== signature && !this.pending) {
                this.page = 0;
            } else {
                this.page = Math.floor(previousOffset / this.pageSize);
            }
            this._signature = signature;
            this.paint();
            if (focusedIndex >= 0 && nodes[focusedIndex].hidden) this.focusFirst();
        },
        range() { return pageWindow({ loaded: this.loaded, ...this.meta, localPage: this.page, rows: this.pageSize }); },
        paint() {
            const state = this.range(); this.page = state.localPage;
            this.nodes().forEach((node, index) => { node.hidden = index < state.offset || index >= state.offset + this.pageSize; });
        },
        caption() { const state = this.range(); return `${state.first}–${state.last} von ${state.total}`; },
        focusFirst() {
            this.$nextTick(() => {
                if (this._destroyed) return;
                this.$refs.viewport.scrollTop = 0;
                const row = this.nodes().find(node => !node.hidden);
                (row?.querySelector('button:not([disabled]),a[href],input:not([disabled])') || this.$refs.viewport).focus({ preventScroll: true });
            });
        },
        async turn(direction) {
            if (this._destroyed || this.pending || (direction < 0 ? !this.range().previous : !this.range().next)) return;
            this.error = '';
            const local = this.page + direction;
            if (local >= 0 && local < this.range().pages) { this.page = local; this.paint(); this.focusFirst(); return; }
            if (!config.pageName || !this.$wire) return;
            this.pending = true; this._serverDirection = direction;
            try {
                await this.$wire.setPage(this.meta.serverPage + direction, config.pageName);
                if (this._destroyed) return;
                this.refresh(); this.focusFirst();
            } catch {
                this._serverDirection = 0; this.error = 'Die Seite konnte nicht geladen werden. Bitte erneut versuchen.';
            } finally { this.pending = false; }
        },
        destroy() {
            this._destroyed = true;
            if (this._frame !== null) cancelAnimationFrame(this._frame);
            this._resize?.disconnect(); this._observer?.disconnect();
            window.removeEventListener('resize', this._onResize);
        },
    };
}
