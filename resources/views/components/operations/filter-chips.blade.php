@props([
    // [schluessel => Beschriftung]
    'options' => [],
    // [schluessel => Anzahl]; fehlt ein Schluessel, steht keine Zahl an der Marke.
    'counts' => [],
    'value' => null,
    // Name der Livewire-Methode; sie erhaelt den Schluessel der gewaehlten Marke.
    'action',
    'label' => 'Liste filtern',
])
{{--
    Filter-Marken mit Anzahl fuer die Werkzeugzeile einer Dispositionsliste
    (Optik: resources/css/disposition-lage.css). Sie filtern EINE Liste und
    wechseln keine Ansicht – dafuer gibt es die Reiter in der Kopfleiste.
--}}
@php
    $safeAction = is_string($action) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $action) ? $action : null;
@endphp
<div {{ $attributes->class(['rt-ops-chips']) }} role="group" aria-label="{{ $label }}"
    @if($safeAction) wire:loading.attr="aria-busy" wire:target="{{ $safeAction }}" @endif>
    @foreach($options as $key => $optionLabel)
        @php
            $count = $counts[$key] ?? null;
            $pressed = (string) $value === (string) $key;
        @endphp
        <button type="button" class="rt-ops-chip" aria-pressed="{{ $pressed ? 'true' : 'false' }}"
            @if($safeAction) wire:click="{{ $safeAction }}({{ \Illuminate\Support\Js::from((string) $key) }})" @else disabled @endif
            aria-label="{{ $optionLabel }}{{ $count !== null ? ': '.$count : '' }}">
            <span>{{ $optionLabel }}</span>
            @if($count !== null)<span class="rt-ops-chip__count tabular-nums" aria-hidden="true">{{ $count }}</span>@endif
        </button>
    @endforeach
</div>
