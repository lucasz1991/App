@props(['title', 'maxWidth' => '3xl', 'id' => null, 'variant' => 'modal', 'showExpression' => null, 'showOffline' => true, 'closeAction' => null])
@php($scopedId = $id ?? 'ops-modal-'.md5((isset($__livewire) ? $__livewire->getId() : $title).':'.$attributes->wire('model')))
<x-dialog-modal :id="$scopedId" :max-width="$maxWidth" :placement="$variant === 'drawer' ? 'right' : 'center'" :show-expression="$showExpression" :close-action="$closeAction" {{ $attributes }}>
    <x-slot:title>{{ $title }}</x-slot:title>
    <x-slot:content><div @class(['rt-ops ops-stack', 'rt-disposition' => $variant === 'drawer'])><x-operations.feedback :show-offline="$showOffline" />{{-- Erscheint per CSS nur, wenn der Inhalt ein gekennzeichnetes Pflichtfeld enthält. --}}<p class="rt-ui-required-hint" data-required-hint><span aria-hidden="true">*</span> Pflichtfeld</p>{{ $slot }}</div></x-slot:content>
    @isset($footer)
        <x-slot:footer>{{ $footer }}</x-slot:footer>
    @endisset
</x-dialog-modal>
