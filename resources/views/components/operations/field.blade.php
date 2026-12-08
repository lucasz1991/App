@props(['label', 'model', 'type' => 'text', 'wide' => false, 'searchModel' => null, 'scope' => null, 'live' => false, 'id' => null])
@php
    // Eigene ID nur, wenn Tests oder Sprungziele eine feste Kennung brauchen.
    $fieldId = $id ?: ($scope ? 'intake-'.$scope.'-' : 'ops-').str_replace('.', '-', $model);
    $attributes = $attributes->merge([($live ? 'wire:model.live' : 'wire:model') => $model]);
    if ($errors->has($model)) {
        $attributes = $attributes->merge([
            'aria-invalid' => 'true',
            'aria-describedby' => trim($attributes->get('aria-describedby', '').' '.\Illuminate\Support\Str::slug($model).'-error'),
        ]);
    }
@endphp
<div @class(['min-w-0 space-y-1.5', 'ops-full' => $wide])>
    <x-ui.forms.label :for="$fieldId" :value="$label" :required="! in_array($attributes->get('required', false), [false, null, 'false'], true)" />
    @if($type === 'select')
        <x-ui.forms.select :id="$fieldId" :aria-label="$label" :search-model="$searchModel" {{ $attributes }}>{{ $slot }}</x-ui.forms.select>
    @elseif($type === 'textarea')
        <x-ui.forms.textarea :id="$fieldId" {{ $attributes }} />
    @elseif($type === 'date')
        <x-ui.forms.date-field :id="$fieldId" :aria-label="$label" {{ $attributes }} />
    @elseif($type === 'datetime-local')
        <x-ui.forms.date-time-field :id="$fieldId" :aria-label="$label" {{ $attributes }} />
    @elseif($type === 'number')
        @php
            $numberStep = (string) $attributes->get('step', '1');
            $numberFraction = explode('.', rtrim(rtrim(number_format((float) $numberStep, 8, '.', ''), '0'), '.'), 2)[1] ?? '';
            $numberDecimals = (int) $attributes->get('decimals', strlen($numberFraction));
        @endphp
        <x-ui.forms.number-input :id="$fieldId" :decimals="$numberDecimals" :separator="$attributes->get('separator', '.')" {{ $attributes->except(['decimals', 'separator']) }} />
    @else
        <x-ui.forms.input :id="$fieldId" :type="$type" {{ $attributes }} />
    @endif
    <x-ui.forms.input-error :for="$model" />
</div>
