@props([
    'shift',
    // \App\Support\Operations\ShiftCardData der Schicht (Besetzungszahlen).
    'staffing',
    'timezone',
    // Geplante Pause und Qualifikationen gibt es nur im eingerichteten Betrieb.
    'native' => true,
    // Auftragsblock nur zeigen, wenn der Aufrufer den Auftrag vollständig geladen hat.
    'showOrder' => true,
])
{{--
    Kern der Schichtübersicht – derselbe Aufbau aus Schichtplan und Kalender:
    1. Besetzung mit Namen und Stand der Rückmeldung
    2. Zeit & Ort als zwei Textzeilen, die Karte eingeklappt
    3. Auftrag / Leistung
    Slot "crewActions": Knöpfe im Kopf der Besetzung (z. B. „Besetzung ändern“).
--}}
@php
    $closed = $staffing->closed;
    $statusOrder = ['confirmed' => 0, 'requested' => 1, 'reported' => 2, 'declined' => 3, 'cancelled' => 4];
    $statusValue = fn ($assignment): string => $assignment->status instanceof \BackedEnum ? (string) $assignment->status->value : (string) $assignment->status;
    // Offene Schicht: nur wer einen Platz belegt (angefragt/bestätigt). Abgeschlossen: der dokumentierte Stand.
    $crew = $shift->assignments
        ->filter(fn ($assignment) => $closed || ($assignment->status instanceof \App\Enums\ShiftAssignmentStatus && $assignment->status->blocksAvailability()))
        ->sortBy(fn ($assignment) => $statusOrder[$statusValue($assignment)] ?? 9)
        ->values();
    $start = $shift->starts_at?->copy()->setTimezone($timezone)->locale('de');
    $end = $shift->ends_at?->copy()->setTimezone($timezone)->locale('de');
    $window = null;
    $duration = null;
    if ($start && $end) {
        $window = $start->isSameDay($end)
            ? $start->isoFormat('dd, DD.MM.YYYY').' · '.$start->format('H:i').'–'.$end->format('H:i')
            : $start->isoFormat('dd, DD.MM.YYYY HH:mm').' – '.$end->isoFormat('dd, DD.MM.YYYY HH:mm');
        $minutes = (int) round(abs($end->getTimestamp() - $start->getTimestamp()) / 60);
        $duration = $minutes > 0 ? rtrim(rtrim(number_format($minutes / 60, 2, ',', ''), '0'), ',').' Std.' : null;
    }
    $timeNotes = collect([$duration, $native ? 'Pause '.(int) $shift->planned_break_minutes.' Min.' : null])->filter()->implode(', ');
    $shiftTimezone = filled($shift->timezone) && $shift->timezone !== $timezone ? (string) $shift->timezone : null;
    $location = $shift->location_name ?: $shift->order?->location_name;
    $preview = \App\Support\Operations\TimelineLocationPreview::fromShift($shift, true);
    $place = $preview['place'] ?? null;
    $activity = $shift->activity_requirements['title'] ?? ($shift->role_name ?: null);
    $qualifications = $native && $shift->relationLoaded('qualifications') ? $shift->qualifications : collect();
    $order = $shift->order;
    $siblings = $order && array_key_exists('shifts_count', $order->getAttributes()) ? (int) $order->shifts_count : null;
    // Die Tätigkeit steht neben dem Stand der Besetzung – eine eigene Zeile bräuchte am Desktop unnötig Höhe.
    $crewMeta = collect([
        $closed ? $staffing->plannedPlacesLabel() : $staffing->reserved.' von '.$staffing->required.' eingeplant',
        filled($activity) ? $activity : null,
    ])->filter()->implode(' · ');
