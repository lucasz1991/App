{{--
    Filterzeile „Bedarf & Kapazität“: Zeitraum, Tätigkeit, Standort, Pool und der Schalter
    „Nur Unterdeckung“. Jede Änderung wirkt sofort – es gibt keinen Knopf „Aktualisieren“.
    Genau EIN Wurzelelement: Eingebettet wandert die Zeile per Teleport in den Seitenkopf.
    Optik: resources/css/disposition-ressourcen.css (.rt-res-filters).
--}}
<div class="rt-res-filters" role="group" aria-label="Dienste filtern" data-capacity-filters>
    <x-ui.dropdown.anchor-dropdown align="left" width="auto" offset="6" :max-height="448"
        dropdown-id="planning-capacity-period-{{ $this->getId() }}"
        content-role="dialog" content-label="Zeitraum anpassen" dropdown-classes="rt-shift-plan-range-dropdown"
        content-classes="bg-rt-surface text-rt-text dark:bg-rt-dark-surface dark:text-rt-dark-text" :trap="true">
        <x-slot:trigger>
            <x-ui.buttons.button-basic mode="plain" type="button" class="rt-res-period"
                aria-label="Zeitraum auswählen: {{ $capacityPeriodLabel }}" title="Zeitraum auswählen" data-capacity-period-trigger>
                <i class="far fa-calendar-alt" aria-hidden="true"></i>
                <span class="rt-res-period__label">{{ $capacityPeriodLabel }}</span>
                <i class="far fa-chevron-down rt-res-period__chevron" aria-hidden="true"></i>
            </x-ui.buttons.button-basic>
        </x-slot:trigger>
        <x-slot:content>
            <x-ui.forms.date-range-picker from-model="from" until-model="until" apply-action="applyPeriod"
                :today="now(config('operations.display_timezone', 'Europe/Berlin'))->toDateString()" :max-days="94" :reset-on-open="true"
                x-on:date-range-applied="close(true)" x-on:date-range-cancel="close(true)" />
        </x-slot:content>
    </x-ui.dropdown.anchor-dropdown>

    <x-ui.forms.select id="planning-capacity-role-{{ $this->getId() }}" class="rt-res-filters__select" wire:model.live="filters.role"
        aria-label="Tätigkeit" icon="far fa-briefcase">
        <option value="">Tätigkeit: Alle</option>
        @foreach($capacityOptions['roles'] as $role)
            <option value="{{ $role }}">{{ $role }}</option>
        @endforeach
    </x-ui.forms.select>

    <x-ui.forms.select id="planning-capacity-location-{{ $this->getId() }}" class="rt-res-filters__select" wire:model.live="filters.location"
        aria-label="Standort" icon="far fa-map-marker-alt">
        <option value="">Standort: Alle</option>
        @foreach($capacityOptions['locations'] as $location)
            <option value="{{ $location }}">{{ $location }}</option>
        @endforeach
    </x-ui.forms.select>

    <x-ui.forms.select id="planning-capacity-pool-{{ $this->getId() }}" class="rt-res-filters__select rt-res-filters__select--pool" wire:model.live="filters.pool_id"
        aria-label="Pool" icon="far fa-users">
        <option value="">Pool: Alle</option>
        @foreach($pools as $pool)
            <option value="{{ $pool->id }}">{{ $pool->name }}</option>
        @endforeach
    </x-ui.forms.select>

    <x-ui.buttons.button-basic mode="plain" type="button" class="rt-res-toggle" data-capacity-short-toggle
        wire:click="toggleShortOnly" wire:loading.attr="aria-busy" wire:target="toggleShortOnly"
        aria-pressed="{{ $shortOnly ? 'true' : 'false' }}"
        aria-label="Nur Unterdeckung: {{ $capacitySummary['short_duties'] }} {{ $capacitySummary['short_duties'] === 1 ? 'Dienst' : 'Dienste' }}"
        title="{{ $shortOnly ? 'Alle Dienste zeigen' : 'Nur Dienste mit Unterdeckung zeigen' }}">
        <i class="far {{ $shortOnly ? 'fa-check' : 'fa-filter' }}" aria-hidden="true"></i>
        <span>Nur Unterdeckung</span>
        <span class="rt-res-toggle__count" aria-hidden="true">{{ $capacitySummary['short_duties'] }}</span>
    </x-ui.buttons.button-basic>
</div>
