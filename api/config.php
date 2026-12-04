<?php
/**
 * Zentrale Konfiguration für den LM-Studio-Aufruf.
 *
 * HIER werden die Adresse des LM-Studio-Servers und das Modell eingetragen.
 * Diese Datei wird von api/translate.php und api/synonyms.php eingebunden.
 *
 * Beispiel-Adressen:
 *   'http://192.168.178.20:1234/v1'   (lokales Netzwerk – Standardwert)
 *   'http://localhost:1234/v1'        (LM Studio auf demselben Rechner)
 *   'http://192.168.1.10:1234/v1'     (anderer Rechner im LAN)
 *   'https://lm-studio.example.com:443/v1'
 *
 * Tipp: In der LM-Studio-App unter „Server“ die Adresse + den Modus prüfen.
 * Das Modell-Feld wird exakt so an die API übergeben, wie es dort angezeigt wird
 * (z. B. „thinkingmachines/inkling-2-mini“ – kopieren über die Modell-Seite).
 */
return [
    // Basis-URL des LM-Studio-Servers (OpenAI-kompatibles /v1/chat/completions)
    'lm_base' => 'http://192.168.178.20:1234/v1',

    // Modell-ID, die von LM Studio geladen sein muss
    'model' => 'thinkingmachines/inkling-2-mini',

    // Zeitlimit pro Anfrage in Sekunden (Übersetzung braucht mehr als Synonyme)
    'timeout_translate' => 120,
    'timeout_synonyms' => 90,
];
