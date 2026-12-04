# Übersetzer (LM Studio)

Eine Google-Translate-ähnliche Web-App: Text links eingeben, Übersetzung rechts sehen,
Wörter im Zieltext anklicken und Synonyme bzw. eine Wörterbuchdefinition anzeigen lassen.

Alle Übersetzungen, Erkennungen und Synonyme laufen über **LM Studio** (OpenAI-kompatibles
Chat-Completions-API). Es wird **kein** externes Übersetzungs-Backend (z. B. LibreTranslate)
nötig.

## Screenshot-Ablauf

1. Quelltext eingeben → Sprache wird automatisch erkannt („German (detected)“)
2. Übersetzung erscheint debounced (~600 ms nach dem Tippen) rechts
3. Klick auf ein Wort im Zieltext → Pop-up mit zwei Tabs:
   - **Alternatives** – 3–5 Synonyme / Alternativen, Klick ersetzt das Wort
   - **Dictionary** – kurze Definition in der Zielsprache
4. Undo/Redo, Feedback (Daumen hoch/runter, localStorage), Kopieren und Teilen

## Architektur

```
index.html        Gerüst (Tabs, Sprachleiste, Quell-/Ziel-Panels, Pop-up, Untermenü)
style.css         Screenshot-nahe Optik, Dark Mode (Default) + Light Mode (umschaltbar, localStorage)
app.js            Frontend-Logik (Debounce, Wort-Renderer, Pop-up, History, Feedback, Copy/Share)
api/config.php    ⭐ Zentrale Konfiguration: LM-Studio-Adresse, Modell, Timeouts
api/translate.php  Übersetzung + Sprach-Erkennung via LM Studio
api/synonyms.php  Synonyme + Definition via LM Studio
api/languages.php Statische Sprachliste (liefert { languages: [...] })
api/lang.php      Die Sprachliste selbst (35 Sprachen)
```

Die App ist eine statische Seite + kleine PHP-Endpunkte (kein Build-Schritt, kein Framework).
Die PHP-Endpunkte wirken als Proxy, damit die LM-Studio-Adresse serverseitig bleibt
(kein CORS, keine URL im Browser).

## LM-Studio-Anbindung — hier andere Adressen eintragen

**Die einzige Stelle, die du anpassen musst, ist: `api/config.php`**

```php
return [
    // Basis-URL des LM-Studio-Servers (OpenAI-kompatibles /v1/chat/completions)
    'lm_base' => 'http://192.168.178.20:1234/v1',

    // Modell-ID, die von LM Studio geladen sein muss
    'model' => 'thinkingmachines/inkling-2-mini',

    'timeout_translate' => 120,
    'timeout_synonyms' => 90,
];
```

### Was einzutragen ist

- **`lm_base`** — die Basis-URL des LM-Studio-Servers. Der Pfad `/v1/chat/completions` wird
  intern angehängt. Beispiele:
  - `http://192.168.178.20:1234/v1` — lokales Netzwerk (Standardwert)
  - `http://localhost:1234/v1` — LM Studio auf demselben Rechner
  - `http://192.168.1.10:1234/v1` — anderer Rechner im LAN
  - `https://lm-studio.example.com/v1` — öffentliches/internes HTTPS-Ziel (TLS nötig)

- **`model`** — die Modell-ID, wie sie LM Studio in der Modell-Liste anzeigt
  (z. B. `thinkingmachines/inkling-2-mini`). Diese exakte Zeichenkette wird als
  `"model"`-Feld in den Chat-Completions-Request geschrieben.

- **`timeout_translate` / `timeout_synonyms`** — Zeitlimit pro Anfrage in Sekunden.
  Übersetzungen sind länger (Reasoning-Modelle); Synonyme können kürzer bleiben.

  Die Standardwerte 120/90 s sind bewusst großzügig für Reasoning-Modelle, 
  die vor der Antwort lange 'nachdenken' können.
  Für Modelle **ohne Reasoning** (oder mit deaktiviertem Reasoning) sind sie
  überdimensioniert — dort kann man sie deutlich kürzer setzen (z. B. 30–60 s),
  damit Fehler (z. B. nicht erreichbare Adresse) schneller sichtbar werden.

Danach einfach den Browser neu laden — die Datei wird bei jedem Request neu eingelesen.

### Wie der Aufruf im Code abläuft

**`api/translate.php`** (POST `{ "text": "...", "source": "auto"|"de"|..., "target": "en" }`):
1. `$config = require __DIR__ . '/config.php';` — liest die Adresse aus `config.php`
2. Baut System-/User-Prompt (Auto-Erkennung oder explizite Quelle) und Payload
   (`max_tokens: 3000`, `temperature: 0.2`)
3. `curl_init($LM_BASE . '/chat/completions')` — POST mit `Content-Type: application/json`
4. Parst die Antwort robust (direkter JSON-Decode → Extraktion der äußeren Klammern →
   zeilenweiser Fallback) und gibt `{ "translatedText": "...", "detectedLanguage": "de", "source": "de" }` zurück

**`api/synonyms.php`** (POST `{ "word": "...", "lang": "en" }`):
1. Gleiche Config-Einbindung
2. Prompt fragt nach striktem JSON `{"alternatives":[...],"dictionary":"..."}`
   (`max_tokens: 1200`, `temperature: 0.3`)
3. `curl_init($LM_BASE . '/chat/completions')` — gleiche Methode
4. Gibt `{ "alternatives": ["..."], "dictionary": "..." }` zurück
   (das Wort selbst wird gefiltert, max. 5 Alternativen)

> Hinweis: LM Studio akzeptiert hier **kein** `response_format: {"type":"json_object"}`
> — stattdessen wird das JSON-Format rein über den Prompt erzwungen.

## Anforderungen

- PHP 8.1+ mit `curl`-Erweiterung (z. B. MAMP: `/Applications/MAMP/bin/php/php8.3.9/bin/php`)
- Apache/HTTP-Server mit DocumentRoot auf `Sites/` (oder beliebigem Pfad, siehe unten)
- LM Studio im Hintergrund mit `thinkingmachines/inkling-2-mini` (oder einem anderen Modell) geladen

## Lokal starten (MAMP)

```bash
# Apache serviert die Seite unter http://localhost/translator/
# LM Studio muss unter der Adresse aus api/config.php erreichbar sein
```

## API-Endpunkte (intern)

| Endpunkt               | Methode | Eingabe                                   | Ausgabe                                       |
|------------------------|---------|-------------------------------------------|-----------------------------------------------|
| `api/languages.php`    | GET     | –                                         | `{ "languages": [{ code, name, targets }] }`  |
| `api/translate.php`    | POST    | `{ text, source, target }`                | `{ translatedText, detectedLanguage, source }`|
| `api/synonyms.php`     | POST    | `{ word, lang }`                          | `{ alternatives: [...], dictionary: "..." }`  |

## Hinweise

- Die Übersetzungsqualität hängt am gewählten Modell — für Qualitäts-/Geschwindigkeits-Trade-offs
  das Modell in `api/config.php` ändern.
- `api/languages.php` liefert eine statische Liste. Neue Sprachen → `api/lang.php` erweitern.
- Fehler (z. B. LM Studio nicht erreichbar) werden als `{ "error": "..." }` mit HTTP 502
  zurückgegeben; das Frontend zeigt die Meldung im Zielfeld an.
