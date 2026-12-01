@props(['sortBy' => 'name', 'sortDirection' => 'asc'])

<x-tables.html-table unstyled class="rt-explorer-table-shell" table-class="rt-explorer-table"
    :table-attributes="$attributes->merge(['data-explorer-details' => true])">
    <x-slot:head>
        <tr>
            @foreach(['name', 'date', 'type', 'size'] as $column)
                <th scope="col" class="rt-explorer-col-{{ $column }}"
                    @if($sortBy === $column) aria-sort="{{ $sortDirection === 'desc' ? 'descending' : 'ascending' }}" @endif>
                    <x-ui.buttons.button-basic mode="plain" type="button"
                        wire:click="sortExplorer('{{ $column }}')" :data-explorer-sort="$column">
                        {{ __("file_explorer.columns.$column") }}
                        @if($sortBy === $column)
                            <i class="far {{ $sortDirection === 'desc' ? 'fa-arrow-down' : 'fa-arrow-up' }}" aria-hidden="true"></i>
                        @endif
                    </x-ui.buttons.button-basic>
                </th>
            @endforeach
            <th scope="col" class="rt-explorer-col-actions"><span class="sr-only">{{ __('file_explorer.actions') }}</span></th>
        </tr>
    </x-slot:head>
    {{ $slot }}
</x-tables.html-table>
