<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>RailTime mit Outlook verbinden</title>
    <style nonce="{{ $nonce }}">
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; box-sizing: border-box; font: 16px/1.5 "Segoe UI", sans-serif; }
        main { width: min(100%, 420px); }
        h1 { font-size: 24px; line-height: 1.25; }
        a, button { display: inline-flex; align-items: center; min-height: 44px; padding: 0 16px; border: 0; border-radius: 8px; background: #e4002b; color: white; font: inherit; font-weight: 600; }
    </style>
</head>
<body>
    <main>
        @if ($download)
            <h1>RailTime für Windows installieren</h1>
            <p>Öffne nach dem Download das Windows-Setup. RailTime verbindet diesen PC anschließend mit deinem Outlook-Konto.</p>
            <form action="{{ route('desktop-app.outlook-download', ['pairing' => $download], absolute: false) }}" method="POST" data-railtime-download>
                @csrf
                <input type="hidden" name="grant" value="">
                <button type="submit">Windows-Setup herunterladen</button>
            </form>
            <script nonce="{{ $nonce }}">
                const form = document.querySelector('[data-railtime-download]');
                const grant = location.hash.slice(1);
                if (/^[A-Za-z0-9_-]{43}$/.test(grant)) {
                    form.elements.grant.value = grant;
                    history.replaceState(null, '', location.pathname);
                    form.requestSubmit();
                }
            </script>
        @elseif ($appLink)
            <h1>RailTime mit Outlook verbinden</h1>
            <p>Die Verbindung wird in der RailTime-App abgeschlossen. Falls dein Browser fragt, öffne RailTime.</p>
            <a data-railtime-open href="{{ $appLink }}">RailTime öffnen</a>
            <script nonce="{{ $nonce }}">window.location.assign(document.querySelector('[data-railtime-open]').href);</script>
        @else
            <h1>Die Outlook-Einrichtung ist abgelaufen</h1>
            <p>Starte die Einrichtung erneut in den RailTime-Einstellungen in deinem Outlook und verwende denselben Browser.</p>
        @endif
    </main>
</body>
</html>
