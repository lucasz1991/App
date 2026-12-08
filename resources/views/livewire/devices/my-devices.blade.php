<x-ui.page
    title="Meine Geräte"
    eyebrow="Mein Bereich"
    description="Zugeordnete Firmen- und Privatgeräte, Einrichtungsstatus und sichere nächste Schritte."
    :count="$assignments->count()"
    page-key="my-devices"
>
    <div class="space-y-5" data-my-devices>
        <div class="rounded-2xl border border-sky-200 bg-sky-50 p-4 text-sm text-sky-950 dark:border-sky-900 dark:bg-sky-950/30 dark:text-sky-100">
            <div class="flex items-start gap-3">
                <span class="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-sky-100 text-sky-700 dark:bg-sky-900"><i class="far fa-shield-alt h-5 w-5 text-lg leading-5 text-center"></i></span>
                <div>
                    <p class="font-semibold">Ihre Zugangsdaten bleiben bei Microsoft, Google und Apple</p>
                    <p class="mt-1 leading-6 text-sky-800 dark:text-sky-200/80">RailTime zeigt den Einrichtungsweg und den belegten Gerätestatus. Passwörter, MFA-Codes, Recovery Codes und private Schlüssel werden weder abgefragt noch gespeichert.</p>
                </div>
            </div>
        </div>

        @if($hasWindows || $release || $desktopClients->isNotEmpty())
            <section id="railtime-app" class="scroll-mt-24 rounded-2xl border border-rt-border bg-white p-5 shadow-rt-xs dark:border-rt-dark-border dark:bg-rt-dark-surface" aria-labelledby="railtime-app-heading" data-my-devices-desktop-app>
                <div class="grid gap-4 lg:grid-cols-[auto_1fr_auto] lg:items-start">
                    <span class="grid h-12 w-12 place-items-center rounded-xl bg-rt-red/10 text-rt-red"><i class="far fa-desktop h-6 w-6 text-xl leading-6 text-center"></i></span>
                    <div class="min-w-0">
                        <h2 id="railtime-app-heading" class="text-base font-bold text-rt-text dark:text-rt-dark-text">RailTime-App für Windows</h2>
                        <p class="mt-1 text-sm leading-6 text-rt-muted dark:text-rt-dark-muted">Die App öffnet RailTime wie ein eigenes Programm, richtet freigegebene Programme und das Vertrauen für signierte Listen ein und verbindet Outlook mit diesem PC.</p>
                        <ol class="mt-3 space-y-1 text-sm text-rt-text dark:text-rt-dark-text">
                            <li><span class="font-semibold">1.</span> Installer herunterladen und starten.</li>
                            <li><span class="font-semibold">2.</span> Den Einmalcode der IT in der App eintragen (die IT gibt ihn persönlich weiter).</li>
                            <li><span class="font-semibold">3.</span> Outlook erkennt die App danach auf diesem PC. Zeigt Outlook unter „Einstellungen“ noch „Diesen PC koppeln“, dort einmal bestätigen.</li>
                        </ol>
                        @if($desktopClients->isNotEmpty())
                            <ul class="mt-3 flex flex-wrap gap-2 text-xs">
                                @foreach($desktopClients as $desktopClient)
                                    @php $online = $desktopClient->last_seen_at?->gte(now()->subSeconds(\App\Services\DeviceManagement\Desktop\OutlookDesktopPairingService::RUNNING_SECONDS)); @endphp
                                    <li class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 font-semibold {{ $online ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-300' : 'border-rt-border text-rt-muted dark:border-rt-dark-border dark:text-rt-dark-muted' }}">
                                        <i class="far {{ $online ? 'fa-check' : 'fa-clock' }} h-3 w-3 text-[11px] leading-3 text-center"></i>
                                        {{ $desktopClient->device?->display_name ?: $desktopClient->device?->hostname ?: 'PC' }} · {{ $online ? 'App läuft' : 'zuletzt '.($desktopClient->last_seen_at?->diffForHumans() ?? 'noch nie') }}
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                    <div class="flex flex-col gap-2 lg:items-end">
                        @if($release)
                            <a href="{{ route('desktop-app.download') }}" class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-rt-red px-4 text-sm font-semibold text-white"><i class="far fa-download h-4 w-4 text-sm leading-4 text-center"></i>Installer herunterladen</a>
                            <p class="text-xs text-rt-muted dark:text-rt-dark-muted">Version {{ $release['version'] }} · {{ number_format($release['size'] / 1048576, 1, ',', '.') }} MB{{ $release['signed'] ? ' · signiert' : '' }}</p>
                            <p class="max-w-[16rem] break-all font-mono text-[10px] leading-4 text-rt-muted dark:text-rt-dark-muted" title="SHA-256">SHA-256 {{ $release['sha256'] }}</p>
                        @else
                            <span class="inline-flex min-h-11 items-center justify-center rounded-xl border border-amber-300 bg-amber-50 px-4 text-sm font-semibold text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300">Installer folgt durch die IT</span>
                        @endif
                    </div>
                </div>
            </section>
        @endif

        @forelse($assignments as $assignment)
            @php
                $device = $assignment->device;
                $checks = $device->readinessChecks->keyBy('check_key');
                $requiredLabels = app(\App\Services\DeviceManagement\DeviceReadinessService::class)->requiredChecks($device);
                $required = array_keys($requiredLabels);
                $passed = collect($required)->filter(fn($key) => in_array($checks->get($key)?->status, ['passed','not_applicable'], true))->count();
                $latestEnrollment = $device->enrollments->first();
            @endphp
            <article class="overflow-hidden rounded-2xl border border-rt-border bg-white shadow-rt-sm dark:border-rt-dark-border dark:bg-rt-dark-surface">
                <div class="grid gap-5 p-5 lg:grid-cols-[auto_1fr_auto] lg:items-center">
                    <span class="grid h-16 w-16 place-items-center rounded-2xl bg-rt-red/10 text-rt-red"><i class="far {{ in_array($device->form_factor, ['phone','tablet']) ? 'fa-mobile-alt' : 'fa-desktop' }} h-8 w-8 text-[28px] leading-8 text-center"></i></span>
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-lg font-bold text-rt-text dark:text-rt-dark-text">{{ $device->display_name ?: $device->hostname ?: 'Firmen-Gerät' }}</h2>
                            <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $passed === count($required) ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300' : 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-300' }}">{{ $passed === count($required) ? 'Einsatzbereit' : $passed.'/'.count($required).' Voraussetzungen' }}</span>
                        </div>
                        <p class="mt-1 text-sm text-rt-muted dark:text-rt-dark-muted">{{ $device->manufacturer }} {{ $device->model }} · {{ $device->asset_tag ?: $device->serial_number }} · {{ match($device->platform->value) {'macos'=>'macOS','ios'=>'iOS','ipados'=>'iPadOS',default=>ucfirst($device->platform->value)} }}</p>
                        <div class="mt-3 flex flex-wrap gap-x-5 gap-y-2 text-xs text-rt-muted dark:text-rt-dark-muted">
                            <span class="inline-flex items-center gap-1.5"><i class="far fa-map-marker-alt h-3.5 w-3.5 text-xs leading-[14px] text-center"></i>{{ $device->declared_location ?: 'Standort nicht gemeldet' }}</span>
                            <span class="inline-flex items-center gap-1.5"><i class="far fa-calendar h-3.5 w-3.5 text-xs leading-[14px] text-center"></i>Zugewiesen seit {{ $assignment->assigned_at?->format('d.m.Y') }}</span>
                            <span class="inline-flex items-center gap-1.5"><i class="far fa-sync-alt h-3.5 w-3.5 text-xs leading-[14px] text-center"></i>Sync {{ $device->last_synced_at?->diffForHumans() ?? 'noch nicht erfolgt' }}</span>
                        </div>
                    </div>
                    <div class="flex flex-wrap gap-2 lg:flex-col">
                        <livewire:devices.workplace-consent :device-id="$device->public_id" :key="'workplace-'.$device->public_id" />
                        @if($latestEnrollment)
                            <span class="inline-flex min-h-10 items-center justify-center rounded-xl border border-rt-border px-3 text-xs font-semibold text-rt-text dark:border-rt-dark-border dark:text-rt-dark-text">Einrichtung: {{ str_replace('_',' ',$latestEnrollment->status->value) }}</span>
                        @elseif($desktopClients->contains('device_id', $device->id))
                            <span class="inline-flex min-h-10 items-center justify-center rounded-xl border border-emerald-300 bg-emerald-50 px-3 text-xs font-semibold text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950 dark:text-emerald-300" data-my-device-app-connected>RailTime-App verbunden</span>
                        @else
                            <span class="inline-flex min-h-10 items-center justify-center rounded-xl border border-amber-300 bg-amber-50 px-3 text-xs font-semibold text-amber-800 dark:border-amber-900 dark:bg-amber-950 dark:text-amber-300">Einladung folgt durch IT</span>
                        @endif
                        <a href="{{ route('support') }}" wire:navigate class="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl bg-rt-red px-3 text-xs font-semibold text-white"><i class="far fa-life-ring h-4 w-4 text-sm leading-4 text-center"></i>Support anfordern</a>
                    </div>
                </div>

                <div class="border-t border-rt-border bg-rt-surface-muted/50 px-5 py-4 dark:border-rt-dark-border dark:bg-rt-dark-surface-muted/40">
                    <div class="grid gap-2 sm:grid-cols-2 xl:grid-cols-5">
                        @foreach($requiredLabels as $key => $label)
                            @php $status = $checks->get($key)?->status ?? 'unknown'; @endphp
                            <div class="flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-xs dark:bg-rt-dark-surface">
                                <span class="grid h-5 w-5 place-items-center rounded-full {{ in_array($status,['passed','not_applicable'],true) ? 'bg-emerald-100 text-emerald-700' : ($status === 'blocked' ? 'bg-red-100 text-red-700' : 'bg-amber-100 text-amber-700') }}"><i class="far {{ in_array($status,['passed','not_applicable'],true) ? 'fa-check' : ($status === 'blocked' ? 'fa-times' : 'fa-clock') }} h-3 w-3 text-[11px] leading-3 text-center"></i></span>
                                <span class="text-rt-text dark:text-rt-dark-text">{{ $label }}</span>
                            </div>
                        @endforeach
                    </div>
                </div>
            </article>
        @empty
            <div class="rounded-2xl border border-dashed border-rt-border bg-white p-10 text-center shadow-rt-xs dark:border-rt-dark-border dark:bg-rt-dark-surface">
                <span class="mx-auto grid h-14 w-14 place-items-center rounded-2xl bg-rt-surface-muted text-rt-muted dark:bg-rt-dark-surface-muted"><i class="far fa-box h-6 w-6 text-xl leading-6 text-center"></i></span>
                <h2 class="mt-4 text-lg font-bold text-rt-text dark:text-rt-dark-text">Noch kein Gerät zugewiesen</h2>
                <p class="mx-auto mt-2 max-w-lg text-sm leading-6 text-rt-muted dark:text-rt-dark-muted">Sobald die Verwaltung Ihnen ein Gerät aus dem virtuellen Lager zuweist, erscheint es hier mit dem persönlichen Einrichtungsstatus.</p>
            </div>
        @endforelse

        <div class="rounded-2xl border border-rt-border bg-white p-4 text-sm dark:border-rt-dark-border dark:bg-rt-dark-surface">
            <p class="font-semibold text-rt-text dark:text-rt-dark-text">Standort und Privatsphäre</p>
            <p class="mt-1 leading-6 text-rt-muted dark:text-rt-dark-muted">Die Ansicht verwendet den gemeldeten Arbeits- oder Lagerstandort, keine permanente Live-Ortung. Verwaltete Windows-Privatgeräte benötigen Ihre ausdrückliche Zustimmung: Ein Dienst mit Systemrechten ist kein isolierter Firmencontainer. Apple und Android erhalten gesonderte, plattformspezifische Einrichtungswege.</p>
        </div>
    </div>
</x-ui.page>