@endphp
<x-operations.panel.group :title="$closed ? 'Historische Besetzung' : 'Besetzung'" :meta="$crewMeta" data-shift-overview-crew>
    @isset($crewActions)
        <x-slot:actions>{{ $crewActions }}</x-slot:actions>
    @endisset
    @if($crew->isNotEmpty() || $staffing->open > 0)
        <ul class="rt-ops-panel__people">
            @foreach($crew as $assignment)
                @php
                    $state = $statusValue($assignment);
                    $responded = $assignment->responded_at?->copy()->setTimezone($timezone);
                    $stand = match ($state) {
                        'confirmed' => 'bestätigt'.($responded ? ' am '.$responded->format('d.m.').' um '.$responded->format('H:i') : ''),
                        'requested' => 'angefragt · Antwort offen',
                        'declined' => 'abgelehnt'.($responded ? ' am '.$responded->format('d.m.').' um '.$responded->format('H:i') : ''),
                        'cancelled' => 'storniert',
                        'reported' => 'historisch gemeldet',
                        default => null,
                    };
                    $personLine = collect([$assignment->user?->profile?->position, $stand])->filter()->implode(' · ');
                @endphp
                <li class="rt-ops-panel__person" data-state="{{ $state }}" wire:key="shift-overview-person-{{ $assignment->id }}">
                    <x-operations.staffing-avatar :user="$assignment->user" />
                    <div class="rt-ops-panel__person-text">
                        <strong>{{ $assignment->user?->name ?: 'Unbekannter Mitarbeiter' }}</strong>
                        @if($personLine !== '')<span>{{ $personLine }}</span>@endif
                    </div>
                    <x-operations.status :value="$assignment->status" icon />
                </li>
            @endforeach
            @if($staffing->open > 0)
                <li class="rt-ops-panel__person rt-ops-panel__person--open" data-state="open">
                    <x-operations.staffing-avatar variant="open" />
                    <div class="rt-ops-panel__person-text">
                        <strong>{{ $staffing->open }} {{ $staffing->open === 1 ? 'Platz offen' : 'Plätze offen' }}</strong>
                        @if($crew->isEmpty())<span>Noch niemand eingeteilt.</span>@endif
                    </div>
                </li>
            @endif
        </ul>
    @else
        <p class="rt-ops-panel__text">{{ $closed ? 'Keine Zuweisung dokumentiert.' : 'Noch niemand eingeteilt.' }}</p>
    @endif
    @if($qualifications->isNotEmpty())
        <dl class="rt-ops-panel__rows">
            <x-operations.panel.row label="Qualifikationen">
                <span class="rt-ops-panel__chips">@foreach($qualifications as $qualification)<x-ui.badge size="sm">{{ $qualification->name }}</x-ui.badge>@endforeach</span>
            </x-operations.panel.row>
        </dl>
    @endif
</x-operations.panel.group>

<x-operations.panel.group title="Zeit & Ort" data-shift-overview-when-where>
    <dl class="rt-ops-panel__rows">
        <x-operations.panel.row label="Zeit">
            @if($window)
                <time class="rt-ops-panel__num" datetime="{{ $start->toIso8601String() }}" title="{{ $timezone }}" data-shift-overview-time>{{ $window }}</time>
                @if($timeNotes !== '')<span class="rt-ops-panel__sub"> · {{ $timeNotes }}</span>@endif
                @if($shiftTimezone)<small>Angezeigt in {{ $timezone }} · Zeitzone der Schicht: {{ $shiftTimezone }}</small>@endif
            @else
                Kein vollständiger Zeitraum hinterlegt.
            @endif
        </x-operations.panel.row>
        <x-operations.panel.row label="Ort">
            {{-- Die Karte bleibt erreichbar, aber eingeklappt: der Schalter steht in der Zeile, die Karte klappt darunter auf. --}}
            <div class="rt-ops-panel__inline">
                <div>
                    <span data-shift-overview-place>{{ $location ?: 'Kein Einsatzort hinterlegt' }}</span>
                    <span class="rt-ops-panel__sub"> · {{ filled($place) && $place !== $location ? $place.' – ' : '' }}{{ $preview['label'] }}</span>
                </div>
                <details class="rt-ops-panel__more rt-ops-panel__more--inline" data-shift-detail-map>
                    <summary>
                        <i class="far fa-map" aria-hidden="true"></i>
                        <span data-more-closed>Karte anzeigen</span><span data-more-open>Karte ausblenden</span>
                    </summary>
                    <div class="rt-ops-panel__more-body">
                        <x-operations.timeline-mini-map :preview="$preview" :location="$location" />
                    </div>
                </details>
            </div>
        </x-operations.panel.row>
    </dl>
</x-operations.panel.group>

@if($showOrder)
    <x-operations.panel.group title="Auftrag / Leistung"
        :meta="$siblings === null ? null : $siblings.' '.($siblings === 1 ? 'Schicht insgesamt' : 'Schichten insgesamt')" data-shift-parent-context>
        @if($order)
            <dl class="rt-ops-panel__rows">
                <x-operations.panel.row label="Leistung">
                    {{ $order->title }}
                    @if(filled($order->order_number))<span class="rt-ops-panel__num rt-ops-panel__sub"> · {{ $order->order_number }}</span>@endif
                </x-operations.panel.row>
                <x-operations.panel.row label="Kunde">{{ $order->customer?->company_name ?: '—' }}</x-operations.panel.row>
            </dl>
        @else
            <p class="rt-ops-panel__text">Zugehöriger Auftrag nicht verfügbar.</p>
        @endif
    </x-operations.panel.group>
@endif
