{{-- Formularbearbeitung: Fußleiste im gemeinsamen Gerüst (drawerState). Links Verweise und weitere Aktionen,
     rechts „Schließen“ bzw. „Abbrechen“, die Nebenaktion und ganz rechts die Hauptaktion. --}}
@php
    $directBlocked = ($drawerState['secondary']['disabled'] ?? false) && in_array($drawerState['secondary']['key'], ['direct', 'confirm-direct'], true);
    $blockingReason = $drawerState['blockingReason'] ?? ($directBlocked ? 'Zum Annehmen eines Direktauftrags fehlt die Freigabeberechtigung.' : null);
    $reasonId = 'intake-drawer-footer-reason-'.$this->getId();
    // Verweise in andere Bereiche stehen sichtbar links; Arbeitsschritte bleiben im Menü „Mehr“.
    $footerLinks = collect($drawerState['more'])->filter(fn ($entry) => filled($entry['href']) && $entry['key'] === 'order')->values();
    $footerMenu = collect($drawerState['more'])->reject(fn ($entry) => filled($entry['href']) && $entry['key'] === 'order')->values();
    $customerFileUrl = $selected->customer_id && auth()->user()->can('operations.manage') && \Illuminate\Support\Facades\Route::has('operations.page')
        ? route('operations.page', ['page' => 'customers', 'customer' => $selected->customer_id]) : null;
@endphp
<x-operations.panel.footer class="rt-fenster-eingang__fuss" links-label="Verweise und weitere Aktionen" wire:loading.attr="inert" wire:target="selectDrawerPosition" data-intake-drawer-footer>
    <x-slot:links>
        @if($customerFileUrl)
            <x-ui.buttons.button-basic mode="link" :href="$customerFileUrl" data-no-navigate>Kundenakte öffnen</x-ui.buttons.button-basic>
        @endif
        @foreach($footerLinks as $footerAction)
            <x-ui.buttons.button-basic mode="link" :href="$footerAction['href']" wire:key="intake-link-{{ $footerAction['key'] }}" data-no-navigate>{{ $footerAction['label'] }}</x-ui.buttons.button-basic>
        @endforeach
        @if($footerMenu->isNotEmpty())
            <x-ui.dropdown.anchor-dropdown align="top" width="80" :dropdown-id="'intake-actions-'.$this->getId()" content-label="Weitere Aktionen für diesen Eingang" class="rt-fenster-eingang__mehr">
                <x-slot:trigger><x-ui.buttons.button-basic type="button" aria-label="Weitere Aktionen" aria-haspopup="menu" x-bind:aria-expanded="open"><span>Mehr</span><i class="far fa-ellipsis-h" aria-hidden="true"></i></x-ui.buttons.button-basic></x-slot:trigger>
                <x-slot:content>
                    @foreach($footerMenu as $footerAction)
                        <x-ui.dropdown.dropdown-link :as="$footerAction['href'] ? 'a' : 'button'" :href="$footerAction['href']" role="menuitem" wire:key="intake-more-{{ $footerAction['key'] }}"
                            :wire:click="$footerAction['action'] ?: null" :wire:confirm="$footerAction['confirm'] ?: null" :disabled="$footerAction['disabled'] ? true : null" wire:loading.attr="disabled" data-no-navigate>{{ $footerAction['label'] }}</x-ui.dropdown.dropdown-link>
                    @endforeach
                </x-slot:content>
            </x-ui.dropdown.anchor-dropdown>
        @endif
    </x-slot:links>
    @if($blockingReason)
        <x-slot:note><span class="rt-fenster-eingang__sperrgrund" role="status" id="{{ $reasonId }}"><i class="far fa-info-circle" aria-hidden="true"></i>{{ $blockingReason }}</span></x-slot:note>
    @endif
    @if(!$blockingReason && $drawerState['reason'])
        <span class="sr-only" id="{{ $reasonId }}">{{ $drawerState['reason'] }}</span>
    @endif
    @if($drawerState['cancelAction'])
        <x-ui.buttons.button-basic type="button" wire:click="{{ $drawerState['cancelAction'] }}" :wire:confirm="$drawerState['stale'] ? 'Den offenen Entwurf verwerfen?' : null" wire:loading.attr="disabled">Abbrechen</x-ui.buttons.button-basic>
    @else
        <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')" data-fenster-schliessen>Schließen</x-ui.buttons.button-basic>
    @endif
    {{-- Reihenfolge: Nebenaktion vor Hauptaktion – die Hauptaktion steht immer ganz rechts. --}}
    @foreach(['secondary', 'primary'] as $footerGroup)
        @php
            $footerAction = $drawerState[$footerGroup];
        @endphp
        @if($footerAction)
            @if($footerAction['action'] === 'save-position')
                <x-ui.buttons.button-basic type="submit" :form="'intake-drawer-position-form-'.$this->getId()" mode="primary" wire:loading.attr="disabled">{{ $footerAction['label'] }}</x-ui.buttons.button-basic>
            @else
                <x-ui.buttons.button-basic type="button" :mode="$footerGroup === 'primary' ? 'primary' : 'secondary'" :href="$footerAction['href']" :wire:click="$footerAction['action'] ?: null" :wire:confirm="$footerAction['confirm'] ?: null" :disabled="$footerAction['disabled'] ? true : null" :aria-describedby="($blockingReason || $drawerState['reason']) && (! $directBlocked || $footerGroup === 'secondary') ? $reasonId : null" wire:loading.attr="disabled" data-no-navigate>{{ $footerAction['label'] }}</x-ui.buttons.button-basic>
            @endif
        @endif
    @endforeach
</x-operations.panel.footer>
