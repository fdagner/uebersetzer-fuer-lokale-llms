<?php
/**
 * Zentrale Konfiguration.
 *
 * Hier werden die lokalen LLM-Server (Provider) eingetragen. Das aktive Modell
 * wird NICHT hier festgelegt, sondern im Frontend über das Modell-Dropdown
 * gewählt (die Auswahl landet in localStorage).
 *
 * Lokale Abweichungen (z. B. andere Adresse auf dem eigenen Rechner) gehören in
 * api/config.local.php – diese Datei ist per .gitignore ausgeschlossen und wird
 * über die Werte hier gelegt. Vorlage: api/config.local.php.example
 *
 * Beispiel-Adressen (mit oder ohne /v1 am Ende – beides wird akzeptiert):
 *   'http://127.0.0.1:1234'      LM Studio auf demselben Rechner
 *   'http://192.168.178.20:1234' LM Studio im lokalen Netzwerk
 *   'http://127.0.0.1:11434'     Ollama auf demselben Rechner
 *
 * 'kind' steuert, welche API angesprochen wird:
 *   'lmstudio' – native REST-API (Modellliste + Laden/Entladen) und
 *                OpenAI-kompatibles /v1/chat/completions
 *   'ollama'   – native Ollama-API (/api/tags, /api/ps, /api/chat)
 */
return [
    'providers' => [
        'lmstudio' => [
            'label' => 'LM Studio',
            'kind' => 'lmstudio',
            // Basis-URL; ein /v1 am Ende ist erlaubt und wird intern entfernt
            // (die API-Pfade werden selbst angehängt).
            'base' => 'http://192.168.178.20:1234/v1',
            // Wird nur benutzt, wenn im Frontend noch nichts gewählt wurde.
            'default_model' => 'thinkingmachines/inkling-2-mini',
        ],
        'ollama' => [
            'label' => 'Ollama',
            'kind' => 'ollama',
            'base' => 'http://127.0.0.1:11434',
            'default_model' => '',
        ],
    ],

    // Provider, der beim ersten Start vorausgewählt wird.
    'default_provider' => 'lmstudio',

    // Zeitlimits pro Anfrage in Sekunden.
    'timeout_translate' => 120,
    'timeout_synonyms' => 90,
    'timeout_models' => 8,      // Modellliste (soll schnell sein)
    'timeout_load' => 300,      // Modell laden kann bei großen Modellen dauern
];
