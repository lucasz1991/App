# MeshCentral: öffentliche Stufe für die Fernwartung

Stand 08.12.2026. **Vorbereitet, nicht ausgeführt.** Am Server wurde nur gelesen.
Diese Anleitung ersetzt keine Abnahme: Der Ablauf wurde noch auf keinem PC und
gegen keine öffentliche Adresse erprobt.

Ziel: Fernwartung ausschließlich über den selbst betriebenen MeshCentral-Server
auf dem eigenen Server. Kein TeamViewer, kein Intune, kein Cloud-Relay. Der
Windows-Agent kommt als freigegebene Datei mit fester Prüfsumme vom
RailTime-Server (`support_agent`, RailTime-App ab 0.2.5).

## Ausgangslage (gelesen am 08.12.2026)

- Container `railtime-meshcentral-pilot-meshcentral-1` läuft, MeshCentral 1.2.5,
  nur `127.0.0.1:8444`. Connector (9442) läuft nicht.
- Kein Benutzer angelegt. Der erste angelegte Benutzer wird Site-Administrator.
- `native/config.json`: `userAllowedIP = 127.0.0.1,::1`, `lockAgentDownload`,
  `newAccounts = false`, `aliasPort = 443`, kein `certUrl`, kein `trustedProxy`.
- Webzertifikat der eigenen CA gilt für `support.app.rail-time.de` und `localhost`.
- `support.app.rail-time.de` ist im DNS nicht vorhanden (NXDOMAIN).

Am Quelltext der laufenden Version nachgelesen:

- Agent-Datei enthält `MeshServer=wss://<Name>:<aliasPort>/agent.ashx` im Klartext.
- Windows-Agent kennt `-fullinstall` und `-fulluninstall`; er legt `NodeId` unter
  `HKLM\Software\Open Source\<Dienstname>` ab (Standard: `Mesh Agent`).
- Direktlink `https://<Name>/?viewmode=11&gotonode=<Kennung>`; die Kennung ist die
  64-stellige Schreibweise ohne `node//`, 96 Hex-Zeichen werden umgerechnet.
- `certUrl` wird je Domain gelesen (nicht unter `settings`).
- `userConsentFlags`, `passwordRequirements.force2factor`, `trustedProxy`,
  `userAllowedIP` sind vorhanden.

## Was nur der Betreiber tun kann

1. DNS bei United Domains: **A-Eintrag `support.app` → `82.165.55.230`**.
2. Kennwort und zweiten Faktor des ersten Administrators selbst setzen.
3. Entscheiden, von wo die Verwaltungsoberfläche erreichbar ist:
   feste Büro-Adresse (empfohlen, `userAllowedIP`) oder überall mit Pflicht-2FA.
4. Pilot-PC benennen (nicht der Admin-PC).

## Reihenfolge

Die Reihenfolge ist sicherheitsrelevant. Solange kein Benutzer existiert, darf es
keine öffentliche Route geben. Und: Sobald Apache weiterleitet, kommen alle
Anfragen von `127.0.0.1`. Ohne `trustedProxy` wäre die heutige Sperre
`userAllowedIP = 127.0.0.1` dann für jeden offen. Beides wird deshalb in einem
Schritt umgestellt.

### 1. Sicherung

Container sauber stoppen, `compose.json`, `bootstrap-manifest.json`,
`native/config.json`, `native/data`, `native/files`, `native/backups` privat
sichern (enthält Serveridentität; nie in Git oder Berichte). Container wieder starten.

### 2. Erster Administrator über SSH-Tunnel

```bash
ssh -L 8444:127.0.0.1:8444 root@82.165.55.230
```

Im Browser `https://localhost:8444` öffnen. Die Warnung zur unbekannten
Zertifizierungsstelle ist hier erwartbar (eigene CA); Aussteller prüfen
(`MeshCentralRoot-…`). Konto anlegen, danach sofort 2FA einrichten und
Wiederherstellungscodes sicher ablegen.

### 3. Subdomain in Plesk

Subdomain `support.app.rail-time.de` anlegen, Let's-Encrypt-Zertifikat ausstellen,
HTTP→HTTPS erzwingen. Erst wenn `https://support.app.rail-time.de` das richtige
Zertifikat liefert, weiter.

Öffentliches CA-Zertifikat für Apache lesbar ablegen (kein privater Schlüssel):

```bash
install -m 0644 /srv/railtime-meshcentral-pilot-20260906/native/data/root-cert-public.crt /etc/apache2/railtime-meshcentral-root.crt
```

„Zusätzliche Apache-Anweisungen für HTTPS“ der Subdomain:

```apache
SSLProxyEngine On
SSLProxyVerify require
SSLProxyCheckPeerName on
SSLProxyCheckPeerExpire on
SSLProxyCACertificateFile /etc/apache2/railtime-meshcentral-root.crt
ProxyRequests Off
ProxyPreserveHost On
ProxyTimeout 330
RequestHeader unset X-Forwarded-For early
RequestHeader set X-Forwarded-Proto "https"
RewriteEngine On
RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
RewriteCond %{HTTP:Upgrade} =websocket [NC]
RewriteRule ^/(.*)$ wss://localhost:8444/$1 [P,L]
RewriteCond %{REQUEST_URI} !^/\.well-known/acme-challenge/
RewriteRule ^/(.*)$ https://localhost:8444/$1 [P,L]
ProxyPassReverse / https://localhost:8444/
```

`ProxyTimeout` liegt über `agentPong` (300 s), sonst trennt Apache ruhende Agenten.
Diese Anweisungen erst speichern, wenn Schritt 4 vorbereitet ist; beides direkt
hintereinander aktivieren.

