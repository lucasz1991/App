@props(['formId', 'cancelAction', 'submitAction', 'submitLabel'])
<div class="rt-employee-form__actions rt-form-step-actions" x-data="rtEmployeeFormStepsFooter({formId: {{ \Illuminate\Support\Js::from($formId) }}})" x-on:employee-form-step.window="sync($event.detail)">
    <x-ui.buttons.button-basic type="button" mode="link" :wire:click="$cancelAction" wire:loading.attr="disabled" :wire:target="$submitAction" class="rt-form-step-actions__cancel">Abbrechen</x-ui.buttons.button-basic>
    <x-ui.buttons.button-basic type="button" x-show="step > 0" x-cloak x-on:click="navigate('previous')" wire:loading.attr="disabled" :wire:target="$submitAction">Zurück</x-ui.buttons.button-basic>
    <x-ui.buttons.button-basic type="button" mode="primary" x-show="step < steps - 1" x-on:click="navigate('next')" wire:loading.attr="disabled" :wire:target="$submitAction">Weiter <i class="far fa-arrow-right" aria-hidden="true"></i></x-ui.buttons.button-basic>
    <x-ui.buttons.button-basic type="submit" :form="$formId" mode="primary" x-show="step === steps - 1" x-cloak wire:loading.attr="disabled" :wire:target="$submitAction">{{ $submitLabel }}</x-ui.buttons.button-basic>
</div>
