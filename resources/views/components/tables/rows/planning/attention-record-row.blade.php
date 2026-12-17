@php
    $tab = data_get($item, 'view_tab', 'inbox');
    $zone = config('operations.display_timezone','Europe/Berlin');
    $monitor = \App\Services\Operations\OperationsDutyMonitorService::class;
    $needsAction = $tab === 'board' && in_array($item->state, $monitor::ACTION_STATES, true);
    // Freigaben, die nur Ja oder Nein brauchen, entscheidet die Arbeitsliste der Disposition im Seitenpanel.
    $decidesInPanel = $tab === 'inbox' && ! data_get($item, 'personal', false)
        && \Illuminate\Support\Str::startsWith((string) $item->id, ['absence-', 'approval-', 'time-']);
    // Plan am selben Tag: nur Uhrzeiten. Über Mitternacht oder im Mehrtages-Zeitraum steht das Datum dabei.
    if ($tab === 'board' && $item->starts_at) {
        $planStart = $item->starts_at->setTimezone($zone);
        $planEnd = $item->ends_at->setTimezone($zone);
        $planLabel = ($singleDay ?? false) && $planStart->toDateString() === ($boardDay ?? '')
            ? $planStart->format('H:i').' – '.$planEnd->format('H:i')
            : $planStart->format('d.m. H:i').' – '.$planEnd->format($planEnd->isSameDay($planStart) ? 'H:i' : 'd.m. H:i');
        $reportLabel = ($item->actual_start ? 'Start '.$item->actual_start->setTimezone($zone)->format('H:i') : 'Kein Start gemeldet')
            .($item->actual_end ? ' · Ende '.$item->actual_end->setTimezone($zone)->format('H:i') : '');
    }
@endphp
@foreach($columnsMeta as $column)
@php
    $cell = $column['key'];
@endphp
<div class="rt-ops-cell rt-ops-cell--{{ $cell }} min-w-0 px-2 py-2 {{ $hideClass($column['hideOn']) }}" @if($cell === 'duty' && $needsAction) data-duty-alert @endif>
@if($cell === 'duty')<strong class="rt-ops-cell__primary">{{ $item->user_name }}</strong><div class="ops-muted rt-ops-cell__secondary">{{ $item->title }}</div>
@elseif($cell === 'period')
    @if($item->starts_at)<span class="rt-ops-cell__phone-only">{{ $item->title }} · </span><span class="tabular-nums">{{ $planLabel }}</span><span class="rt-ops-cell__phone-only"> · {{ $reportLabel }}</span>
    @else<span>Planstand prüfen</span>@endif
@elseif($cell === 'report')
    @if($item->starts_at)<span @class(['tabular-nums', 'ops-muted' => ! $item->actual_start])>{{ $reportLabel }}</span>@else<span class="ops-muted">—</span>@endif
@elseif($cell === 'state')
    <x-operations.status :value="$item->state" :label="$item->status"
        :tone="match($item->state) { 'start_missing','end_overdue' => 'red', 'needs_review','start_due' => 'amber', 'running' => 'blue', 'ended' => 'green', default => 'slate' }" />
    @if(filled($item->remaining ?? null))<span class="rt-ops-cell__remaining tabular-nums" data-tone="{{ $item->remaining_tone }}">{{ $item->remaining }}</span>@endif
@elseif($cell === 'tolerances'){{ $item->start_grace_minutes }} / {{ $item->end_grace_minutes }} min
@elseif($cell === 'active'){{ $item->is_active ? 'Aktiv' : 'Inaktiv' }}
@elseif($cell === 'preference'){{ \App\Services\Operations\OperationsReminderService::KINDS[$item->kind] ?? $item->kind }}
@elseif($cell === 'quiet'){{ $item->lead_minutes }} min<div class="ops-muted">{{ $item->quiet_from ? $item->quiet_from.' – '.$item->quiet_until : '—' }}</div>
@elseif($cell === 'work_item')<strong class="rt-ops-cell__primary">{{ $item->title }}</strong><div class="ops-muted rt-ops-cell__secondary">{{ $item->kind }}</div>
@elseif($cell === 'subject')@if(filled($item->subject))<span>{{ $item->subject }}</span>@else<span class="ops-muted">—</span>@endif
@elseif($cell === 'deadline')
    @if($item->due_at)
        @php
            $dueDelta = $item->due_at->getTimestamp() - now()->getTimestamp();
            $dueSpan = $monitor::duration((int) ceil(abs($dueDelta) / 60));
        @endphp
        <span class="rt-ops-cell__remaining tabular-nums" data-tone="{{ $dueDelta < 0 ? 'red' : ($dueDelta < 86400 ? 'amber' : 'slate') }}">{{ $dueDelta < 0 ? 'überfällig seit '.$dueSpan : 'in '.$dueSpan }}</span>
        <div class="ops-muted rt-ops-cell__secondary tabular-nums">{{ $item->due_at->setTimezone($zone)->format('d.m. H:i') }}</div>
    @else<span class="ops-muted">ohne Frist</span>@endif
@elseif($cell === 'status')<x-operations.status :value="$item->status"
        :tone="match((string) $item->status) { 'overdue','escalated' => 'red', 'pending','review','needs_review','requested','returned','submitted' => 'amber', 'open' => 'blue', 'approved','confirmed','accepted','done' => 'green', default => 'slate' }" />
@elseif($cell === 'actions')
    @if($tab === 'board')
        <div class="rt-ops-cell__actions">
            @include('livewire.operations.partials.duty-actions', ['row' => $item, 'details' => ! $needsAction])
        </div>
    @elseif($tab === 'reminders')<x-ui.buttons.button-basic type="button" size="sm" wire:click="edit({{ $item->id }})">Bearbeiten</x-ui.buttons.button-basic>
    @elseif($tab === 'inbox')
        <div class="rt-ops-cell__actions">
            <x-ui.buttons.button-basic type="button" size="sm" wire:click="openItem('{{ $item->id }}')" wire:loading.attr="disabled" wire:target="openItem('{{ $item->id }}')"><i class="far fa-arrow-right" aria-hidden="true"></i>{{ $decidesInPanel ? 'Entscheiden' : 'Öffnen' }}</x-ui.buttons.button-basic>
        </div>
    @endif
@else{{ $item->{$cell} ?? '—' }}@endif
</div>
@endforeach
