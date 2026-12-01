@php
    $key = $item->id;
    $title = $item->title;
    $action = match($item->bucket) { 'waiting' => 'Antwort / Zusage prüfen', 'ready' => 'Weiterbearbeitung öffnen', 'done' => 'Verlauf ansehen', default => 'Angaben prüfen' };
    $state = match($item->bucket) { 'waiting' => 'Rückmeldung offen', 'ready' => 'Bereit', 'done' => 'Erledigt', default => 'Zu prüfen' };
    if ($item->kind === 'ai') {
        $state = \App\Livewire\Operations\AiIntakeInbox::LABELS[$item->status] ?? $state;
        $action = match ($item->status) {
            'paused' => 'Pausierten Eingang ansehen',
            'received', 'analyzing' => 'Verarbeitung ansehen',
            'failed' => 'Verarbeitung prüfen',
            'waiting_customer' => 'Rückmeldung ansehen',
            'ready' => 'Vorbereitung ansehen',
            default => $action,
        };
    } elseif ($item->kind === 'submission' && ! $canDecideSubmissions) {
        $action = 'Einreichung ansehen';
    }
    $source = ['email'=>'E-Mail','portal'=>'Portal','phone'=>'Telefon','manual'=>'Manuell','ai'=>'AI-Annahme','import'=>'Import'][$item->channel] ?? $item->channel;
    $changedAt = $item->updated_at ? \Illuminate\Support\Carbon::parse($item->updated_at)->timezone('Europe/Berlin') : null;
@endphp
@foreach($columnsMeta as $column)
    <div role="cell" class="rt-table-cell {{ $column['key'] === 'title' ? 'rt-table-cell--primary' : '' }} {{ $hideClass($column['hideOn']) }}" data-rt-table-label="{{ $column['label'] }}" wire:key="unified-{{ $key }}-{{ $column['key'] }}">
        @switch($column['key'])
            @case('title')
                <div class="rt-table-record__body">
                    <strong class="rt-table-value">{{ $title }}</strong>
                    <span class="rt-table-record__meta">{{ $item->customer_name ?: 'Kunde noch zuordnen' }}</span>
                </div>
                @break
            @case('channel')
                <span class="rt-table-meta">{{ $source }}
                    @if($item->kind === 'ai')
                        · AI-Annahme
                    @endif
                </span>
                @break
            @case('status')<x-operations.status :value="$item->status" :label="$state" />@break
            @case('next')
                {{-- The row is the keyboard stop. Assistive technology can also invoke this named button directly. --}}
                <div>
                    <x-ui.buttons.button-basic type="button" mode="link" size="sm" tabindex="-1" aria-haspopup="dialog"
                        :aria-label="$action.': '.$title"
                        x-on:keydown.enter="$event.stopPropagation()" x-on:keydown.space="$event.stopPropagation()"
                        x-on:click.stop="if ($event.detail < 2) $wire.openRow({{ $key }})">
                        {{ $action }} <i class="far fa-chevron-right" aria-hidden="true"></i>
                    </x-ui.buttons.button-basic>
                    @if($changedAt)
                        <time class="rt-table-meta" datetime="{{ $changedAt->toIso8601String() }}">Geändert am {{ $changedAt->format('d.m.Y, H:i') }}</time>
                    @endif
                </div>
                @break
        @endswitch
    </div>
@endforeach
