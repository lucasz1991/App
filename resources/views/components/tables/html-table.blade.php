@props([
    'label' => null,
    'caption' => null,
    'dense' => false,
    'tableClass' => '',
    'tableAttributes' => null,
    'unstyled' => false,
])

@php
    $dense = filter_var($dense, FILTER_VALIDATE_BOOL);
    $tableAttributes ??= $attributes->only([]);
    if (filled($label)) {
        $tableAttributes = $tableAttributes->merge(['aria-label' => $label]);
    }
    $defaultTableClass = 'rt-html-table__table w-full text-left '.($dense ? 'text-xs' : 'text-sm');
@endphp

{{--
    Schlanker Rahmen fuer echte HTML-Tabellen (Matrizen, Kennzahlen,
    Protokolle), wo x-tables.table mit Zeilen-Partial nicht passt.
    Der Rahmen scrollt horizontal (data-table-html-frame), Kopf und Zellen
    bekommen ihren Stil aus table-surface.css.

    Slots: head (Zeilen fuer <thead>), Standard-Slot (Zeilen fuer <tbody>).
    tableClass und tableAttributes gelten am <table>. Mit unstyled
    kommen Tabellen- und Rahmenklassen von der aufrufenden Komponente.
--}}
<div {{ $attributes->class([
    'rt-html-table min-w-0 max-w-full rounded-xl border border-rt-border bg-rt-surface dark:border-rt-dark-border dark:bg-rt-dark-surface' => ! $unstyled,
    'rt-html-table--dense' => ! $unstyled && $dense,
]) }} @unless($unstyled) data-table-html-frame @endunless>
    <table {{ $tableAttributes->class([$defaultTableClass => ! $unstyled, $tableClass]) }}>
        @if(filled($caption))
            <caption class="sr-only">{{ $caption }}</caption>
        @endif
        @isset($head)
            <thead @unless($unstyled) class="rt-html-table__head" @endunless>{{ $head }}</thead>
        @endisset
        <tbody @unless($unstyled) class="rt-html-table__body" @endunless>{{ $slot }}</tbody>
    </table>
</div>
