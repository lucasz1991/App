@props(['labels' => ['Zeitraum', 'Angaben', 'Prüfen']])
<nav class="rt-form-steps ops-full" aria-label="Formularschritte">
    <p class="rt-form-steps__progress" aria-live="polite" aria-atomic="true">Schritt <span x-text="step + 1">1</span> von {{ count($labels) }}</p>
    <ol>
        @foreach($labels as $index => $label)
            <li><button type="button" x-on:click="select({{ $index }})" x-bind:disabled="step < {{ $index }}" x-bind:aria-current="step === {{ $index }} ? 'step' : null" x-bind:data-active="step === {{ $index }} ? '' : null"><span aria-hidden="true">{{ $index + 1 }}</span>{{ $label }}</button></li>
        @endforeach
    </ol>
    <p class="rt-form-steps__validation" x-show="clientValidation" x-text="clientValidation" x-cloak role="status" aria-live="polite"></p>
</nav>
