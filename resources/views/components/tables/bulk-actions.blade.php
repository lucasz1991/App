@props([
    'count' => 0,
    'selectAll' => null,        // Name der wire:click-Methode fuer "alle markieren/entfernen"
    'selectAllTitle' => null,
    'showSelectAll' => true,
    'textTrigger' => false,
    'align' => 'left',
    'width' => '56',
    'actionsAvailable' => true,
])

@php
    $count = (int) $count;
    $isEmpty = $count === 0;
    $actionsAvailable = filter_var($actionsAvailable, FILTER_VALIDATE_BOOL);
    $hasActions = $actionsAvailable && trim((string) $slot) !== '';
    $showActions = ! $isEmpty && $hasActions;
    $selectAllTitle = $selectAllTitle ?? __('app.select_all');
    $showSelectAll = filter_var($showSelectAll, FILTER_VALIDATE_BOOL);
@endphp

<div class="rt-table-bulk flex items-center gap-2" data-tables-bulk>
    @if($showSelectAll)
        <x-tables.selection-toggle :action="$selectAll" :label="$selectAllTitle" :state="$count > 0 ? 'mixed' : 'false'" :checkbox-role="false" />
    @endif

    {{-- Erst bei einer Auswahl und mindestens einer verfügbaren Aktion
         anzeigen. Es gibt bewusst keinen ausgegrauten Leerzustand. --}}
    @if ($showActions)
        <div data-tables-bulk-menu>
            <x-ui.dropdown.anchor-dropdown
                :align="$align"
                :width="$width"
                content-classes="bg-rt-surface p-1.5 text-rt-text dark:bg-rt-dark-surface dark:text-rt-dark-text"
            >
                <x-slot:trigger>
                    <button
                        type="button"
                        aria-label="{{ __('app.bulk_actions') }}"
                        title="{{ __('app.bulk_actions') }}"
                        class="rt-table-bulk-trigger group flex h-11 items-center gap-2 rounded-xl border border-rt-border bg-rt-control px-3.5 text-sm font-medium text-rt-text shadow-rt-xs outline-none transition-all duration-200 ease-rt-spring hover:border-rt-accent/50 focus-visible:border-rt-accent focus-visible:ring-4 focus-visible:ring-rt-accent/15 active:scale-[0.98] dark:border-rt-dark-border dark:bg-rt-dark-control dark:text-rt-dark-text dark:hover:border-rt-dark-accent dark:focus-visible:ring-rt-dark-accent/20"
                    >
                        <svg class="h-[18px] w-[18px] shrink-0 text-rt-muted dark:text-rt-dark-muted" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="none" viewBox="0 0 24 24">
                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5.005 11.19V12l6.998 4.042L19 12v-.81M5 16.15v.81L11.997 21l6.998-4.042v-.81M12.003 3 5.005 7.042l6.998 4.042L19 7.042 12.003 3Z" />
                        </svg>
                        @if($textTrigger)
                            <span>{{ __('app.bulk_actions') }}</span>
                        @else
                        <span class="sr-only">{{ __('app.bulk_actions') }}</span>
                        <span class="inline-flex min-w-[1.25rem] items-center justify-center rounded-full bg-rt-red px-1.5 py-0.5 text-xs font-bold leading-none text-white">
                            {{ $count }}
                        </span>
                        @endif
                    </button>
                </x-slot:trigger>

                <x-slot:content>
                    {{ $slot }}
                </x-slot:content>
            </x-ui.dropdown.anchor-dropdown>
        </div>
    @else
        <button type="button" disabled class="rt-table-bulk-trigger rt-table-bulk-icon" aria-label="{{ __('app.bulk_actions') }} – {{ $isEmpty ? 'Zuerst Einträge auswählen' : 'Keine Aktionen verfügbar' }}" title="{{ $isEmpty ? 'Zuerst Einträge auswählen' : 'Keine Aktionen verfügbar' }}">
            <i class="far fa-layer-group" aria-hidden="true"></i>
        </button>
    @endif
</div>