### 4. Native Konfiguration der öffentlichen Stufe

`native/config.json` (root, Eigentümer 1000:1000, Modus 0600) ersetzen durch:

```json
{
  "settings": {
    "cert": "support.app.rail-time.de",
    "port": 8444,
    "portBind": "127.0.0.1",
    "aliasPort": 443,
    "exactPorts": true,
    "WANonly": true,
    "tlsOffload": false,
    "redirPort": 0,
    "mpsPort": 0,
    "selfUpdate": false,
    "plugins": false,
    "webRTC": false,
    "agentPong": 300,
    "trustedProxy": "127.0.0.1,::1",
    "userAllowedIP": "FESTE-BUERO-ADRESSE",
    "lockAgentDownload": true
  },
  "domains": {
    "": {
      "title": "RailTime Fernwartung",
      "newAccounts": false,
      "certUrl": "https://127.0.0.1:443/",
      "userConsentFlags": {
        "desktopnotify": true,
        "terminalnotify": true,
        "filenotify": true,
        "desktopprompt": true,
        "terminalprompt": true,
        "fileprompt": true,
        "desktopprivacybar": true
      },
      "passwordRequirements": { "min": 12, "force2factor": true }
    }
  }
}
```

- `userAllowedIP`: feste öffentliche Adresse(n) des Büros eintragen. Gibt es keine
  feste Adresse, die Zeile entfernen; dann schützen Kennwort und Pflicht-2FA.
  Agenten sind davon nicht betroffen (dafür gäbe es `agentAllowedIP`).
- `certUrl`: MeshCentral liest das Let's-Encrypt-Zertifikat am lokalen Apache
  (SNI = `cert`) und nennt den Agenten dessen Prüfsumme. Nie die Hashprüfung
  der Agenten abschalten.
- `userConsentFlags`: Der Mitarbeiter wird bei Bildschirm, Terminal und Dateien
  gefragt und sieht während der Sitzung einen Hinweisbalken.
- **Kein** `agentCustomization.serviceName`/`fileName` setzen: Die RailTime-App
  erwartet den Dienst `Mesh Agent` und dessen Registrierungsschlüssel.

`bootstrap.py validate` meldet danach absichtlich „Native bootstrap configuration
changed“. Das ist das vorgesehene Signal für eine neue Stufe, kein Fehler, und
kein Grund, die Prüfung zu entfernen. Vor der Änderung einmal `validate` laufen
lassen (Quell- und Compose-Stand unverändert).

Container neu starten.

### 5. Prüfen

- Log des Containers: Zertifikat über `certUrl` geladen, keine Fehlermeldung.
- `https://support.app.rail-time.de` zeigt die Anmeldung mit gültigem Zertifikat.
- Von einer nicht erlaubten Adresse: keine Anmeldeseite (bei gesetztem `userAllowedIP`).
- Anmeldung verlangt den zweiten Faktor.
- `curl -sI https://support.app.rail-time.de/agent.ashx` antwortet (kein 502).

### 6. Gerätegruppe und Agent

In MeshCentral eine Gruppe „RailTime Firmen-PCs“ anlegen. „Agent hinzufügen“ →
Windows, 64 Bit, ausführbare Datei herunterladen. Diese Datei gilt für die ganze
Gruppe; sie ist keine einmalige Einladung und wird nur über RailTime verteilt.

### 7. RailTime

Jeder Punkt braucht die Freigabe des Betreibers.

1. Geräte → Desktopclients → „Fernwartung“: Datei hochladen, Adresse
   `support.app.rail-time.de` eintragen. RailTime lehnt eine Datei ab, die auf
   einen anderen Server zeigt.
2. Einstellungen → Geräteverwaltung: „Aufträge an die RailTime-App“ freigeben.
3. Am Pilot-PC (Firmengerät) das Recht „Fernwartung“ setzen.
4. Anbieter „MeshCentral“ aktivieren und als Adresse für den Fernzugriff
   `https://support.app.rail-time.de/?viewmode=11&gotonode={provider_device_id}`
   eintragen.
5. Sobald die App die Kennung meldet: „Gemeldete Kennung verknüpfen“ und in
   MeshCentral prüfen, dass der Eintrag zu diesem PC gehört.

### 8. Abnahme am Pilot-PC

Nachfrage der App, Windows-Rückfrage, Dienst läuft, PC erscheint in der Gruppe,
Sitzung nur nach Zustimmung in der RailTime-App **und** in MeshCentral,
Hinweisbalken sichtbar, Ende der Sitzung nachweisbar, Entfernen über „Verteilung
beenden“ bzw. entzogenes Recht. Abgelehnte Rückfrage → Zustand „abgelehnt“,
erneute Frage nach 24 Stunden.

## Bekannte Grenzen

- Wird der Zugang der RailTime-App widerrufen (Rückgabe, neue Zuweisung), kann
  die App den Agenten nicht mehr selbst entfernen. Dann den PC in MeshCentral
  aus der Gruppe löschen („Agent deinstallieren“) oder am PC entfernen.
- Der Connector (Port 9442) wird für die Fernwartung nicht gebraucht und bleibt
  aus. Seine Fähigkeitsliste weicht weiter vom Katalog ab (`contract_invalid`).
- Agent und Installer sind nicht mit einem gekauften Zertifikat signiert;
  Windows SmartScreen kann nachfragen.

## Rückweg

Apache-Anweisungen der Subdomain entfernen, gesicherte `native/config.json`
zurücklegen, Container neu starten. Keine Volumes löschen, kein `down -v`.
In RailTime „Verteilung beenden“; die App entfernt den selbst eingerichteten Agenten.
