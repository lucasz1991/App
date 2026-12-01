@section('title', $definition['label'])
<x-ui.page :title="$area === 'work' ? null : $definition['label']" :auto-intro="false" :class="in_array($area, ['work', 'absences'], true) ? 'rt-personal-workspace-page rt-workday-page' : 'rt-personal-workspace-page'" content-class="rt-personal-workspace-content">
    @if($area === 'work')
        <div x-data style="display: contents" data-workday-title>
            <template x-teleport="[data-topbar-page-title]">
                <h1 class="rt-shell-page-title" title="{{ $definition['label'] }}">{{ $definition['label'] }}</h1>
            </template>
        </div>
    @endif
    @switch($definition['view'])
        @case('my-work')<livewire:operations.my-work :focus="(string) $definition['tab']" :initial-tab="$initialTab" :initial-request="$initialRequest" :key="'my-work-'.$area" />@break
        @case('capacity')<livewire:operations.customer-capacity-consent />@break
        @case('planning')<livewire:operations.workforce-planning :personal="true" :tab="request()->query('planning_tab') === 'offers' ? 'offers' : 'wishes'" />@break
        @case('account')<livewire:operations.workforce-accounts :personal="true" />@break
        @case('personnel')<livewire:operations.personnel-enhancements :personal="true" :embedded="true" :tab="$definition['tab']" :key="'personnel-'.$area" />@break
        @case('operations')
            @if($definition['tab'] === 'terminal')
                <livewire:operations.time-administration :personal="true" :embedded="true" tab="terminal" :key="'operations-'.$area" />
            @else
                <livewire:operations.service-fulfilment :personal="true" :embedded="true" :tab="$definition['tab']" :key="'operations-'.$area" />
            @endif
            @break
    @endswitch
</x-ui.page>
