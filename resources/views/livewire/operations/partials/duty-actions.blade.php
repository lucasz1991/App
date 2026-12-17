{{--
    Aktionen zu einem Dienst der Leitstelle – dieselben Knöpfe in der Zeile, unter „Jetzt handeln“
    und im Seitenpanel „Details“. Erwartet $row (Zeile der Tafel), $pageCases, $canCreateCase, $callableIds.
    Mit 'details' => true kommt der Knopf „Details“ dazu.
--}}
@php
    $actionMonitor = \App\Services\Operations\OperationsDutyMonitorService::class;
    $rowOverdue = in_array($row->state, $actionMonitor::OVERDUE_STATES, true);
    $rowNeedsAction = in_array($row->state, $actionMonitor::ACTION_STATES, true);
    $rowCase = $rowOverdue ? $pageCases->get($row->monitor_case_key ?? null) : null;
@endphp
@if($rowNeedsAction && $callableIds->contains($row->user_id))
    <x-ui.buttons.button-basic type="button" size="sm" wire:click="callEmployee({{ (int) $row->user_id }})" wire:loading.attr="disabled" wire:target="callEmployee({{ (int) $row->user_id }})"
        aria-label="{{ $row->user_name }} anrufen" data-duty-call><i class="far fa-phone" aria-hidden="true"></i>Anrufen</x-ui.buttons.button-basic>
@endif
@if($rowOverdue)
    @if($rowCase)
        <x-ui.buttons.button-basic size="sm" :href="\App\Support\Operations\OperationsPages::url('duty', ['view' => 'cases', 'record_type' => 'staffing-case', 'record' => $rowCase, 'shift' => $row->shift_id])" wire:navigate>Prüffall #{{ $rowCase }} öffnen</x-ui.buttons.button-basic>
    @elseif($canCreateCase ?? false)
        <x-ui.buttons.button-basic type="button" size="sm" mode="primary" wire:loading.attr="disabled" wire:target="escalate" wire:click="escalate({{ (int) $row->assignment_id }},{{ (int) $row->plan_revision }})"><i class="far fa-plus" aria-hidden="true"></i>Prüffall anlegen</x-ui.buttons.button-basic>
    @else
        <span class="ops-muted">Fallanlage nicht verfügbar</span>
    @endif
@endif
@if($details ?? false)
    <x-ui.buttons.button-basic type="button" size="sm" wire:click="openDuty({{ (int) $row->assignment_id }})" wire:loading.attr="disabled" wire:target="openDuty({{ (int) $row->assignment_id }})"
        aria-label="Details zu {{ $row->user_name }}">Details</x-ui.buttons.button-basic>
@endif
