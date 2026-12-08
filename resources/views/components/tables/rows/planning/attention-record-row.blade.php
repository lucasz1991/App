@php
    $tab = data_get($item, 'view_tab', 'inbox');
    $zone = config('operations.display_timezone','Europe/Berlin');
@endphp
@foreach($columnsMeta as $column)
@php($cell = $column['key'])
<div class="min-w-0 px-2 py-2 {{ $hideClass($column['hideOn']) }}">
@if($cell === 'duty')<strong>{{ $item->user_name }}</strong><div class="ops-muted">{{ $item->title }}</div>
@elseif($cell === 'period')<span>{{ $item->starts_at ? $item->starts_at->setTimezone($zone)->format('d.m. H:i').' – '.$item->ends_at->setTimezone($zone)->format('d.m. H:i') : 'Planstand prüfen' }}</span><div class="ops-muted">{{ $item->actual_start ? 'Start '.$item->actual_start->setTimezone($zone)->format('H:i') : 'Kein Start gemeldet' }}@if($item->actual_end) · Ende {{ $item->actual_end->setTimezone($zone)->format('H:i') }}@endif</div>
@elseif($cell === 'state')
    <x-operations.status :value="$item->state" :label="$item->status"
        :tone="match($item->state) { 'start_missing','end_overdue','needs_review' => 'amber', 'running' => 'blue', 'ended' => 'green', default => 'slate' }" />
@elseif($cell === 'tolerances'){{ $item->start_grace_minutes }} / {{ $item->end_grace_minutes }} min
@elseif($cell === 'active'){{ $item->is_active ? 'Aktiv' : 'Inaktiv' }}
@elseif($cell === 'preference'){{ \App\Services\Operations\OperationsReminderService::KINDS[$item->kind] ?? $item->kind }}
@elseif($cell === 'quiet'){{ $item->lead_minutes }} min<div class="ops-muted">{{ $item->quiet_from ? $item->quiet_from.' – '.$item->quiet_until : '—' }}</div>
@elseif($cell === 'work_item')<strong>{{ $item->title }}</strong><div class="ops-muted">{{ $item->kind }}@if(filled($item->subject)) · {{ $item->subject }}@endif</div>
@elseif($cell === 'due'){{ $item->due_at ? $item->due_at->setTimezone($zone)->format('d.m. H:i') : '—' }}<div class="mt-1"><x-operations.status :value="$item->status"
        :tone="match((string) $item->status) { 'overdue','escalated' => 'red', 'pending','review','needs_review','requested','returned','submitted' => 'amber', 'open' => 'blue', 'approved','confirmed','accepted','done' => 'green', default => 'slate' }" /></div>
@elseif($cell === 'actions')
    @if($tab === 'board' && in_array($item->state, \App\Services\Operations\OperationsDutyMonitorService::OVERDUE_STATES, true))
        @if($caseNumber = $pageCases->get($item->monitor_case_key))
            <a class="rt-ui-button rt-ui-button-secondary" href="{{ \App\Support\Operations\OperationsPages::url('duty', ['view' => 'cases', 'record_type' => 'staffing-case', 'record' => $caseNumber, 'shift' => $item->shift_id]) }}">Prüffall #{{ $caseNumber }} öffnen</a>
        @elseif($canCreateCase ?? false)
            <x-ui.buttons.button-basic type="button" size="sm" wire:loading.attr="disabled" wire:target="escalate" wire:click="escalate({{ $item->assignment_id }},{{ $item->plan_revision }})">Prüffall anlegen</x-ui.buttons.button-basic>
        @else
            <span class="ops-muted">Fallanlage nicht verfügbar</span>
        @endif
    @elseif(in_array($tab,['profiles','reminders']))<x-ui.buttons.button-basic type="button" size="sm" wire:click="edit({{ $item->id }})">Bearbeiten</x-ui.buttons.button-basic>
    @elseif($tab === 'inbox')<x-ui.buttons.button-basic type="button" size="sm" wire:click="openItem('{{ $item->id }}')">Öffnen</x-ui.buttons.button-basic>@endif
@else{{ $item->{$cell} ?? '—' }}@endif
</div>
@endforeach
