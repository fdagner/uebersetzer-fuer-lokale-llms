<?php
/**
 * Übersetzung über LM Studio (inkling).
 * POST { "text": "...", "source": "auto"|"de"|..., "target": "en" }
 * Gibt zurück: { "translatedText": "...", "detectedLanguage": "de"|null, "source": "de" }
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/providers.php';
$config = app_config();
// PHP beendet Skripte sonst nach 30 s (max_execution_time) – auf Windows zählt
// dabei auch die Wartezeit auf das Modell. Limit an unser Timeout anpassen.
set_time_limit((int)($config['timeout_translate'] ?? 120) + 15);

function fail(int $code, string $message): void
{
    http_response_code($code);
    echo json_encode(['error' => $message]);
    exit;
}

$langs = require __DIR__ . '/lang.php';
$nameByCode = [];
$validCodes = [];
foreach ($langs as $l) {
    $nameByCode[$l['code']] = $l['name'];
    $validCodes[] = $l['code'];
}

$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    fail(400, 'Invalid JSON body');
}

$text = isset($body['text']) && is_string($body['text']) ? trim($body['text']) : '';
$source = isset($body['source']) && is_string($body['source']) ? $body['source'] : 'auto';
$target = isset($body['target']) && is_string($body['target']) ? $body['target'] : 'en';

if ($text === '') {
    fail(400, 'Text is required');
}
if (mb_strlen($text) > 20000) {
    fail(400, 'Text too long (max 20000 chars)');
}
if (!in_array($target, $validCodes, true)) {
    fail(400, 'Invalid target language');
}
if ($source !== 'auto' && !in_array($source, $validCodes, true)) {
    fail(400, 'Invalid source language');
}

$selection = selection_from_body($body);
$provider = $selection['conf'];
if ($provider === null) {
    fail(500, 'No provider configured');
}
if ($selection['model'] === '') {
    fail(400, 'No model selected');
}

$targetName = $nameByCode[$target];

if ($source === 'auto') {
    $systemPrompt = 'You are a translation assistant. Given a source text and a target language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: {"detected":"<ISO 639-1 code of the language the source text is written in>","translation":"<the translated text>"}. Preserve the original line breaks and punctuation. Do not add any commentary or notes.';
    $userPrompt = "Target language: $target ($targetName)\nText:\n$text";
} else {
    $sourceName = $nameByCode[$source];
    $systemPrompt = 'You are a translation assistant. Given a source text and a target language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: {"detected":"<ISO 639-1 code of the source language>","translation":"<the translated text>"}. The source language is given to you explicitly; do not re-detect it. Preserve the original line breaks and punctuation. Do not add any commentary or notes.';
    $userPrompt = "Source language: $source ($sourceName)\nTarget language: $target ($targetName)\nText:\n$text";
}

$messages = [
    ['role' => 'system', 'content' => $systemPrompt],
    ['role' => 'user', 'content' => $userPrompt],
];

// Reasoning-Schalter: "off" => Reasoning so weit wie möglich abschalten
// (LM Studio: kleinste Stufe, Ollama: think=false).
$reasoning = isset($body['reasoning']) && is_string($body['reasoning']) ? strtolower($body['reasoning']) : 'on';
$result = chat_stream($provider, $selection['model'], $messages, [
    'temperature' => 0.2,
    'max_tokens' => 3000,
    'reasoning' => $reasoning !== 'off',
], (int)$config['timeout_translate']);

if ($result['aborted']) {
    // Client hat die Anfrage abgebrochen – nichts zu senden, leise beenden.
    exit;
}

$content = $result['content'];
if ($result['error'] !== null || $content === '') {
    $detail = $result['error'];
    if ($detail === null && $result['raw'] !== '') {
        $detail = extract_error($result['raw']);
    }
    fail(502, 'Language model unavailable (' . $provider['label'] . ')' . ($detail ? ': ' . $detail : ''));
}

// Robuster JSON-Parsing (direkt, dann äußere Klammern, dann zeilenweise).
$parsed = json_decode($content, true);
if (!is_array($parsed)) {
    $start = strpos($content, '{');
    $end = strrpos($content, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $parsed = json_decode(substr($content, $start, $end - $start + 1), true);
    }
}

$detected = null;
$translation = '';

if (is_array($parsed)) {
    if (isset($parsed['translation']) && is_string($parsed['translation'])) {
        $translation = trim($parsed['translation']);
    }
    if (isset($parsed['detected']) && is_string($parsed['detected'])) {
        $detected = strtolower(trim($parsed['detected']));
    }
}

// Fallback: Zeilenweise aus dem Rohinhalt extrahieren.
if ($translation === '') {
    if (preg_match('/"translation"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/', $content, $m)) {
        $translation = trim(stripslashes($m[1]));
    }
    if (preg_match('/"detected"\s*:\s*"([a-z]{2,3})"/', $content, $m)) {
        $detected = strtolower($m[1]);
    }
}

// Manche Übersetzungsmodelle (z. B. TranslateGemma) antworten je nach Eingabe
// nur mit dem übersetzten Text statt mit JSON. Diesen dann direkt übernehmen,
// sofern er nicht wie ein (kaputtes) JSON-Objekt aussieht.
if ($translation === '') {
    $plain = trim($content);
    $plain = preg_replace('/^```[a-zA-Z0-9_-]*\s*|\s*```$/', '', $plain) ?? $plain;
    $plain = trim($plain, " \t\n\r\"'");
    if ($plain !== '' && !preg_match('/^\s*[{\[]/', $plain)) {
        $translation = $plain;
    }
}

if ($translation === '') {
    fail(502, 'Translation failed – model returned unreadable output');
}

// Erkennung nur akzeptieren, wenn sie plausibel ist.
if (!is_string($detected) || !preg_match('/^[a-z]{2,3}$/', $detected)) {
    $detected = $source === 'auto' ? null : $source;
}
if ($source !== 'auto') {
    $detected = $source;
}

echo json_encode([
    'translatedText' => $translation,
    'detectedLanguage' => $detected,
    'source' => $source === 'auto' ? ($detected ?? 'auto') : $source,
]);
