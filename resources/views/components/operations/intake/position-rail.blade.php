@props(['demands', 'active', 'identity', 'previewOnly' => false, 'disabled' => false])
@php
    $labels = \App\Support\Operations\IntakePositionLabels::forDemands($demands);
    $number = array_search($active, array_keys($labels), true) + 1;
@endphp
<div class="rt-intake-drawer__position-picker" wire:key="position-rail-{{ $identity }}">
    <div class="rt-intake-drawer__rail-heading">
        <span>{{ $previewOnly ? 'Erkannte Leistungen' : 'Leistungen' }}</span>
        <span aria-live="polite"><span @if($previewOnly) x-text="Number(preview) + 1" @endif>{{ $number }}</span> von {{ count($labels) }}</span>
    </div>
    <x-ui.accordion.tabs :selection-only="true" aria-label="Leistung auswählen" wire:loading.attr="aria-busy" wire:target="selectDrawerPosition">
        @foreach($labels as $id => $label)
            @php
                $checked = (string) $id === (string) $active;
                $title = $demands[$id]['title'] ?? null;
                $description = is_string($title) && trim($title) !== '' && !str_contains($label, trim($title))
                    ? $label.' · '.trim($title) : $label;
            @endphp
            <button type="button" class="rt-carousel-tab" role="radio" wire:key="position-choice-{{ $identity }}-{{ $id }}"
                aria-checked="{{ $checked ? 'true' : 'false' }}" tabindex="{{ $checked ? '0' : '-1' }}"
                title="{{ $description }}"
                @if($previewOnly)
                    x-on:click="preview = @js((string) $id)"
                    x-bind:aria-checked="String(preview === @js((string) $id))"
                    x-bind:tabindex="preview === @js((string) $id) ? 0 : -1"
                @else
                    wire:click="selectDrawerPosition({{ (int) $id }})" @disabled($disabled)
                @endif>
                <i class="far fa-calendar-alt" aria-hidden="true"></i><span class="rt-carousel-tab-label">{{ $label }}</span>
            </button>
        @endforeach
    </x-ui.accordion.tabs>
</div>
