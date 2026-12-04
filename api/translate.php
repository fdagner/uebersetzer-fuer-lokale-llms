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
if (mb_strlen($text) > 5000) {
    fail(400, 'Text too long (max 5000 chars)');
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

$ch = curl_init($LM_BASE . '/chat/completions');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => $config['timeout_translate'],
]);
$raw = curl_exec($ch);
$errno = curl_errno($ch);
$err = curl_error($ch);
curl_close($ch);

if ($errno || $raw === false) {
    fail(502, 'Language model unavailable' . ($err ? ": $err" : ''));
}

$response = json_decode($raw, true);
$content = is_array($response) && isset($response['choices'][0]['message']['content'])
    ? $response['choices'][0]['message']['content']
    : '';

if (!is_string($content) || trim($content) === '') {
    fail(502, 'Empty response from language model');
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
