@props([
    'eyebrow' => null,
    'title',
    'subtitle' => null,
    'icon' => null,
    'closeLabel' => 'Panel schließen',
    'closeAction' => null,
])
@php
    // Gemeinsames Gerüst der Detailfenster: Art (eyebrow), Titel, Kennzeile, Status.
    // Die Slots "keyline" (Eckdaten in einer Zeile) und "status" (Statusmarken) stehen
    // unter dem Titel in der Titelspalte. Wer sie nutzt, bekommt den kompakten Kopf
    // (Klasse --keyed): am Telefon bleibt der Titel einzeilig, Kennzeile und Status
    // teilen sich eine Zeile. Ohne diese Slots bleibt der Kopf, wie er war.
    $keyed = isset($keyline) || isset($status);
@endphp
<header {{ $attributes->class(['rt-ops-panel__header', 'rt-ops-panel__header--keyed' => $keyed]) }}>
    @if($icon)
        <span class="rt-ops-panel__icon" aria-hidden="true"><i class="far {{ $icon }}"></i></span>
    @endif
    <div class="rt-ops-panel__heading">
        @if(filled($eyebrow))<span class="rt-ops-panel__eyebrow">{{ $eyebrow }}</span>@endif
        <h2 class="rt-ops-panel__title" @if($keyed) title="{{ $title }}" @endif>{{ $title }}</h2>
        @if(filled($subtitle))<p class="rt-ops-panel__subtitle">{{ $subtitle }}</p>@endif
        @if($keyed)
            <div class="rt-ops-panel__keyrow">
                @isset($keyline)<div class="rt-ops-panel__keyline">{{ $keyline }}</div>@endisset
                @isset($status)<div class="rt-ops-panel__status">{{ $status }}</div>@endisset
            </div>
        @endif
    </div>
    <div class="rt-ops-panel__actions">
        {{ $actions ?? '' }}
        <button type="button" class="rt-ops-panel__icon-button"
            @if($closeAction) wire:click="{{ $closeAction }}" wire:loading.attr="disabled" @else x-on:click="$dispatch('close')" @endif
            aria-label="{{ $closeLabel }}" title="{{ $closeLabel }}" data-dialog-close>
            <i class="far fa-times" aria-hidden="true"></i>
        </button>
    </div>
    @isset($meta)
        <div class="rt-ops-panel__meta">{{ $meta }}</div>
    @endisset
</header>
