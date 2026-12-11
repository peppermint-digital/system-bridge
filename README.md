# System Bridge

`ai-brain-bridge` verbindet ein System mit AI Brain, `system-bridge` verbindet Systeme untereinander (System↔System).

Produkte per Klick miteinander verbinden. Ein Admin klickt in System A „Verbinden“, stimmt in System B zu („Zulassen“), fertig. Die Schlüssel tauschen nur die Server; niemand kopiert etwas, nichts steht in der `.env`.

Die Fachbegriffe bleiben deutsch: Tabellen `verbindungen`/`verbindungs_anfragen`, Routen `verbindungen.*` und `/api/verbindungen/*`, Gate `verbindungen.verwalten`, Middleware `verbindung:<weg>`, Fassade `Verbindungen`, Seite „Verbindungen“. Nur Paketname, Namespace (`Peppermint\SystemBridge`) und Config (`config/system-bridge.php`) heißen „System Bridge“.

Ein Repository, zwei Pakete: `peppermint/system-bridge` (Composer) und `@peppermint-digital/system-bridge` (npm). **Beide immer zusammen anheben.**

## So bindet ein Produkt das Paket ein

### 1. Installieren

```bash
composer require peppermint/system-bridge
npm install github:peppermint-digital/system-bridge#<tag>
php artisan migrate
```

Das legt `verbindungen` und `verbindungs_anfragen` an. `APP_URL` muss die echte `https`-Adresse sein: Sie ist die Adresse der Verbindung. Die Admin-Seite muss unter genau dieser Adresse laufen, sonst findet die Rückkehr ihre Sitzung nicht.

In der CSS-Datei (Tailwind 4 durchsucht `node_modules` nicht von selbst; Pfad anpassen):

```css
@source '../../node_modules/@peppermint-digital/system-bridge/dist';
```

### 2. Recht: das Gate

**Ohne dieses Gate gibt es keine einzige Route.** Es bekommt die Einheit, um die es geht, oder `null` für die ganze Installation.

```php
// Manager
Gate::define('verbindungen.verwalten', fn ($user, $einheit = null) => $user->can('manage verbindungen'));

// Shop headless: ein Kunden-Admin nur für seinen eigenen Shop
Gate::define('verbindungen.verwalten', fn ($user, ?Shop $shop = null) => $shop ? $user->can('update', $shop) : $user->istAdmin());

// SFP: Rollen hängen am Account, deshalb NICHT auf User typisieren
Gate::define('verbindungen.verwalten', fn ($wer, $einheit = null) => ($wer instanceof Account || $wer instanceof User) && $wer->hasRole('admin'));
```

### 3. Wege anmelden (`boot()` eines ServiceProviders)

```php
use Peppermint\SystemBridge\Facades\Verbindungen;

// Manager
Verbindungen::bietet('shop.bestellungen', 'Bestellungen annehmen', einheit: ExternalShopEinheit::class);
Verbindungen::nutzt('shop.bestandsmeldung', 'Bestand an den Shop melden', einheit: ExternalShopEinheit::class, signiert: true);
Verbindungen::nutzt('sfp.uebergabe', 'Anbieter ans SFP-Portal übergeben', einzig: true);

// Shop
Verbindungen::nutzt('shop.bestellungen', 'Bestellungen übergeben', einheit: ShopEinheit::class, einzig: true);
Verbindungen::bietet('shop.bestandsmeldung', 'Bestand melden', einheit: ShopEinheit::class, signiert: true);

// SFP
Verbindungen::bietet('sfp.uebergabe', 'Anbieter anlegen');
```

Name und `signiert` müssen auf beiden Seiten gleich sein, sonst passt der Weg nicht zusammen. `einzig` heißt: Bei mehreren Gegenstellen ist eine der Standard.

Eine Einheit ist eine kleine Klasse (`EinheitQuelle`): `typ()`, `bezeichnung()`, `alle()`, `finde()`, `kannAnlegen()`, `legeAn()`. Muster: `tests/Welt/LadenQuelle.php`. `alle()` liefert **alle**; wer was sieht, entscheidet das Gate.

