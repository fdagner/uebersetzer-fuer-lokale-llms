<?php
/**
 * Übersetzung über LM Studio (inkling).
 * POST { "text": "...", "source": "auto"|"de"|..., "target": "en" }
 * Gibt zurück: { "translatedText": "...", "detectedLanguage": "de"|null, "source": "de" }
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$config = require __DIR__ . '/config.php';
require_once __DIR__ . '/reasoning.php';
$LM_BASE = $config['lm_base'];
$MODEL = $config['model'];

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

$targetName = $nameByCode[$target];

if ($source === 'auto') {
    $systemPrompt = 'You are a translation assistant. Given a source text and a target language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: {"detected":"<ISO 639-1 code of the language the source text is written in>","translation":"<the translated text>"}. Preserve the original line breaks and punctuation. Do not add any commentary or notes.';
    $userPrompt = "Target language: $target ($targetName)\nText:\n$text";
} else {
    $sourceName = $nameByCode[$source];
    $systemPrompt = 'You are a translation assistant. Given a source text and a target language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: {"detected":"<ISO 639-1 code of the source language>","translation":"<the translated text>"}. The source language is given to you explicitly; do not re-detect it. Preserve the original line breaks and punctuation. Do not add any commentary or notes.';
    $userPrompt = "Source language: $source ($sourceName)\nTarget language: $target ($targetName)\nText:\n$text";
}

$payload = [
    'model' => $MODEL,
    'messages' => [
        ['role' => 'system', 'content' => $systemPrompt],
        ['role' => 'user', 'content' => $userPrompt],
    ],
    'max_tokens' => 3000,
    'temperature' => 0.2,
    // Streamen: so kann der Callback Verbindungsabbrüche des Clients prüfen
    // (connection_aborted) und die Generierung frühzeitig beenden.
    'stream' => true,
];

// Reasoning-Schalter: "off" => kleinste unterstützte Reasoning-Stufe
// (voll „aus“ ist beim geladenen Modell nicht möglich).
$reasoning = isset($body['reasoning']) && is_string($body['reasoning']) ? strtolower($body['reasoning']) : 'on';
if ($reasoning === 'off') {
    $effort = resolveReasoningEffort($LM_BASE, $MODEL);
    if ($effort !== null) {
        $payload['reasoning_effort'] = $effort;
    }
}

// Streaming-Antwort: Chunks werden im Write-Callback gesammelt. Wenn der Client
// die Verbindung verlässt (z. B. Abbrechen-Button im Frontend), wird der Transfer
// abgebrochen (return 0) – LM Studio erkennt die Unterbrechung und stoppt die
// Generierung.
$content = '';
$buffer = '';
$aborted = false;

$ch = curl_init($LM_BASE . '/chat/completions');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_TIMEOUT => $config['timeout_translate'],
    CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$content, &$buffer, &$aborted) {
        if (connection_aborted()) {
            $aborted = true;
            return 0; // Abbruch – LM Studio stoppt die Generierung
        }
        $buffer .= $data;
        $lines = explode("\n", $buffer);
        $buffer = array_pop($lines); // unvollständige Zeile für den nächsten Chunk vorbehalten
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || $line === 'data: [DONE]') {
                continue;
            }
            if (strncmp($line, 'data: ', 6) === 0) {
                $chunk = json_decode(substr($line, 6), true);
                if (is_array($chunk)) {
                    $delta = $chunk['choices'][0]['delta']['content'] ?? null;
                    if (is_string($delta) && $delta !== '') {
                        $content .= $delta;
                        continue;
                    }
                    // Fallback: nicht gestreamte Antwort mit message.content
                    $msgContent = $chunk['choices'][0]['message']['content'] ?? null;
                    if (is_string($msgContent) && $msgContent !== '') {
                        $content .= $msgContent;
                    }
                }
            }
        }
        return strlen($data);
    },
]);
$ok = curl_exec($ch);
$errno = curl_errno($ch);
$err = curl_error($ch);
curl_close($ch);

if ($aborted) {
    // Client hat die Anfrage abgebrochen – nichts zu senden, leise beenden.
    exit;
}

if (!$ok || $errno || $content === '') {
    fail(502, 'Language model unavailable' . ($err ? ": $err" : ''));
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
    if (preg_match('/"translation"\s*:\s*"((?:[^"\\]|\\.)*)"/', $content, $m)) {
        $translation = trim(stripslashes($m[1]));
    }
    if (preg_match('/"detected"\s*:\s*"([a-z]{2,3})"/', $content, $m)) {
        $detected = strtolower($m[1]);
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
