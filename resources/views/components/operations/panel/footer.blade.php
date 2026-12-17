{{--
    Fuß eines Panels. Gemeinsames Gerüst der Detailfenster: Verweise links (Slot "links"),
    Aktionen rechts im Standard-Slot – „Schließen“ zuerst, die Hauptaktion (mode="primary")
    zuletzt und damit ganz rechts. Ohne den Slot "links" bleibt der Fuß, wie er war.
    Klassen am Slot (<x-slot:links class="…">) landen an der Verweisleiste. Braucht ein Knopf eine
    Hülle (z. B. für ein bedingtes x-on:click), bekommt sie die Klasse rt-ops-panel__footer-proxy.
--}}
@props(['linksLabel' => 'Verknüpfte Bereiche'])
@isset($links)
    <footer {{ $attributes->class('rt-ops-panel__footer rt-ops-panel__footer--linked') }}>
        <nav {{ $links->attributes->class('rt-ops-panel__footer-links') }} aria-label="{{ $linksLabel }}">{{ $links }}</nav>
        @if(isset($note) && filled((string) $note))<p class="rt-ops-panel__footer-note">{{ $note }}</p>@endif
        <div class="rt-ops-panel__footer-actions">{{ $slot }}</div>
    </footer>
@else
    <footer {{ $attributes->class('rt-ops-panel__footer') }}>
        <p class="rt-ops-panel__footer-note">{{ $note ?? '' }}</p>
        {{ $slot }}
    </footer>
@endisset
