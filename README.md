# Übersetzer (LM Studio)

Eine Translate-Web-App: Text links eingeben, Übersetzung rechts sehen,
Wörter im Zieltext anklicken und Synonyme bzw. eine Wörterbuchdefinition anzeigen lassen.

Alle Übersetzungen, Erkennungen und Synonyme laufen über **LM Studio** (OpenAI-kompatibles
Chat-Completions-API). Es wird **kein** externes Übersetzungs-Backend (z. B. LibreTranslate)
nötig.

## Ablauf

1. Quelltext eingeben → Sprache wird automatisch erkannt („German (detected)“)
2. Übersetzung erscheint debounced (~600 ms nach dem Tippen) rechts
3. Klick auf ein Wort im Zieltext → Pop-up mit zwei Tabs:
   - **Alternatives** – 3–5 Synonyme / Alternativen, Klick ersetzt das Wort
   - **Dictionary** – kurze Definition in der Zielsprache
4. Undo/Redo, Feedback (Daumen hoch/runter, localStorage), Kopieren und Teilen
5. Abbruch der laufenden Übersetzung über den Abbrechen-Button im Zielfeld

## Reasoning-Schalter

Rechts oben im Kopfbereich sitzt ein Schalter „Reasoning“ (an = Default). Er wirkt auf alle
Anfragen an das Modell (Übersetzung **und** Synonyme) und wird in `localStorage`
(`translator.reasoning`) gespeichert.

**Wichtig:** Voll „aus“ ist **nicht** bei allen Modellen möglich — LM Studio lehnt `reasoning: "off"` 
für manche Modelle ab (nur Stufen `low`, `medium`,
`high`, `xhigh` sind erlaubt). Der Schalter „aus“ senkt daher die Reasoning-Stufe auf die
kleinste unterstützte Stufe (bei manchen Modellen `low`), was zu deutlich schnelleren Antworten führt.
Bei Schalter-Modellen (`off`/`on`) wird `off` gesendet.

## Abbruchfunktion

Während einer Übersetzung erscheint im Zielfeld ein **Abbrechen**-Button (stoppt die Anzeige „Wird übersetzt …“).
Beim Klick:

- wird die Frontend-Anfrage per `AbortController` abgebrochen,
- beendet der PHP-Proxy die laufende Anfrage an das Modell (Streaming + Prüfung des
  Client-Verbindungsabbruchs), sodass LM Studio die Generierung sofort stoppt.

Das Zielfeld zeigt danach neutral „Abgebrochen“ — kein Fehler, kein History-Eintrag.
Achtung: „Sofort stoppen“ ist best-effort — ist das Modell gerade mit der Verarbeitung
des Prompts beschäftigt, endet es erst nach dem Prompt (LM-Studio-Verhalten).

## Architektur

```
index.html        Gerüst (Tabs, Sprachleiste, Quell-/Ziel-Panels, Pop-up, Untermenü)
style.css         Screenshot-nahe Optik, Dark Mode (Default) + Light Mode (umschaltbar, localStorage)
app.js            Frontend-Logik (Debounce, Wort-Renderer, Pop-up, History, Feedback, Copy/Share)
api/config.php    ⭐ Zentrale Konfiguration: LM-Studio-Adresse, Modell, Timeouts voreingestellt
api/reasoning.php  Hilfsfunktion: Reasoning-Stufe für den Schalter ermitteln
api/translate.php  Übersetzung + Sprach-Erkennung via LM Studio
api/synonyms.php  Synonyme + Definition via LM Studio
api/languages.php Statische Sprachliste (liefert { languages: [...] })
api/lang.php      Die Sprachliste selbst (35 Sprachen)
```

Die App ist eine statische Seite + kleine PHP-Endpunkte (kein Build-Schritt, kein Framework).
Die PHP-Endpunkte wirken als Proxy, damit die LM-Studio-Adresse serverseitig bleibt
(kein CORS, keine URL im Browser).

## Statt LM-Studio-Anbindung: hier andere Adressen eintragen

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

## Anforderungen

- PHP 8.1+ mit `curl`-Erweiterung (z. B. MAMP)
- Apache/HTTP-Server mit DocumentRoot
- z. B. LM Studio im Hintergrund mit einem geladenen Modell

## Hinweise

- Die Übersetzungsqualität hängt am gewählten Modell — für Qualitäts-/Geschwindigkeits-Trade-offs
  das Modell in `api/config.php` ändern.
- `api/languages.php` liefert eine statische Liste. Neue Sprachen → `api/lang.php` erweitern.
- Fehler (z. B. LM Studio nicht erreichbar) werden als `{ "error": "..." }` mit HTTP 502
  zurückgegeben; das Frontend zeigt die Meldung im Zielfeld an.
