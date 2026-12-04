@props(['count' => 0, 'orderBar' => false, 'pageSelected' => false])
@php
    $targets = 'toggleServiceSelection,toggleSelectAllServices,clearServiceSelection';
    $selectionLabel = $count === 1 ? '1 Leistung ausgewählt' : $count.' Leistungen ausgewählt';
@endphp
@if($orderBar)
    <div wire:loading.flex wire:target="{{ $targets }}" class="rt-order-selection-bar" role="status">
        <i class="far fa-hourglass" aria-hidden="true"></i> Auswahl wird aktualisiert …
    </div>
@endif
<div @class(['rt-service-selection-controls', 'rt-order-selection-bar' => $orderBar]) data-service-selection-controls
    @if($orderBar) wire:loading.remove wire:target="{{ $targets }}" @endif>
    @if(! $orderBar || $count > 0)
    @if($orderBar)
        <strong role="status" aria-live="polite">{{ $selectionLabel }}</strong>
        <button type="button" class="rt-order-selection-clear" wire:click="clearServiceSelection" wire:loading.attr="disabled" data-service-selection-clear>
            Auswahl aufheben
        </button>
    @endif
    <x-tables.bulk-actions :count="$count" :show-select-all="false" :text-trigger="$orderBar">
        <button type="button" role="menuitem" wire:click="{{ $orderBar ? 'toggleSelectAllServices('.($pageSelected ? 'false' : 'true').')' : 'toggleSelectAllServices' }}" wire:loading.attr="disabled" x-on:click="close(true)" class="rt-table-mobile-sort__option" data-service-selection-page>
            <i class="far fa-check-square" aria-hidden="true"></i>
            <span>{{ $orderBar ? ($pageSelected ? 'Diese Seite abwählen' : 'Diese Seite auswählen') : 'Seite auswählen / abwählen' }}</span>
        </button>
        @unless($orderBar)
        <button type="button" role="menuitem" wire:click="clearServiceSelection" x-on:click="close(true)" class="rt-table-mobile-sort__option" data-service-selection-clear>
            <i class="far fa-times" aria-hidden="true"></i>
            <span>Auswahl aufheben</span>
        </button>
        @endunless
    </x-tables.bulk-actions>
    @unless($orderBar)<span class="sr-only" role="status" aria-live="polite">{{ $selectionLabel }}</span>@endunless
    @endif
</div>
