@foreach($columnsMeta as $column)
    <div role="cell" class="rt-table-cell" data-offer-column="{{ $column['key'] }}" data-rt-table-label="{{ $column['label'] }}">
        @switch($column['key'])
            @case('case')
                <x-ui.buttons.button-basic class="rt-table-record__title" type="button" mode="link"
                    x-on:keydown.enter.stop wire:click="select({{ $item->id }})">{{ $item->case_title }}</x-ui.buttons.button-basic>
                <span class="rt-table-record__meta">{{ $item->case_customer }}<span class="md:hidden"> · {{ $item->kind === 'amendment' ? 'Nachtrag' : 'Version' }} {{ $item->revision }}</span></span>
                @break
            @case('revision')
                <span>{{ $item->kind === 'amendment' ? 'Nachtrag' : 'Version' }} {{ $item->revision }}</span>
                @break
            @case('total')
                <span class="rt-table-value">{{ number_format($item->total_cents / 100, 2, ',', '.') }} €<span class="md:hidden"> netto</span></span>
                @break
            @case('status')
                <x-operations.status :value="$item->status" />
                @break
        @endswitch
    </div>
@endforeach
