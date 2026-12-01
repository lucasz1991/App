import assert from 'node:assert/strict';
import test from 'node:test';
import { parseHTML } from 'linkedom';
import { employeeFormSteps, employeeFormStepsFooter, reviewFieldValue } from '../../resources/js/employee-form-steps.js';

function fixture() {
    const { document } = parseHTML(`<div class="rt-modal-content"><form id="absence">
        <section data-form-step="0"><h3 data-step-heading>Zeitraum</h3><div data-review-label="Beginn"><input value="07.12.2026" required></div></section>
        <section data-form-step="1"><h3 data-step-heading>Angaben</h3><details><div data-review-label="Zeitzone"><input value="Europe/Berlin" required></div></details><div data-review-label="Notiz"><textarea>Eine Notiz</textarea></div></section>
        <section data-form-step="2"><h3 data-step-heading>Prüfen</h3></section>
    </form></div>`);
    globalThis.document = document;
    const form = document.getElementById('absence');
    const dispatched = [];
    const state = Object.assign(employeeFormSteps(), {
        $el: form, $nextTick: callback => callback(), $dispatch: (name, detail) => dispatched.push({ name, detail }),
        $watch: () => {},
    });
    for (const control of form.querySelectorAll('input,textarea')) {
        control.willValidate = true;
        control.checkValidity = () => true;
        control.focus = () => { document.focusedControl = control; };
    }
    return { document, form, state, dispatched };
}

test('Weiter validates only its current step, blocks invalid data and never submits', () => {
    const { form, state } = fixture();
    const first = form.querySelector('input');
    first.checkValidity = () => false;
    let reported = 0;
    first.reportValidity = () => reported++;
    state.next();
    assert.equal(state.step, 0);
    assert.equal(reported, 1);
    assert.equal(state.awaitingValidation, false);
    first.checkValidity = () => true;
    form.querySelector('[data-form-step="1"] input').checkValidity = () => false;
    state.next();
    assert.equal(state.step, 1);
});

test('early native submit and Enter advance instead of reaching the server action', () => {
    const { form, state } = fixture();
    let prevented = 0;
    const event = { preventDefault: () => prevented++, stopImmediatePropagation() {}, target: form.querySelector('input') };
    state.submit(event);
    assert.equal(prevented, 1);
    assert.equal(state.step, 1);
    state.implicitSubmit(event);
    assert.equal(prevented, 2);
    assert.equal(state.step, 2);
    state.submit(event);
    assert.equal(prevented, 2);
    assert.equal(state.awaitingValidation, true);
});

test('Back retains edited native values and the final review reads those exact values', () => {
    const { form, state } = fixture();
    const input = form.querySelector('input');
    input.value = '11.12.2026';
    state.select(1);
    state.previous();
    assert.equal(input.value, '11.12.2026');
    state.select(2);
    assert.deepEqual(state.reviewRows, [
        { label: 'Beginn', value: '11.12.2026' },
        { label: 'Zeitzone', value: 'Europe/Berlin' },
        { label: 'Notiz', value: 'Eine Notiz' },
    ]);
});

test('a later server error reveals its step and opens collapsed field details', () => {
    const { document, form, state } = fixture();
    const invalid = form.querySelector('[data-form-step="1"] input');
    invalid.setAttribute('aria-invalid', 'true');
    state.awaitingValidation = true;
    state.openErrors(true);
    assert.equal(state.step, 1);
    assert.equal(invalid.closest('details').open, true);
    assert.equal(document.focusedControl, invalid);
    assert.equal(state.awaitingValidation, false);
});

test('native constraint errors in an inactive panel reveal that panel before focus', () => {
    const { document, form, state } = fixture();
    state.select(2);
    const first = form.querySelector('input');
    state.revealInvalid(first);
    assert.equal(state.step, 0);
    assert.equal(document.focusedControl, first);
});

test('a native batch of invalid fields stays on its first error', async () => {
    const { document, form, state } = fixture();
    state.select(2);
    const fields = form.querySelectorAll('input');
    let prevented = false;
    fields[0].validationMessage = 'Beginn fehlt';
    state.onInvalid({ target: fields[0], preventDefault() { prevented = true; } });
    state.onInvalid({ target: fields[1] });
    assert.equal(state.step, 0);
    assert.equal(document.focusedControl, fields[0]);
    assert.equal(prevented, true);
    assert.equal(state.clientValidation, 'Beginn fehlt');
    await Promise.resolve();
    state.onInvalid({ target: fields[1] });
    assert.equal(state.step, 1);
});

test('a server workflow error outside the form receives focus without resetting its values', () => {
    const { document, form, state } = fixture();
    const notice = document.createElement('p');
    notice.setAttribute('role', 'alert');
    notice.textContent = 'Der Zeitraum überschneidet sich.';
    notice.focus = () => { document.focusedControl = notice; };
    form.before(notice);
    state.select(2);
    state.awaitingValidation = true;
    state.openErrors(true);
    assert.equal(state.step, 2);
    assert.equal(document.focusedControl, notice);
    assert.equal(state.awaitingValidation, false);
});

test('independent modal footer IDs cannot navigate or update another form', () => {
    const { state } = fixture();
    state.navigate({ detail: { id: 'another-form', direction: 'next' } });
    assert.equal(state.step, 0);
    state.navigate({ detail: { id: 'absence', direction: 'next' } });
    assert.equal(state.step, 1);
    const events = [];
    const footer = Object.assign(employeeFormStepsFooter({ formId: 'absence' }), { $dispatch: (name, detail) => events.push({ name, detail }) });
    footer.sync({ id: 'another-form', step: 2, steps: 3 });
    assert.equal(footer.step, 0);
    footer.sync({ id: 'absence', step: 1, steps: 3 });
    footer.navigate('previous');
    assert.deepEqual(events, [{ name: 'employee-form-navigate', detail: { id: 'absence', direction: 'previous' } }]);
    assert.equal(footer.step, 1);
});

test('review does not leak hidden form values and supports existing native labels', () => {
    const { document } = fixture();
    const field = document.createElement('div');
    field.innerHTML = '<input type="hidden" value="internal"><input value="Besprechung"><input disabled value="hidden-context">';
    assert.equal(reviewFieldValue(field), 'Besprechung');
    field.dataset.reviewValue = 'Ganze Tage';
    assert.equal(reviewFieldValue(field), 'Ganze Tage');
});

test('the form observer is disconnected when Livewire destroys the modal', () => {
    const { state } = fixture();
    let disconnected = false;
    state._observer = { disconnect() { disconnected = true; } };
    state.destroy();
    assert.equal(disconnected, true);
});
