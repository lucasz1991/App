@props([
    'value',
    'label',
    'icon' => null,
    // red | amber | green | blue | slate – faerbt nur das Symbol.
    'tone' => 'slate',
    // Hebt die Kachel hervor, wenn sie Handlungsbedarf zeigt (rot oder gelb und Wert > 0).
    'alert' => false,
    // Livewire-Aktion beim Klick, z. B. "setDutyFilter('running')". Ohne Aktion bleibt die Kachel reine Anzeige.
    'action' => null,
    'active' => false,
    'hint' => null,
    // Kurzform der Beschriftung fuer schmale Kacheln am Telefon.
    'short' => null,
])
{{--
    Kennzahl-Kachel der Disposition (Optik: resources/css/disposition-lage.css).
    Mit Aktion ist sie ein Schalter, der die Liste darunter filtert.
--}}
@php
    $tag = filled($action) ? 'button' : 'div';
    $spoken = trim($label.': '.$value.(filled($hint) ? ' – '.$hint : ''));
@endphp
<{{ $tag }}
    {{ $attributes->class(['rt-ops-kpi']) }}
    data-tone="{{ $tone }}"
    @if($alert) data-alert @endif
    @if($tag === 'button')
        type="button" wire:click="{{ $action }}" wire:loading.attr="aria-busy"
        aria-pressed="{{ $active ? 'true' : 'false' }}" aria-label="{{ $spoken }}" title="{{ filled($hint) ? $hint : $label.' anzeigen' }}"
    @else
        role="group" aria-label="{{ $spoken }}" @if(filled($hint)) title="{{ $hint }}" @endif
    @endif
>
    @if($icon)<span class="rt-ops-kpi__icon" aria-hidden="true"><i class="far {{ $icon }}"></i></span>@endif
    <span class="rt-ops-kpi__body">
        <span class="rt-ops-kpi__value tabular-nums">{{ $value }}</span>
        @if(filled($short))
            <span class="rt-ops-kpi__label rt-ops-kpi__label--full">{{ $label }}</span>
            <span class="rt-ops-kpi__label rt-ops-kpi__label--short" aria-hidden="true">{{ $short }}</span>
        @else
            <span class="rt-ops-kpi__label">{{ $label }}</span>
        @endif
    </span>
</{{ $tag }}>
