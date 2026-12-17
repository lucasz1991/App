@if($selectedOrder)
            @php
                $selectedStatus = $selectedOrder->status instanceof \BackedEnum ? $selectedOrder->status->value : (string) $selectedOrder->status;
                $selectedPriority = $selectedOrder->priority instanceof \BackedEnum ? $selectedOrder->priority->value : (string) $selectedOrder->priority;
                // Betriebsbereit: kanonische Adresse ohne Umweg über die Legacy-Weiterleitung; sonst die Vorschau.
                $planningRoute = \App\Support\Operations\OperationsAccess::ready() ? null : 'admin.operations.preview';
                $planningUrl = fn (string $module, array $query = []) => $planningRoute === null
                    ? \App\Support\Operations\OperationsPages::moduleUrl($module, $query)
                    : route($planningRoute, ['module' => $module] + $query);
            @endphp
            <div class="rt-ops-panel__accent" aria-hidden="true"></div>
            {{-- Gemeinsames Gerüst der Detailfenster: Art, Titel, Kennzeile, Status; „Schließen“ oben rechts,
                 „Bearbeiten“ als beschrifteter Hauptknopf im Fuß. --}}
            <x-operations.panel.header eyebrow="Leistung" :title="$selectedOrder->title" icon="fa-briefcase" close-label="Leistungsdetails schließen">
                <x-slot:keyline>
                    <span class="rt-ops-panel__fact rt-ops-panel__fact--strong"><i class="far fa-hashtag" aria-hidden="true"></i>{{ $selectedOrder->order_number }}</span>
                    @if(filled($selectedOrder->customer?->company_name))
                        <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far fa-building" aria-hidden="true"></i>{{ $selectedOrder->customer->company_name }}</span>
                    @endif
                    <span class="rt-ops-panel__fact rt-ops-panel__fact--extra"><i class="far fa-clock" aria-hidden="true"></i>{{ $serviceDetailItem->count }} {{ $serviceDetailItem->count === 1 ? 'Schicht' : 'Schichten' }}</span>
                </x-slot:keyline>
                <x-slot:status><x-operations.status :value="$selectedOrder->status" icon /></x-slot:status>
            </x-operations.panel.header>
            @if($consolidated)
                @php
                    // Reiter als Linie mit Anzahl – ohne Symbole, wie in den Schichtdetails.
                    $detailTabs = collect($this->detailSections())->map(fn ($label, $key) => [
                        'label'=>$label,
                        'count'=>match ($key) { 'shifts'=>$serviceDetailItem->count, 'staffing'=>$serviceDetailItem->summary['reserved'], default=>null },
                        'alert'=>$key === 'staffing' && $serviceDetailItem->summary['open'] > 0,
                    ])->all();
                    $detailPrefix = 'service-detail-'.$this->getId();
                @endphp
                <x-operations.panel.tabs :tabs="$detailTabs" label="Leistungsdetails" :id-prefix="$detailPrefix" action="setDetailSection" :active="$detailSection" :overflow-hint="true" />
            @endif

            <div class="rt-ops-panel__body rt-modal-content" data-service-detail-body @if($detailOnly) wire:key="service-detail-body-{{ $this->getId() }}-{{ $detailSection }}" @endif>
                <x-operations.feedback />
                <div @if($consolidated) role="tabpanel" id="{{ $detailPrefix }}-panel-{{ $detailSection }}" aria-labelledby="{{ $detailPrefix }}-tab-{{ $detailSection }}" tabindex="0" @endif class="rt-service-detail-section" wire:loading.class="opacity-60" wire:target="setDetailSection">
            @if($consolidated && $detailSection === 'shifts')
                <x-operations.service-detail-shifts :item="$serviceDetailItem" :detail-only="$detailOnly" :planning-route="$planningRoute" />
            @endif
            @if($consolidated && $detailSection === 'staffing')
                <x-operations.service-detail-staffing :item="$serviceDetailItem" />
            @endif
            @if(!$consolidated || $detailSection === 'overview')
            {{-- Stand bisher als Fußnotiz in jedem Reiter; der Fuß trägt jetzt Verweise und Aktionen. --}}
            <p class="rt-service-detail-facts" data-service-detail-facts>{{ $selectedOrder->service_type ?: 'Leistungsart offen' }} · Bedarf: {{ $selectedOrder->required_staff }} · {{ $selectedOrder->priority->label() }}</p>
            <x-operations.service-detail-summary :item="$serviceDetailItem" />
            <div class="rt-service-detail-workflow">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                    <div>
                        <h3 class="text-sm font-semibold text-rt-text dark:text-rt-dark-text">Ablauf & Freigabe</h3>
                        <p class="mt-1 text-xs text-rt-muted dark:text-rt-dark-muted">Statuswechsel mit den bestehenden Prüfungen.</p>
                    </div>
                    <div class="block w-full sm:w-56" wire:key="order-status-{{ $selectedOrder->id }}-{{ $selectedStatus }}">
                        <span class="mb-1 block text-xs font-semibold text-rt-muted dark:text-rt-dark-muted">Status ändern</span>
                        <x-ui.forms.select wire:key="order-status-transition-{{ $selectedStatus }}" change="$wire.changeStatus($event.target.value)" :disabled="empty($transitionOptions)" aria-label="Status ändern">
                            <option value="" selected disabled>{{ empty($transitionOptions) ? 'Kein Folgestatus verfügbar' : 'Folgestatus auswählen' }}</option>
                            @foreach($transitionOptions as $option)
                                <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                            @endforeach
                        </x-ui.forms.select>
                    </div>
                </div>
                @error('statusChange') <p class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700 dark:bg-red-500/10 dark:text-red-300">{{ $message }}</p> @enderror
            </div>

            @endif

            @if($detailOpen && (!$consolidated || $detailSection === 'overview') && \App\Services\Operations\SiteSnapshotService::ready())
                <livewire:operations.routing-site-editor subject-type="order" :subject-id="$selectedOrder->id" :key="'routing-order-'.$selectedOrder->id" />
            @endif
            @if($detailOpen && (!$consolidated || $detailSection === 'planning') && \App\Support\Operations\PlanningSchema::ready())
                <livewire:operations.order-demands :order-id="$selectedOrder->id" :key="'demand-'.$selectedOrder->id" />
            @endif
            @if($detailOpen && (!$consolidated || $detailSection === 'overview') && \Illuminate\Support\Facades\Schema::hasTable('commercial_offer_revisions') && auth()->user()->can('operations.manage'))
                <livewire:operations.commercial-offers subject-type="Order" :subject-id="$selectedOrder->id" :key="'commercial-order-'.$selectedOrder->id" />
            @endif
            @if((!$consolidated || $detailSection === 'overview') && ($selectedOrder->description || $selectedOrder->notes))
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    @if($selectedOrder->description)
                        <div class="rounded-xl border border-rt-border/70 p-3.5 dark:border-rt-dark-border/70">
                            <p class="text-[10px] font-semibold uppercase tracking-[0.12em] text-rt-soft">Beschreibung</p>
                            <p class="mt-2 whitespace-pre-line text-sm leading-6 text-rt-muted dark:text-rt-dark-muted">{{ $selectedOrder->description }}</p>
                        </div>
                    @endif
                    @if($selectedOrder->notes)
                        <div class="rounded-xl border border-rt-border/70 p-3.5 dark:border-rt-dark-border/70">
                            <p class="text-[10px] font-semibold uppercase tracking-[0.12em] text-rt-soft">Interne Notiz</p>
                            <p class="mt-2 whitespace-pre-line text-sm leading-6 text-rt-muted dark:text-rt-dark-muted">{{ $selectedOrder->notes }}</p>
                        </div>
                    @endif
                </div>
            @endif

            <div @class(['mt-5 grid gap-4','lg:grid-cols-2'=>!$consolidated])>
                @if(!$consolidated || (!$detailOnly && $detailSection === 'planning'))
                <section>
                    <h3 class="text-sm font-semibold text-rt-text dark:text-white">Schichten</h3>
                    <div class="mt-2 divide-y divide-rt-border/60 rounded-xl border border-rt-border/70 dark:divide-rt-dark-border/60 dark:border-rt-dark-border/70">
                        @forelse($selectedOrder->shifts as $shift)
                            <div class="px-3.5 py-3" wire:key="order-shift-{{ $shift->id }}">
                                <div class="flex items-center justify-between gap-2">
                                    @if($detailOnly)
                                        <x-ui.buttons.button-basic mode="link" type="button" x-on:click="$dispatch('close'); $wire.detailOpen = false; $dispatch('operations-shift-detail-request', { id: {{ $shift->id }} })" class="min-h-11 min-w-0 text-left"><span class="break-words">{{ $shift->title }}</span></x-ui.buttons.button-basic>
                                    @else
                                        <x-ui.buttons.button-basic mode="link" data-no-navigate :href="$planningUrl('shift-management', ['order' => $selectedOrder->id, 'shift' => $shift->id])" class="min-h-11 min-w-0 text-left"><span class="break-words">{{ $shift->title }}</span></x-ui.buttons.button-basic>
                                    @endif
                                    <x-operations.status :value="$shift->status" />
                                </div>
                                @php($shiftStaffing = \App\Support\Operations\ShiftCardData::from($shift, config('operations.display_timezone')))
                                <p class="mt-1 text-xs text-rt-muted dark:text-rt-dark-muted">{{ $shift->starts_at?->format('d.m.Y H:i') }} · {{ $shiftStaffing->closed ? $shiftStaffing->plannedPlacesLabel() : $shiftStaffing->reserved.'/'.$shiftStaffing->required.' reserviert' }}</p>
                                @php($historicalPeople = $shift->assignments->filter(fn ($assignment) => $assignment->status === \App\Enums\ShiftAssignmentStatus::Reported)->map(fn ($assignment) => $assignment->user?->name)->filter()->unique())
                                @if($historicalPeople->isNotEmpty())
                                    <p class="mt-1 text-xs text-rt-muted dark:text-rt-dark-muted">Historisch gemeldet: {{ $historicalPeople->implode(', ') }}</p>
                                @endif
                            </div>
                        @empty
                            <p class="px-4 py-6 text-center text-sm text-rt-muted dark:text-rt-dark-muted">Noch keine Schichten angelegt.</p>
                        @endforelse
                    </div>
                </section>
                @endif
                @if(!$consolidated || $detailSection === 'history')
                <section>
                    <h3 class="text-sm font-semibold text-rt-text dark:text-white">Statusverlauf</h3>
                    <div class="mt-2 space-y-2">
                        @forelse($selectedOrder->statusHistory->take(6) as $history)
                            <div class="rounded-xl border border-rt-border/70 px-3.5 py-3 dark:border-rt-dark-border/70" wire:key="order-history-{{ $history->id }}">
                                <p class="text-xs font-semibold text-rt-text dark:text-white">{{ method_exists($history->to_status, 'label') ? $history->to_status->label() : \Illuminate\Support\Str::headline((string) ($history->to_status instanceof \BackedEnum ? $history->to_status->value : $history->to_status)) }}</p>
                                <p class="mt-1 text-[11px] text-rt-muted dark:text-rt-dark-muted">{{ $history->changed_at?->format('d.m.Y H:i') ?? $history->created_at?->format('d.m.Y H:i') }}</p>
                                @if($history->changedBy)<x-user.public-info :user="$history->changedBy" :size="6" :show-presence="false" class="mt-2" />@else<span class="ops-muted">System</span>@endif
                                @if($history->note)<p class="mt-1 text-xs text-rt-muted dark:text-rt-dark-muted">{{ $history->note }}</p>@endif
                            </div>
                        @empty
                            <p class="rounded-xl border border-dashed border-rt-border px-4 py-6 text-center text-sm text-rt-muted dark:border-rt-dark-border dark:text-rt-dark-muted">Noch keine Statusänderung protokolliert.</p>
                        @endforelse
                    </div>
                </section>
                @endif
            </div>
            @if($consolidated && $detailOpen && in_array($detailSection,['proofs','costs'],true))
                <livewire:operations.service-fulfilment :tab="$detailSection" :order-id="$selectedOrder->id" :initial-record-id="$detailSection === 'proofs' ? $fulfilmentRecordId : null" :embedded="true" :key="'order-fulfilment-'.$selectedOrder->id.'-'.$detailSection" />
            @endif
                </div>
            </div>
            {{-- Fuß nach dem gemeinsamen Gerüst: Verweise links, „Schließen“ und die Hauptaktion rechts. --}}
            <x-operations.panel.footer>
                <x-slot:links class="rt-service-detail-links">
                    @if($originInquiry)<x-ui.buttons.button-basic size="sm" mode="link" data-no-navigate :href="route('operations.page',['page'=>'cases','view'=>'inbox','inquiry'=>$originInquiry->id,'customer'=>$selectedOrder->customer_id])">{{ $originInquiry->number }}</x-ui.buttons.button-basic>@endif
                    <x-ui.buttons.button-basic size="sm" mode="link" data-no-navigate :href="route('operations.page',['page'=>'customers','customer'=>$selectedOrder->customer_id])"><i class="far fa-building" aria-hidden="true"></i>Kundenakte</x-ui.buttons.button-basic>
                    <x-ui.buttons.button-basic size="sm" mode="link" data-no-navigate :href="$planningUrl('shift-management', ['order'=>$selectedOrder->id])"><i class="far fa-th-list" aria-hidden="true"></i>Schichtplan</x-ui.buttons.button-basic>
                    <x-ui.buttons.button-basic size="sm" mode="link" data-no-navigate :href="$planningUrl('calendar', ['order'=>$selectedOrder->id])"><i class="far fa-calendar-alt" aria-hidden="true"></i>Kalender</x-ui.buttons.button-basic>
                </x-slot:links>
                <kbd class="rt-ops-panel__kbd" title="Mit Esc schließen">Esc</kbd>
                <x-ui.buttons.button-basic type="button" x-on:click="$dispatch('close')">Schließen</x-ui.buttons.button-basic>
                {{-- Eingebettet (Kundenakte, Schichtplan) schließt der Klick zuerst die Hülle; die Hülle
                     reicht das Ereignis vom Knopf an das Fenster weiter. --}}
                <span class="rt-ops-panel__footer-proxy" @if($embeddedDetail) x-on:click="$dispatch('close')" @endif>
                    <x-ui.buttons.button-basic type="button" mode="primary" wire:click="editOrder({{ $selectedOrder->id }})" wire:loading.attr="disabled" wire:target="editOrder" data-service-detail-edit>
                        <i class="far fa-pen" aria-hidden="true"></i>Bearbeiten
                    </x-ui.buttons.button-basic>
                </span>
            </x-operations.panel.footer>
        @else
            <div class="flex min-h-80 flex-col items-center justify-center text-center">
                <i class="fad fa-mouse-pointer text-3xl text-rt-soft" aria-hidden="true"></i>
                <h2 class="mt-3 text-sm font-semibold text-rt-text dark:text-white">Auftrag auswählen</h2>
                <p class="mt-1 max-w-sm text-xs leading-5 text-rt-muted dark:text-rt-dark-muted">Wähle einen Auftrag aus, um Details und Planungsstatus zu sehen.</p>
            </div>
        @endif
