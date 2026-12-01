@props([
    'resultsCount' => null,
    'placeholder' => null,
    'context' => 'table',
    'status' => null,
    'statusLabel' => null,
])

{{--
    Semantischer App-Einstieg fuer alle Suchfelder. Kontext native liefert
    ein Suchfeld fuer kompakte Werkzeugleisten mit eigenem Rahmen.
    Die uebrigen Kontexte nutzen den gemeinsamen Tabellen-Adapter.
--}}
@if($context === 'native')
    <input type="search" {{ $attributes->merge([
        'placeholder' => $placeholder ?? __('app.search'),
        'aria-label' => $placeholder ?? __('app.search'),
        'autocomplete' => 'off',
    ]) }}>
@else
    <x-tables.search-field
        :results-count="$resultsCount"
        :placeholder="$placeholder"
        :context="$context"
        :status="$status"
        :status-label="$statusLabel"
        :input-attributes="$attributes"
    />
@endif