### 4. Zwei Seitendateien

```tsx
// resources/js/pages/verbindungen/index.tsx
import { VerbindungenListe, type VerbindungenListeProps } from '@peppermint-digital/system-bridge';

export default function Verbindungen(props: VerbindungenListeProps) {
    return <AppLayout><VerbindungenListe {...props} /></AppLayout>;
}
```

```tsx
// resources/js/pages/verbindungen/zulassen.tsx
import { VerbindungZulassen, type VerbindungZulassenProps } from '@peppermint-digital/system-bridge';

export default function Zulassen(props: VerbindungZulassenProps) {
    return <AppLayout><VerbindungZulassen {...props} /></AppLayout>;
}
```

Menüpunkt auf `/verbindungen`.

### 5. Einstellungen, nur wenn nötig

`php artisan vendor:publish --tag=system-bridge-config`

| Schlüssel | Wofür |
|---|---|
| `produkt`, `name` | Wie sich das Produkt drüben vorstellt (sonst `app.name`) |
| `web_middleware` | Vorgabe `['web', 'auth']`; das **SFP** braucht zusätzlich `resolve-active-user` |
| `seiten` | Andere Namen der zwei Seitendateien |
| `bekannt` | Adressen, zu denen ein Klick genügt. Alle anderen muss der Admin abtippen |

Einzelne Adressen ergänzen, ohne die Liste zu ersetzen: `Verbindungen::kenntAdresse('Name', 'https://…')`.

### 6. Rufen und gerufen werden

```php
// Rufen: null heißt „nicht verbunden“
$v = Verbindungen::fuer('shop.bestellungen', $shop);
$antwort = $v?->client('shop.bestellungen')->post('/api/shop/orders', $daten);

// Gerufen werden. Drosselung davor, damit auch Fehlversuche zählen.
Route::middleware(['throttle:shop-api', 'verbindung:shop.bestellungen'])->group(…);

// Im Controller: von wem, für welche Einheit?
$shop = Verbindung::aus($request)->einheit()->modell;
```

Der Client bringt Adresse, Schlüssel bzw. Signatur und 10 s Zeitlimit mit und folgt keinen Weiterleitungen. Signierte Wege tragen `Webhook-Timestamp` und `Webhook-Signature: v1=…` wie bisher, dazu neu `Verbindung-Kennung`.

`fuer()` wirft `MehrdeutigeVerbindung`, wenn mehrere passen und keine Standard ist; `alle()` gibt alle zurück.

| Antwort | Bedeutet |
|---|---|
| 401 | Verbindung oder Unterschrift unbekannt |
| 403 | verbunden, aber dieser Weg ist nicht erlaubt |
| 503 | ruht (kopierte Datenbank) oder noch nicht bestätigt |

Ereignisse: `VerbindungHergestellt`, `VerbindungGetrennt` (z. B. zum Leeren von Zwischenspeichern). Befehl: `php artisan verbindungen:pruefen`.

## Was man wissen muss

- **Schalter bleiben getrennt.** Eine Verbindung ist kein Ein/Aus der Funktion (`verwaltung_enabled` bleibt).
- **Trennen fällt auf nichts zurück.** Danach gibt `fuer()` `null`.
- **Schlüssel erneuern** betrifft die Aufrufe, die *hier* ankommen. Für die andere Richtung klickt man drüben.
- **Datenbank auf Staging kopiert?** Dann weicht `APP_URL` ab, und jede Verbindung ruht.
- **`APP_KEY` gewechselt?** Die Seite zeigt „neu verbinden“.
- Im DevStack (`APP_ENV=local`) sind http, Ports und interne Adressen erlaubt, sonst nie.

## Entwickeln

```bash
composer test          # zwei echte Anwendungen im selben Test, HTTP läuft in den Kernel der anderen
composer gegenprobe    # baut jeden Riegel einzeln aus und verlangt, dass der Test rot wird
composer lint
npm test && npm run typecheck && npm run lint && npm run build
```
