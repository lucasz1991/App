/** Presentation only: one native form, its original Livewire action and values. */
const controls = 'input,select,textarea';

export function reviewFieldValue(field) {
    if (field.dataset.reviewValue !== undefined) return field.dataset.reviewValue || 'Keine Angabe';
    const values = [];
    for (const control of field.querySelectorAll(controls)) {
        if (control.disabled || ['hidden', 'button', 'submit', 'file'].includes(control.type)) continue;
        if (control.type === 'radio') {
            if (control.checked) values.push(control.closest('label')?.querySelector('span')?.textContent?.trim() || control.value);
        } else if (control.type === 'checkbox') {
            values.push(control.checked ? (field.dataset.reviewChecked || 'Ja') : (field.dataset.reviewUnchecked || 'Nein'));
        } else if (control.tagName === 'SELECT') {
            const option = [...control.options].find(item => item.value === control.value);
            values.push(option?.textContent?.trim() || control.value);
        } else {
            values.push(String(control.value || '').trim());
        }
    }
    return [...new Set(values.filter(Boolean))].join(' · ') || 'Keine Angabe';
}

export function employeeFormSteps({ steps = 3 } = {}) {
    return {
        step: 0,
        steps: Math.max(2, Math.min(5, Number(steps) || 3)),
        reviewRows: [],
        clientValidation: '',
        awaitingValidation: false,
        _observer: null,
        _frame: null,
        _invalidControl: null,
        init() {
            this.$el.dataset.formStepsReady = 'true';
            this.$nextTick(() => { this.openErrors(false); this.emit(); });
            this.$watch('show', value => {
                if (!value) return;
                this.awaitingValidation = false;
                this.clientValidation = '';
                this.step = 0;
                this.$nextTick(() => { this.openErrors(false); this.emit(); });
            });
            if (typeof MutationObserver !== 'undefined') {
                this._observer = new MutationObserver(() => {
                    if (!this.awaitingValidation || this._frame !== null) return;
                    this._frame = requestAnimationFrame(() => {
                        this._frame = null;
                        this.openErrors(true);
                    });
                });
                this._observer.observe(this.$el.closest('[data-rt-modal-panel]') || this.$el, {
                    childList: true, subtree: true, attributes: true, attributeFilter: ['aria-invalid'],
                });
            }
        },
        destroy() {
            this._observer?.disconnect();
            if (this._frame !== null) cancelAnimationFrame(this._frame);
        },
        emit() {
            this.$el.dataset.formStep = String(this.step);
            this.$el.dataset.formStepCount = String(this.steps);
            this.$dispatch('employee-form-step', { id: this.$el.id, step: this.step, steps: this.steps });
        },
        panels() { return [...this.$el.querySelectorAll('[data-form-step]')]; },
        select(index, focus = true) {
            this.clientValidation = '';
            this.step = Math.max(0, Math.min(this.steps - 1, Number(index) || 0));
            if (this.step === this.steps - 1) this.collectReview();
            this.emit();
            this.$nextTick(() => {
                const panel = this.panels().find(item => Number(item.dataset.formStep) === this.step);
                const body = this.$el.closest('.rt-modal-content');
                if (body) body.scrollTop = 0;
                if (focus) panel?.querySelector('[data-step-heading]')?.focus({ preventScroll: true });
            });
        },
        collectReview() {
            this.reviewRows = [...this.$el.querySelectorAll('[data-review-label], [data-review-section] label[for]')].map(node => ({
                label: node.dataset.reviewLabel || node.textContent.trim(),
                value: reviewFieldValue(node.tagName === 'LABEL' ? node.parentElement : node),
            }));
        },
        next() {
            if (this.step >= this.steps - 1) return;
            // Commit the existing native date-field's typed value before changing panels.
            if (this.$el.contains(document.activeElement)) document.activeElement?.blur();
            const panel = this.panels().find(item => Number(item.dataset.formStep) === this.step);
            for (const control of panel?.querySelectorAll(controls) || []) {
                if (control.disabled || !control.willValidate || control.checkValidity()) continue;
                this.revealInvalid(control);
                control.reportValidity?.();
                return;
            }
            this.select(this.step + 1);
        },
        previous() { this.select(this.step - 1); },
        navigate(event) {
            if (event.detail?.id !== this.$el.id) return;
            if (event.detail.direction === 'next') this.next();
            if (event.detail.direction === 'previous') this.previous();
        },
        implicitSubmit(event) {
            if (this.step >= this.steps - 1 || event.target?.tagName !== 'INPUT'
                || ['checkbox', 'radio', 'button', 'submit'].includes(event.target.type)) return;
            event.preventDefault();
            event.stopImmediatePropagation();
            this.next();
        },
        submit(event) {
            if (this.step < this.steps - 1) {
                event.preventDefault();
                event.stopImmediatePropagation();
                this.next();
                return;
            }
            this.awaitingValidation = true;
        },
        revealInvalid(control) {
            const panel = control?.closest('[data-form-step]');
            if (!panel) return;
            this.select(Number(panel.dataset.formStep), false);
            const detail = control.closest('details');
            if (detail) detail.open = true;
            this.$nextTick(() => control.focus?.({ preventScroll: false }));
        },
        onInvalid(event) {
            // Browsers report every invalid form control in one batch; reveal its first field.
            // Cancel immediate browser focus: the field may still be hidden until Alpine's next tick.
            event.preventDefault?.();
            if (this._invalidControl) return;
            this._invalidControl = event.target;
            this.revealInvalid(event.target);
            this.clientValidation = event.target.validationMessage || 'Bitte fülle die markierte Angabe vollständig aus.';
            queueMicrotask(() => { this._invalidControl = null; });
        },
        openErrors(focus = true) {
            const first = this.panels().find(panel => panel.querySelector('[aria-invalid="true"], [role="alert"]'));
            if (!first) {
                const feedback = this.$el.closest('.rt-modal-content')?.querySelector('[role="alert"]');
                if (!this.awaitingValidation || !feedback) return;
                this.awaitingValidation = false;
                if (focus) this.$nextTick(() => {
                    feedback.setAttribute('tabindex', '-1');
                    feedback.focus({ preventScroll: false });
                });
                return;
            }
            this.awaitingValidation = false;
            const control = first.querySelector('[aria-invalid="true"]')
                || first.querySelector(controls);
            this.select(Number(first.dataset.formStep), false);
            const detail = control?.closest('details');
            if (detail) detail.open = true;
            if (focus) this.$nextTick(() => control?.focus?.({ preventScroll: false }));
        },
    };
}

export function employeeFormStepsFooter({ formId, steps = 3 } = {}) {
    return {
        formId, step: 0, steps,
        init() {
            this.$nextTick(() => {
                const form = document.getElementById(this.formId);
                if (form) this.sync({ id: this.formId, step: Number(form.dataset.formStep || 0), steps: Number(form.dataset.formStepCount || this.steps) });
            });
        },
        sync(detail) {
            if (detail?.id !== this.formId) return;
            this.step = Math.max(0, Number(detail.step) || 0);
            this.steps = Math.max(2, Number(detail.steps) || 3);
        },
        navigate(direction) { this.$dispatch('employee-form-navigate', { id: this.formId, direction }); },
    };
}
