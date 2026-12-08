<x-ui.page title="Desktopclients" eyebrow="IT & Betrieb" description="Windows-Pilot: Geräte verbinden, lokale Berechtigungen vorbereiten und bestätigte Softwareaufträge verfolgen." page-key="device-desktop-clients">
    <x-slot:actions>
        @if($softwareReady)<a href="{{ route('devices.software') }}" class="rounded-xl border border-rt-border px-4 py-3 text-sm font-semibold">Software</a>@endif
        <a href="{{ route('devices.index') }}" class="rounded-xl border border-rt-border px-4 py-3 text-sm font-semibold">Zur Geräteübersicht</a>
    </x-slot:actions>
    @php
        $button = 'min-h-11 rounded-xl bg-rt-red px-4 py-2 text-sm font-semibold text-white disabled:opacity-50';
        $panel = 'rounded-xl border border-rt-border bg-white p-4 dark:border-rt-dark-border dark:bg-rt-dark-surface';
        $statusLabels = ['unpaired' => 'Code ausgestellt', 'active' => 'Verbunden', 'revoked' => 'Widerrufen', 'queued' => 'Vorgemerkt', 'offered' => 'Angeboten / lokal unbestätigt', 'expired' => 'Abgelaufen / Ergebnis unbestätigt', 'cancelled' => 'Abgebrochen / laufender Prozess ggf. unbestätigt', 'succeeded' => 'Client meldet Erfolg', 'failed' => 'Client meldet Fehler', 'declined' => 'Lokal abgelehnt', 'unsupported' => 'Nicht unterstützt', 'requires_admin' => 'Erhöhte Rechte erforderlich'];
    @endphp
    <div class="space-y-4">
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-950 dark:bg-amber-950/20 dark:text-amber-100">
            <strong>{{ $commandsEnabled ? 'Aufträge an die RailTime-App sind freigegeben.' : 'Aufträge an die RailTime-App sind gesperrt.' }}</strong>
            @if(! $commandsEnabled)
                Freigeben kann ein Superadmin unter Einstellungen → Geräteverwaltung → Produktionsschutz („Aufträge an die RailTime-App“); ein Connector ist dafür nicht nötig.
            @endif
            Registrierung und Statusabgleich funktionieren unabhängig davon. Dies ist kein vollständiges MDM und keine automatische Microsoft-Installation. Der Administrator-Haupt-PC bleibt nur Verwaltungsstation.
        </div>
        @if($notice)<p role="status" class="rounded-xl border border-emerald-200 p-3 text-sm">{{ $notice }}</p>@endif
        <x-validation-errors title="" />

        @can('devices.enrollment.manage')
            <details class="{{ $panel }}" @if($pairingToken) open @endif>
                <summary class="cursor-pointer text-sm font-semibold">Mitarbeiter-Endgerät verbinden</summary>
                <form wire:submit="issuePairing" class="mt-4 space-y-3">
                    <x-operations.field id="desktop-client-device" label="Vorhandenes Windows-Gerät mit Mitarbeiterzuweisung" model="devicePublicId" type="select"><option value="">Gerät auswählen</option>@foreach($devices as $device)<option value="{{ $device->public_id }}">{{ $device->display_name }} · {{ $device->activeAssignment?->user?->name ?? 'Zuweisung prüfen' }}</option>@endforeach</x-operations.field>
                    <x-ui.forms.checkbox id="desktop-client-endpoint-confirmed" wire:model="endpointConfirmed" label="Ich bestätige ein Mitarbeiter-Endgerät. Dies ist nicht der Administrator-Haupt-PC oder eine reine Verwaltungsstation." />
                    <button type="submit" wire:loading.attr="disabled" class="{{ $button }}">Einmalcode erstellen</button>
                    <p class="text-xs text-rt-muted">Der Mitarbeiter installiert den freigegebenen RailTime-Client selbst und gibt den Code dort ein. Die vorhandene Gerätezuweisung bleibt maßgeblich; eine Microsoft-Anmeldung allein installiert keinen Client.</p>
                </form>
                @if($pairingToken)
                    <div class="mt-4 rounded-xl border border-amber-300 p-3" data-desktop-pairing>
                        <x-ui.forms.label for="desktop-client-pairing-token">Vertraulicher Einmalcode – gültig bis {{ $pairingExpiresAt }}</x-ui.forms.label><x-ui.forms.input id="desktop-client-pairing-token" :readonly="true" autocomplete="off" spellcheck="false" :value="$pairingToken" class="font-mono" aria-label="Vertraulicher Einmalcode" />
                        <p class="mt-2 text-xs">Nur einmal nutzbar, 15 Minuten gültig; nach Schließen nicht erneut abrufbar. Kein Kontopasswort.</p>
                        <button type="button" wire:click="dismissPairing" class="mt-2 text-sm underline">Code ausblenden</button>
                    </div>
                @endif
            </details>
        @endcan

        <details class="{{ $panel }}" data-desktop-release>
            <summary class="cursor-pointer text-sm font-semibold">RailTime-App-Installer · {{ $release ? 'Version '.$release['version'] : 'noch nicht freigegeben' }}{{ $releaseDraft ? ' · GitHub-Entwurf '.$releaseDraft['version'] : '' }}</summary>
            <div class="mt-3 space-y-3 text-sm">
                <p class="text-xs text-rt-muted">Mitarbeiter laden den freigegebenen Installer angemeldet unter „Meine Geräte“ herunter; das Outlook-Add-in verweist dorthin. Die Datei liegt im privaten Speicher, nicht öffentlich.</p>
                @if($release)
                    <p>Version {{ $release['version'] }} · {{ number_format($release['size'] / 1048576, 1, ',', '.') }} MB · hochgeladen {{ \Illuminate\Support\Carbon::parse($release['uploaded_at'])->format('d.m.Y H:i') }}</p>
                    <p class="break-all font-mono text-xs text-rt-muted">SHA-256 {{ $release['sha256'] }}</p>
                    <p class="text-xs text-rt-muted">{{ $release['signature'] !== '' ? 'Tauri-Update-Signatur geprüft.' : 'Manuell bereitgestellter Installer.' }} {{ $release['signed'] ? 'Enthält eine Windows-Signatur.' : 'Ohne Windows-Authenticode-Signatur.' }}</p>
                    <p class="font-semibold">{{ $release['automatic'] ? 'Automatische Updates für verbundene Firmen-PCs aktiv' : 'Installer als Download verfügbar' }}</p>
                @endif
                @if($canManageRelease)
                    @if($releaseDraft)
                        <div class="space-y-2 rounded-xl border border-rt-border p-3">
                            <h3 class="font-semibold">Signierter GitHub-Entwurf {{ $releaseDraft['version'] }}</h3>
                            <p class="break-all font-mono text-xs text-rt-muted">SHA-256 {{ $releaseDraft['sha256'] }}</p>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" wire:click="publishUpdate('{{ $releaseDraft['sha256'] }}', false)" wire:loading.attr="disabled" class="rounded-xl border border-rt-border px-4 py-2 font-semibold">Als Download freigeben</button>
                                <button type="button" wire:click="publishUpdate('{{ $releaseDraft['sha256'] }}', true)" wire:confirm="Diese Version automatisch auf verbundenen Firmen-PCs beim nächsten Leerlauf installieren?" wire:loading.attr="disabled" class="{{ $button }}">Automatische Installation freigeben</button>
                            </div>
                        </div>
                    @endif
                    @if($release && $release['automatic'])
                        <button type="button" wire:click="setAutomaticUpdates('{{ $release['sha256'] }}', false)" wire:loading.attr="disabled" class="rounded-xl border border-rt-border px-4 py-2 font-semibold">Automatische Updates pausieren</button>
                    @elseif($release && $release['signature'] !== '')
                        <button type="button" wire:click="setAutomaticUpdates('{{ $release['sha256'] }}', true)" wire:confirm="Automatische Installation dieser Version für verbundene Firmen-PCs aktivieren?" wire:loading.attr="disabled" class="rounded-xl border border-rt-border px-4 py-2 font-semibold">Automatische Updates aktivieren</button>
                    @endif
                    <form wire:submit="uploadRelease" class="grid gap-3 sm:grid-cols-3 sm:items-end">
                        <div>
                            <x-ui.forms.label for="desktop-release-file">Installer (.exe, NSIS)</x-ui.forms.label>
                            <input id="desktop-release-file" type="file" wire:model="releaseFile" accept=".exe" class="mt-1 block w-full text-sm" />
                        </div>
                        <x-operations.field id="desktop-release-version" label="Version" model="releaseVersion" maxlength="40" placeholder="0.2.0" />
                        <button type="submit" wire:loading.attr="disabled" wire:target="releaseFile,uploadRelease" class="{{ $button }}">Freigeben</button>
                    </form>
                    <p class="text-xs text-rt-muted">Ersetzt den bisherigen Installer. Nur Superadmins. Ohne Signatur zeigt Windows beim Start eine Warnung.</p>
                @endif
            </div>
        </details>

        <details class="{{ $panel }}" data-desktop-support-agent>
            <summary class="cursor-pointer text-sm font-semibold">Fernwartungs-Agent · {{ $supportAgent ? ($supportAgentAvailable ? 'freigegeben für '.$supportAgent['server'] : 'Datei fehlt im Speicher') : 'noch nicht freigegeben' }}</summary>
            <div class="mt-3 space-y-3 text-sm">
                <p class="text-xs text-rt-muted">Die Fernwartung läuft über das eigene MeshCentral, nicht über einen fremden Dienst. RailTime verteilt genau die hier freigegebene Datei an Firmen-PCs mit dem Recht „Fernwartung“. Die RailTime-App prüft Größe und Prüfsumme, fragt den Mitarbeiter und startet die Einrichtung über die Windows-Rückfrage.</p>
                @if($supportAgent)
                    <p>Server {{ $supportAgent['server'] }} · {{ number_format($supportAgent['size'] / 1048576, 1, ',', '.') }} MB{{ $supportAgent['uploaded_at'] !== '' ? ' · hochgeladen '.\Illuminate\Support\Carbon::parse($supportAgent['uploaded_at'])->format('d.m.Y H:i') : '' }}</p>
                    <p class="break-all font-mono text-xs text-rt-muted">SHA-256 {{ $supportAgent['sha256'] }}</p>
                    <p class="text-xs text-rt-muted">{{ $supportAgent['server_verified'] ? 'Die Serveradresse steht so in der Datei.' : 'In der Datei stand keine lesbare Serveradresse; die Herkunft wurde beim Hochladen bestätigt.' }}</p>
                @endif
                @if($canManageSupportAgent)
                    <form wire:submit="uploadSupportAgent" class="grid gap-3 sm:grid-cols-3 sm:items-end">
                        <div>
                            <x-ui.forms.label for="desktop-support-agent-file">Agent (.exe) aus MeshCentral</x-ui.forms.label>
                            <input id="desktop-support-agent-file" type="file" wire:model="supportAgentFile" accept=".exe" class="mt-1 block w-full text-sm" />
                        </div>
                        <x-operations.field id="desktop-support-agent-server" label="Adresse des eigenen MeshCentral" model="supportAgentServer" maxlength="253" placeholder="support.app.rail-time.de" />
                        <button type="submit" wire:loading.attr="disabled" wire:target="supportAgentFile,uploadSupportAgent" class="{{ $button }}">Freigeben</button>
                        <div class="sm:col-span-3">
                            <x-ui.forms.checkbox id="desktop-support-agent-confirmed" wire:model="supportAgentConfirmed" label="Nur falls in der Datei keine Adresse gefunden wird: Ich habe die Datei selbst im eigenen MeshCentral heruntergeladen." />
                        </div>
                    </form>
                    <p class="text-xs text-rt-muted">In MeshCentral: Gerätegruppe öffnen → „Agent hinzufügen“ → Windows (64 Bit) herunterladen. Nur Superadmins. Eine neue Datei ersetzt die bisherige; bereits eingerichtete PCs bleiben, wie sie sind.</p>
                    @if($supportAgent)
                        <button type="button" wire:click="withdrawSupportAgent" wire:confirm="Verteilung beenden? Die RailTime-App entfernt den Agenten auf den PCs, auf denen sie ihn eingerichtet hat." wire:loading.attr="disabled" class="rounded-xl border border-red-300 px-4 py-2 font-semibold text-red-700">Verteilung beenden</button>
                    @endif
                @endif
            </div>
        </details>

        <x-tables.table :columns="[['label'=>'Gerät','width'=>'35%'],['label'=>'Mitarbeiter','width'=>'30%'],['label'=>'Clientstatus','width'=>'35%']]" :items="$clients" :selected-items="$selected ? [$selected->id] : []" row-view="components.tables.rows.devices.desktop-client-row" empty="Noch keine Desktopclients verbunden. Die Geräte müssen zuerst im Inventar eindeutig einem aktiven Mitarbeiter zugewiesen sein." />
        @can('devices.manage')
            <details class="{{ $panel }}"><summary class="cursor-pointer font-semibold">Arbeitsplatzprofile & Eigentümerfreigaben</summary><div class="mt-3 space-y-2">@foreach($devices as $profileDevice)<div class="flex flex-wrap items-center justify-between gap-2"><span class="text-sm">{{ $profileDevice->display_name }}</span><livewire:devices.workplace-consent :device-id="$profileDevice->public_id" :key="'admin-workplace-'.$profileDevice->public_id" /></div>@endforeach</div></details>
        @endcan

        @if($selected)
            <section class="{{ $panel }} space-y-4" aria-label="Ausgewählter Desktopclient">
                <div><h2 class="font-semibold">{{ $selected->device?->display_name ?? 'Gerät entfernt' }} · {{ $selected->assignment?->user?->name }}</h2><p class="mt-1 text-xs text-rt-muted">{{ $statusLabels[$selected->status] ?? $selected->status }} · Letzter Clientkontakt: {{ $selected->last_seen_at?->format('d.m.Y H:i:s') ?? 'noch keiner' }} · Richtlinie {{ $selected->policy_revision }}</p></div>
                @if($setupBlocked)
                    <p role="status" class="rounded-lg border border-amber-200 p-3 text-sm">Arbeitsbereich gesperrt: Nicht alle für diese Clientbindung vorgemerkten Softwareaufträge haben eine Erfolgsrückmeldung. Auch abgelaufene oder abgelehnte Aufträge bleiben offen. IT muss diese prüfen; im Pilot ist eine bewusste Neuregistrierung nach Widerruf nötig, wenn kein tatsächlicher Erfolgsnachweis mehr möglich ist.</p>
                @endif
                @if(in_array($selected->status, ['active','unpaired'], true))
                    @can('devices.manage')
                        <form wire:submit="savePolicy" class="space-y-3">
                            <h3 class="text-sm font-semibold">Angeforderte Clientberechtigungen</h3>
                            <div class="grid gap-3 sm:grid-cols-2">
                                @foreach(['allow_camera'=>'Kamera', 'allow_location'=>'Standort', 'allow_notifications'=>'Benachrichtigungen', 'allow_software_install'=>'Softwareinstallation', 'kiosk_enabled'=>'RailTime-Kioskbrowser'] as $key=>$label)
                                    <x-ui.forms.checkbox :id="'desktop-client-policy-'.$key" wire:model="policy.{{ $key }}" :label="$label" />
                                @endforeach
                                @if($selected->device?->ownership === 'corporate')
                                    <x-ui.forms.checkbox id="desktop-client-policy-allow_office_trust" wire:model="policy.allow_office_trust" label="Office-Vertrauen für RailTime-Listen (wird automatisch eingerichtet)" />
                                @endif
                                @if($softwareReady && $selected->device?->ownership === 'corporate')
                                    <x-ui.forms.checkbox id="desktop-client-policy-auto_install" wire:model="policy.auto_install" label="Automatische Installation aus dem Programmverzeichnis" />
                                @endif
                                @if($selected->device?->ownership === 'corporate')
                                    <x-ui.forms.checkbox id="desktop-client-policy-allow_remote_support" wire:model="policy.allow_remote_support" label="Fernwartung (Agent des eigenen MeshCentral einrichten)" />
                                @endif
                            </div>
                            <p class="text-xs text-rt-muted">Dies erteilt keine Betriebssystemrechte. Einzelaufträge bestätigt der Mitarbeiter am Gerät und kann sie ablehnen. Mit „Automatische Installation“ entfällt diese Rückfrage auf Firmengeräten für Programme aus dem Verzeichnis; sie setzt „Softwareinstallation“ voraus. Kamera/Standort werden hier nicht aufgezeichnet; der Kioskbrowser ist regulär schließbar, kein Windows-Lockdown. Mit „Fernwartung“ richtet die App den freigegebenen Agenten des eigenen MeshCentral ein; der Mitarbeiter bestätigt das am PC, und jede einzelne Sitzung braucht seine Zustimmung.</p>
                            @if($selected->device?->ownership !== 'corporate')
                                <p class="text-xs text-rt-muted">Dieses Gerät wird als Privatgerät geführt. Office-Vertrauen, automatische Installation und Fernwartung gibt es nur für Firmengeräte; das Eigentum lässt sich unter Geräte am Gerät ändern.</p>
                            @endif
                            <button type="submit" wire:loading.attr="disabled" class="{{ $button }}">Richtlinie speichern</button>
                        </form>
                    @endcan
                    @if($selected->status === 'active')
                        @can('devices.commands.execute')
                            <div class="border-t border-rt-border pt-4">
                                <x-operations.field id="desktop-client-justification" label="Begründung für den nächsten Auftrag" model="justification" type="textarea" maxlength="1000" rows="2" placeholder="Mindestens 10 Zeichen; keine Geheimnisse oder personenbezogenen Problemdetails." />
                                <div class="mt-3 grid gap-4 lg:grid-cols-2">
                                    <form wire:submit="queueSoftware" class="space-y-3">
                                        <h3 class="text-sm font-semibold">Software über WinGet</h3>
                                        <x-operations.field id="desktop-client-package-id" label="Paket-ID" model="packageId" maxlength="128" placeholder="Hersteller.Paketname" />
                                        <x-operations.field id="desktop-client-package-version" label="Exakte freigegebene Version" model="packageVersion" maxlength="40" placeholder="Beispielsweise 1.2.3" />
                                        <p class="text-xs text-rt-muted">Nur Installation im Benutzerkontext, keine automatische Rechteerhöhung. Paket und Version müssen im freigegebenen WinGet-Katalog vorhanden sein; lokale Bestätigung erforderlich.</p>
                                        <button type="submit" wire:loading.attr="disabled" class="{{ $button }}">Installation vormerken</button>
                                    </form>
                                    @if($selected->device?->ownership === 'corporate')
                                        <div class="space-y-3">
                                            <h3 class="text-sm font-semibold">Office-Vertrauen</h3>
                                            @php
                                                $trustReport = is_array($selected->last_report['trust'] ?? null) ? $selected->last_report['trust'] : null;
                                                $trustInstalled = count((array) ($trustReport['certificates'] ?? []));
                                                $trustDeclined = count((array) ($trustReport['declined'] ?? []));
                                            @endphp
                                            <p class="text-xs text-rt-muted">Mit der Berechtigung „Office-Vertrauen“ richtet die RailTime-App auf dem Gerät von selbst den Ordner „RailTime\Listen“ als vertrauenswürdigen Excel-Speicherort ein und trägt die aktiven <a href="{{ route('devices.software') }}" class="underline">Zertifikate für signierte Listen</a> als vertrauenswürdigen Herausgeber ein. Bei einem selbst erstellten Zertifikat fragt Windows den Mitarbeiter einmal nach. Wird die Berechtigung entzogen, nimmt die App beides zurück; der Ordner und seine Dateien bleiben.</p>
                                            <p class="text-sm" role="status">
                                                @if($trustReport === null)
                                                    Noch keine Meldung vom Gerät.
                                                @else
                                                    Stand laut Gerät: Ordner {{ ($trustReport['folder'] ?? false) ? 'eingerichtet' : 'nicht eingerichtet' }} · {{ $trustInstalled }} {{ $trustInstalled === 1 ? 'Zertifikat' : 'Zertifikate' }} eingetragen{{ $trustDeclined > 0 ? ' · '.$trustDeclined.' am Gerät abgelehnt oder nicht annehmbar' : '' }}
                                                @endif
                                            </p>
                                        </div>
                                    @endif
                                    <form wire:submit="queueNotification" class="space-y-3">
                                        <h3 class="text-sm font-semibold">Clientmitteilung</h3>
                                        <x-operations.field id="desktop-client-notification-title" label="Titel" model="notificationTitle" maxlength="100" />
                                        <x-operations.field id="desktop-client-notification-body" label="Mitteilung" model="notificationBody" type="textarea" maxlength="500" rows="3" />
                                        <button type="submit" wire:loading.attr="disabled" class="{{ $button }}">Mitteilung vormerken</button>
                                    </form>
                                </div>
                            </div>
                        @endcan
                    @endif
                    @if($selected->status === 'active' && $selected->device?->ownership === 'corporate')
                        <div class="space-y-2 border-t border-rt-border pt-4" data-desktop-support-agent-state>
                            <h3 class="text-sm font-semibold">Fernwartung</h3>
                            <p class="text-xs text-rt-muted">
                                @if($agentReport === null)
                                    Noch keine Meldung vom Gerät. Die RailTime-App meldet den Stand ab Version 0.2.5.
                                @else
                                    Stand laut Gerät:
                                    {{ match($agentReport['state']) {
                                        'installed' => 'Agent eingerichtet'.($agentReport['running'] === false ? ', Dienst läuft nicht' : ($agentReport['running'] === true ? ', Dienst läuft' : '')).($agentReport['managed'] ? '' : ' (nicht durch die RailTime-App)'),
                                        'declined' => 'vom Mitarbeiter abgelehnt; die App fragt frühestens am nächsten Tag erneut',
                                        'failed' => 'Einrichtung fehlgeschlagen',
                                        default => 'kein Agent eingerichtet',
                                    } }}
                                @endif
                                · Verknüpfung mit MeshCentral: {{ $supportLink && filled($supportLink->external_device_id) ? 'vorhanden' : 'fehlt' }}
                            </p>
                            @can('devices.manage')
                                @if($agentReport && $agentReport['node_id'] && ! ($supportLink && filled($supportLink->external_device_id)))
                                    <button type="button" wire:click="linkSupportNode" wire:loading.attr="disabled" class="rounded-xl border border-rt-border px-4 py-2 text-sm font-semibold">Gemeldete Kennung verknüpfen</button>
                                    <p class="break-all font-mono text-xs text-rt-muted">{{ $agentReport['node_id'] }}</p>
                                @endif
                            @endcan
                        </div>
                    @endif
                    @can('devices.enrollment.manage')
                        <form wire:submit="revoke" class="space-y-2 border-t border-rt-border pt-4">
                            <x-ui.forms.checkbox id="desktop-client-revoke-confirmed" wire:model="revokeConfirmed" label="Clientzugang und offene Einladungen ausdrücklich widerrufen." />
                            <button type="submit" wire:loading.attr="disabled" class="min-h-11 rounded-xl border border-red-300 px-4 py-2 text-sm font-semibold text-red-700">Zugang widerrufen</button>
                        </form>
                    @endcan
                @endif
                <div class="border-t border-rt-border pt-4">
                    <h3 class="text-sm font-semibold">Letzte 20 Aufträge</h3>
                    <p class="mt-1 text-xs text-rt-muted">Erfolg bedeutet eine Client-Rückmeldung, keinen unabhängigen MDM-Nachweis. Nach Widerruf kann das Ergebnis eines bereits gestarteten lokalen Prozesses unbestätigt bleiben.</p>
                    <div class="mt-3 space-y-2">@forelse($jobs as $job)
                        @php
                            $jobResult = $job->result ?? [];
                            $jobExit = $jobResult['exit_code'] ?? null;
                        @endphp
                        <div class="flex flex-wrap items-start justify-between gap-2 rounded-lg bg-rt-surface-muted p-3 text-sm dark:bg-rt-dark-surface-muted"><div class="min-w-0">{{ match($job->type) { 'install_software' => 'Softwareinstallation', 'office_trust' => 'Office-Vertrauen', default => 'Mitteilung' } }}{{ $job->origin === 'assignment' ? ' · aus dem Programmverzeichnis' : '' }}<p class="text-xs text-rt-muted">{{ $job->public_id }} · {{ $job->created_at->format('d.m.Y H:i') }}</p>@if($jobExit !== null || filled($jobResult['message'] ?? null))<p class="break-words text-xs text-rt-muted">@if($jobExit !== null)Exit-Code {{ $jobExit }}@if($jobExit !== 0) ({{ sprintf('0x%08X', $jobExit & 0xFFFFFFFF) }})@endif @endif @if(filled($jobResult['message'] ?? null)){{ $jobExit !== null ? '· ' : '' }}{{ $jobResult['message'] }}@endif</p>@endif</div><span>{{ $statusLabels[$job->status] ?? $job->status }}</span></div>@empty<p class="text-sm text-rt-muted">Noch keine Aufträge.</p>@endforelse</div>
                </div>
            </section>
        @endif
    </div>
</x-ui.page>
