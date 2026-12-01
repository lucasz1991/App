@props(['id', 'label' => 'Einträge', 'pageSize' => 3, 'desktopSize' => 5, 'minItemHeight' => 68, 'paginator' => null, 'count' => null])
@php
    $total = $paginator ? $paginator->total() : $count;
    $config = ['mobileRows' => (int) $pageSize, 'desktopRows' => (int) $desktopSize, 'minHeight' => (int) $minItemHeight,
        'pageName' => $paginator ? $paginator->getPageName() : null];
@endphp
<div {{ $attributes->class('rt-viewport-pager') }} data-viewport-pager id="{{ $id }}" wire:key="viewport-pager-{{ $id }}"
    @if($total !== null) data-vp-total="{{ $total }}" @endif
    data-vp-server-page="{{ $paginator ? $paginator->currentPage() : 1 }}" data-vp-server-size="{{ $paginator ? $paginator->perPage() : max(1, (int) $count) }}"
    x-data="rtViewportPager(@js($config))">
    <div class="rt-viewport-pager__viewport" x-ref="viewport" tabindex="0" role="region" aria-label="{{ $label }} · Inhalt" data-no-sidebar-swipe>{{ $slot }}</div>
    <nav class="rt-viewport-pager__footer" aria-label="{{ $label }} · Seiten" x-cloak x-show="loaded > 0 || meta.serverPage > 1">
        <x-ui.buttons.button-basic type="button" class="rt-viewport-pager__arrow" x-bind:disabled="pending || !window().previous" x-on:click="turn(-1)" :aria-label="$label.' · Vorherige Seite'"><i class="far fa-chevron-left" aria-hidden="true"></i></x-ui.buttons.button-basic>
        <span class="rt-viewport-pager__caption" role="status" aria-live="polite" aria-atomic="true" x-text="caption()"></span>
        <x-ui.buttons.button-basic type="button" class="rt-viewport-pager__arrow" x-bind:disabled="pending || !window().next" x-on:click="turn(1)" :aria-label="$label.' · Nächste Seite'"><i class="far fa-chevron-right" aria-hidden="true"></i></x-ui.buttons.button-basic>
    </nav>
    <p class="rt-viewport-pager__error" x-show="error" x-text="error" x-cloak role="alert"></p>
    @isset($actions)<div class="rt-viewport-pager__actions">{{ $actions }}</div>@endisset
    @if($paginator)<noscript><x-tables.pagination :paginator="$paginator" :label="$label.' · Seiten'" /></noscript>@endif
</div>
