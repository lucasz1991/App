{{-- Prüfdialog „Übergabe / Tausch prüfen“: erst der Kontext, dann die Entscheidung über die Knöpfe im Fuß. --}}
@if($transferReview)
    <section class="rt-wfp-context ops-full" aria-label="{{ $transferReview['swap'] ? 'Beantragter Tausch' : 'Beantragte Übergabe' }}" data-wfp-context="transfer">
        @foreach($transferReview['duties'] as $duty)
            <div class="rt-wfp-context__duty">
                <div class="rt-wfp-context__head">
                    <i class="far {{ $transferReview['swap'] ? 'fa-exchange-alt' : 'fa-long-arrow-right' }}" aria-hidden="true"></i>
                    <strong>{{ $duty['title'] }}</strong>
                    <span>{{ $duty['when'] }}@if($duty['meta'] !== '') · {{ $duty['meta'] }}@endif</span>
                </div>
                <div class="rt-wfp-context__people">
                    <div class="rt-wfp-person">
                        <x-operations.staffing-avatar :user="$duty['from']" />
                        <div><span>gibt ab</span><strong>{{ $duty['from']?->name ?? 'Unbekannt' }}</strong></div>
                    </div>
                    <i class="far fa-arrow-right rt-wfp-context__arrow" aria-hidden="true"></i>
                    <div class="rt-wfp-person">
                        <x-operations.staffing-avatar :user="$duty['to']" />
                        <div><span>{{ $duty['toNote'] }}</span><strong>{{ $duty['to']?->name ?? 'Unbekannt' }}</strong></div>
                    </div>
                </div>
            </div>
        @endforeach
        <p class="rt-wfp-context__note">
            @if($transferReview['note'] !== '')<span>Notiz zum Antrag:</span> „{{ $transferReview['note'] }}“@else<span>Ohne Notiz zum Antrag.</span>@endif
            @if($transferReview['requestedAt']) · beantragt von {{ $transferReview['requestedBy'] ?? 'Unbekannt' }} am {{ $transferReview['requestedAt'] }}@endif
        </p>
    </section>

    @if($transferReview['checks'] !== [])
        <section class="rt-wfp-checks ops-full" aria-label="Prüfhinweise" data-wfp-checks>
            <h3 class="rt-wfp-checks__title">Prüfhinweise</h3>
            @foreach($transferReview['checks'] as $group)
                <div class="rt-wfp-checks__group">
                    @if(count($transferReview['checks']) > 1 && $group['person'] !== '')<p class="rt-wfp-checks__who">{{ $group['person'] }} übernimmt „{{ $group['duty'] }}“</p>@endif
                    <ul class="rt-wfp-checks__list">
                        @foreach($group['items'] as $item)
                            <li><x-ui.badge :color="$item['tone'] === 'ok' ? 'green' : 'amber'" size="sm" :icon="$item['tone'] === 'ok' ? 'fa-check' : 'fa-exclamation-triangle'" data-wfp-check="{{ $item['tone'] }}">{{ $item['label'] }}</x-ui.badge></li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
            <p class="rt-employee-form__hint">Stand von jetzt, unverbindlich. Beim Freigeben prüft das System alles erneut und zusätzlich die Anreise.</p>
        </section>
    @endif

    @if($transferReview['ownRequest'])
        <div class="ops-full"><x-ui.feedback.alert type="info" :dismissible="false">Du bist an diesem Antrag selbst beteiligt. Die Entscheidung trifft eine andere Person aus der Disposition.</x-ui.feedback.alert></div>
    @else
        <x-operations.field label="Begründung (nur beim Ablehnen nötig)" model="form.note" type="textarea" rows="3" maxlength="1000" placeholder="Beim Freigeben freiwillig" :wide="true" />
    @endif
@endif
