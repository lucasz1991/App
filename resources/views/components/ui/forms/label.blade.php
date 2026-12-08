@props(['value', 'required' => false])
{{-- required kennzeichnet ein Pflichtfeld mit Stern; die Erklärung „* Pflichtfeld“ ergänzen Modal und Seitenpanel. --}}
<label {{ $attributes->merge(['class' => 'rt-ui-field-label mb-2 block text-sm font-semibold leading-5 tracking-[-0.01em] text-rt-text dark:text-rt-dark-text']) }}>
    {{ $value ?? $slot }}@if($required)<span class="rt-ui-field-required" aria-hidden="true">*</span><span class="sr-only"> (Pflichtfeld)</span>@endif
</label>
