@props([
    'tabs' => [],
    'label',
    'idPrefix',
    'model' => 'tab',
    // Server-owned lazy panels use manual activation: focus alone never loads data.
    'action' => null,
    'active' => null,
    // panel: Unterstrich unter dem aktiven Reiter (Panel- und Seitenköpfe) · surface: Segmentleiste
    // auf Flächen (Dialoge, Seitenspalten) · window: Segmentleiste auf farbigen Fensterköpfen.
    'appearance' => 'panel',
    // true: Leiste, die breiter ist als das Fenster, blendet am Rand aus, an dem es weitergeht
    // (Anschnitt als Wischhinweis). Nur für die Unterstrich-Variante gedacht; Standard aus.
    'overflowHint' => false,
])
@php
    $appearance = in_array($appearance, ['panel', 'surface', 'window'], true) ? $appearance : 'panel';
@endphp
{{--
    Reiterleiste nach dem APG-Muster: Pfeiltasten, Pos1 und Ende bewegen den Fokus,
    Standard: Fokus aktiviert den Reiter, dessen Inhalt bereits vorliegt.
    Mit action: Klick/Enter lädt den Bereich serverseitig; Fokus bleibt beim Reiter.
    Jeder Eintrag: ['label' => …, 'compactLabel' => optionales mobiles Kurzlabel, 'count' => optional, 'countExpression' => optional (Alpine,
    zählt live mit, z. B. für Auswahlfelder), 'alert' => optional bool, 'icon' => optional FA-Klassen].
    Standard für Inhaltsreiter. Bereichsumschaltungen ohne Reiterpanel laufen über
    x-ui.buttons.multi-toggle; x-ui.accordion.tabs nur dort, wo Wischgesten gebraucht werden.
--}}
<div {{ $attributes->class(['rt-ops-panel__tabs', 'rt-ops-panel__tabs--'.$appearance, 'rt-ops-panel__tabs--hint' => filter_var($overflowHint, FILTER_VALIDATE_BOOLEAN)]) }} role="tablist" aria-label="{{ $label }}"
    x-on:keydown.arrow-right.prevent="$focus.within($el).wrap().next()"
    x-on:keydown.arrow-left.prevent="$focus.within($el).wrap().previous()"
    x-on:keydown.home.prevent="$focus.within($el).first()"
    x-on:keydown.end.prevent="$focus.within($el).last()">
    @foreach($tabs as $key => $tab)
        <button type="button" role="tab" class="rt-ops-panel__tab"
            @if(filled($tab['icon'] ?? null)) title="{{ $tab['label'] }}" @endif
            id="{{ $idPrefix }}-tab-{{ $key }}" aria-controls="{{ $idPrefix }}-panel-{{ $key }}"
            aria-selected="{{ ($action ? (string) $active === (string) $key : $loop->first) ? 'true' : 'false' }}" tabindex="{{ ($action ? (string) $active === (string) $key : $loop->first) ? '0' : '-1' }}"
            @if(! $action)
                x-bind:aria-selected="{{ $model }} === @js((string) $key) ? 'true' : 'false'"
                x-bind:tabindex="{{ $model }} === @js((string) $key) ? 0 : -1"
                x-on:click="{{ $model }} = @js((string) $key)"
                x-on:focus="{{ $model }} = @js((string) $key)"
            @else
                x-on:click="await $wire.call(@js($action), @js((string) $key)); if ($el.isConnected) $el.focus({ preventScroll: true })"
                wire:loading.attr="disabled" wire:target="{{ $action }}"
            @endif
            data-panel-tab="{{ $key }}">
            @if(filled($tab['icon'] ?? null))
                <i class="{{ $tab['icon'] }}" aria-hidden="true"></i>
            @endif
            @if(filled($tab['compactLabel'] ?? null))
                <span class="max-sm:sr-only">{{ $tab['label'] }}</span>
                <span class="sm:hidden" aria-hidden="true">{{ $tab['compactLabel'] }}</span>
            @else
                <span>{{ $tab['label'] }}</span>
            @endif
            @if(filled($tab['countExpression'] ?? null))
                <span class="rt-ops-panel__count" x-text="{{ $tab['countExpression'] }}">{{ $tab['count'] ?? '' }}</span>
            @elseif(isset($tab['count']) && $tab['count'] !== '' && $tab['count'] !== null)
                <span class="rt-ops-panel__count">{{ $tab['count'] }}</span>
            @endif
            @if(! empty($tab['alert']))
                <span class="rt-ops-panel__alert" aria-hidden="true"></span><span class="sr-only">Enthält Hinweise</span>
            @endif
        </button>
    @endforeach
    @if(isset($selectionIndicator))
        {{ $selectionIndicator }}
    @endif
</div>
