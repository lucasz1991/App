{{-- Formularbearbeitung, Reiter „Bearbeiten“: Kunde, Positionen und Planungsvorschläge. --}}
<section class="rt-intake-drawer__body rt-intake-drawer__review" id="intake-drawer-{{ $this->getId() }}-panel-review" role="tabpanel" aria-labelledby="intake-drawer-{{ $this->getId() }}-tab-review" @if($detailTab !== 'review') hidden @endif>
    @if($selected->status === 'not_inquiry')
        <p class="ops-muted" role="status">Als „Keine Anfrage“ abgeschlossen. Zum erneuten Prüfen die Markierung im Postfach zurücksetzen.</p>
    @else
        @php
            $analysisPositions = $currentProposals->isEmpty() && $selected->processed_source_revision === $selected->source_revision
                ? collect($selected->analysis['positions'] ?? [])->filter(fn ($position) => is_array($position))->values() : collect();
        @endphp
        @if($customerEditorOpen || $drawerState['customerDirty'] || (!$selected->customer && $currentProposals->isEmpty() && $analysisPositions->isEmpty()))
            @include('livewire.operations.partials.ai-intake-drawer-customer')
        @endif
        @if($manualEditorOpen)
            <section class="rt-intake-drawer__position rt-intake-drawer__form" aria-label="Neue Position erfassen" data-intake-manual-editor>
                <h3>Position erfassen</h3>
                @include('livewire.operations.partials.ai-intake-position-form', ['payload' => []])
            </section>
        @endif

        @if(!$manualEditorOpen && !$customerEditorOpen)
        <section class="rt-intake-drawer__positions" aria-label="Positionen und Planungsvorschläge" wire:loading.attr="inert" wire:target="selectDrawerPosition">
            @if($proposal = $currentProposals->firstWhere('id', $drawerState['activeProposalId']))
                @php
                    $payload = $proposal->payload ?? [];
                    $currentProposal = $proposal->source_revision === $selected->source_revision && $selected->revision === $selectedRevision;
                    $canCorrect = $currentProposal && !in_array($proposal->status, ['applied', 'stale'], true) && (!$proposal->inquiry || in_array($proposal->inquiry->status, ['new', 'verified'], true));
                    $positionConfirmed = !empty($payload['review_confirmation']['actor_id']) && ($payload['review_confirmation']['source_revision'] ?? null) === $selected->source_revision;
                @endphp
                <header class="rt-intake-drawer__position-header">
                    @if($currentProposals->count() > 1)
                        <div class="rt-intake-drawer__position-picker">
                            <x-ui.forms.label :for="'intake-drawer-position-'.$this->getId()" value="Leistung" />
                            <x-ui.forms.select :id="'intake-drawer-position-'.$this->getId()" action="selectDrawerPosition" :value="$drawerState['activeProposalId']" :confirm-selection="true" :disabled="$editingProposalId !== null || $planningProposalId !== null || $drawerState['stale'] || $drawerState['customerDirty']">
                                @foreach($currentProposals as $option)<option value="{{ $option->id }}" @selected($drawerState['activeProposalId'] === $option->id)>{{ $option->position_index + 1 }} · {{ $option->payload['demand']['title'] ?? 'Leistung prüfen' }}</option>@endforeach
                            </x-ui.forms.select>
                        </div>
                    @else
                        <div><span class="rt-intake-drawer__eyebrow">Leistung {{ $proposal->position_index + 1 }}</span><h3>{{ $payload['demand']['title'] ?? 'Leistung prüfen' }}</h3></div>
                    @endif
                    @if(($edit = $drawerState['positionEdit'] ?? null) && !$edit['disabled'])
                        <x-ui.buttons.button-basic type="button" size="sm" wire:click="{{ $edit['action'] }}" wire:loading.attr="disabled" data-intake-edit-position="{{ $proposal->id }}" :aria-label="$edit['label']" :title="$edit['label']"><i class="far fa-pen" aria-hidden="true"></i><span>{{ $edit['label'] }}</span></x-ui.buttons.button-basic>
                    @endif
                </header>
                <article class="rt-intake-drawer__position" aria-label="{{ $payload['demand']['title'] ?? 'Leistung prüfen' }}" wire:key="drawer-position-{{ $proposal->id }}-{{ $proposal->revision }}" data-intake-drawer-position="{{ $proposal->id }}">
                    @if($editingProposalId === $proposal->id && $canCorrect)
                        <div class="rt-intake-drawer__form">@include('livewire.operations.partials.ai-intake-position-form')</div>
                    @else
                        @php $visual = \App\Support\Operations\AiIntakeVisualContext::forDemand($payload['demand'] ?? [], $proposal->inquiry?->order); @endphp
                        <x-operations.intake.visuals :visual="$visual" :identity="'proposal-'.$proposal->id" />
                        <x-operations.intake.facts :activities="$activityCatalog ?? []" class="rt-intake-drawer__facts" :demand="$payload['demand'] ?? []" variant="drawer" :assumptions="$payload['assumptions'] ?? []" :confirmed="$positionConfirmed" />
                    @endif

                    @if($currentProposal && $proposal->error_code === 'reply_position_review')<p class="ops-muted">Diese Antwort muss zuerst einer vorhandenen Position zugeordnet werden.</p>
                    @elseif($currentProposal && $proposal->error_code === 'native_workflow_active')<p class="ops-muted">Angebot oder Beauftragung laufen bereits. Bitte die bestehende Anfrage öffnen.</p>@endif
                    @if($currentProposal && $proposal->error_code === 'reply_position_review')
                        <form wire:submit="mapProposal({{ $proposal->id }},{{ $proposal->revision }})" class="ops-stack rt-intake-drawer__mapping"><x-operations.field :id="'drawer-map-'.$this->getId().'-'.$proposal->id" label="Vorhandene Anfrage für diese Antwort" :model="'mappingInquiryIds.'.$proposal->id" type="select"><option value="">Position ausdrücklich zuordnen</option>@foreach(($payload['candidate_inquiry_ids'] ?? []) as $candidateId)@if($candidate = $mappingInquiries->get($candidateId))<option value="{{ $candidate->id }}">{{ $candidate->number }} · {{ $candidate->title }} · {{ $candidate->location_name }}</option>@endif @endforeach</x-operations.field></form>
                    @endif
                    @if($proposal->inquiry && $planningProposalId === $proposal->id)@include('livewire.operations.partials.ai-intake-planning')@endif

                </article>
            @elseif($analysisPositions->isNotEmpty())
                <div class="rt-intake-drawer__previews" wire:key="drawer-previews-{{ $selected->id }}-{{ $selected->source_revision }}-{{ $analysisPositions->count() }}" x-data="{ preview: '0' }">
                    @if($analysisPositions->count() > 1)
                        <label class="rt-intake-drawer__position-picker">
                            <span>Erkannte Position</span>
                            <select class="rt-ui-field-control" x-model="preview">
                                @foreach($analysisPositions as $index => $position)
                                    <option value="{{ $index }}">{{ $index + 1 }} · {{ $position['title'] ?? 'Leistung prüfen' }}</option>
                                @endforeach
                            </select>
                        </label>
                    @endif
                    @foreach($analysisPositions as $index => $position)
                        <article class="rt-intake-drawer__position" data-ai-intake-analysis-preview
                            wire:key="drawer-analysis-{{ $selected->id }}-{{ $selected->source_revision }}-{{ $index }}"
                            x-show="preview === @js((string) $index)" @if(!$loop->first) x-cloak @endif>
                            @if($analysisPositions->count() === 1)
                                <header class="rt-intake-drawer__position-header"><div><span class="rt-intake-drawer__eyebrow">Erkannte Position</span><h3>{{ $position['title'] ?? 'Leistung prüfen' }}</h3></div></header>
                            @endif
                            @php $visual = \App\Support\Operations\AiIntakeVisualContext::forDemand($position); @endphp
                            <x-operations.intake.visuals :visual="$visual" :identity="'analysis-'.$selected->id.'-'.$index" />
                            <x-operations.intake.facts :activities="$activityCatalog ?? []" class="rt-intake-drawer__facts" :demand="$position" variant="drawer" :assumptions="$position['assumptions'] ?? []" />
                        </article>
                    @endforeach
                </div>
            @elseif($currentProposals->isEmpty())
                <div class="rt-intake-drawer__empty"><h3>Noch keine Positionen</h3><p class="ops-muted">Angaben direkt per Formular erfassen. AI-Assist kann bei Bedarf unterstützen.</p></div>
            @endif
        </section>

        @endif
    @endif
</section>
