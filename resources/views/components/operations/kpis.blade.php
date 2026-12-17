@props(['label' => 'Kennzahlen'])
{{-- Zeile aus Kennzahl-Kacheln (x-operations.kpi). Am Telefon rollt sie waagerecht statt umzubrechen. --}}
<div {{ $attributes->class(['rt-ops-kpis']) }} role="group" aria-label="{{ $label }}">
    {{ $slot }}
</div>
