<section class="rt-employee-form__step ops-full" data-form-step="2" x-show.important="step === 2" x-cloak>
    <h3 data-step-heading tabindex="-1">Daten prüfen</h3>
    <p class="rt-employee-form__hint">Prüfe deine Angaben. Erst die abschließende Aktion sendet sie ab.</p>
    <dl class="rt-form-review"><template x-for="(row, index) in reviewRows" :key="index"><div><dt x-text="row.label"></dt><dd x-text="row.value"></dd></div></template></dl>
</section>
