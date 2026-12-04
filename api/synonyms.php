<?php
/**
 * Proxy to LM Studio (chat completions) for synonyms + dictionary definition.
 * POST { "word": "suggestions", "lang": "en" }
 * Returns { "alternatives": ["..."], "dictionary": "..." }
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

$body = json_decode(file_get_contents('php://input') ?: '', true);
if (!is_array($body)) {
    fail(400, 'Invalid JSON body');
}

$word = isset($body['word']) && is_string($body['word']) ? trim($body['word']) : '';
$lang = isset($body['lang']) && is_string($body['lang']) ? $body['lang'] : 'en';

if ($word === '') {
    fail(400, 'Word is required');
}
if (mb_strlen($word) > 60) {
    fail(400, 'Word too long');
}
if (!preg_match('/^[a-z]{2,3}$/', $lang)) {
    fail(400, 'Invalid language');
}

$systemPrompt = 'You are a linguistic assistant. Given a single word and its language, return ONLY a JSON object with no markdown, no explanation, no code fences, in exactly this shape: ' .
    '{"alternatives":["syn1","syn2","syn3","syn4","syn5"],"dictionary":"one concise definition of the word in that language"}. ' .
    'Provide 3 to 5 genuine synonyms or close alternative words (not the word itself, not spelling variants), each on its own entry. ' .
    'The dictionary entry must be a single short sentence (max 25 words), written in the language of the word, with no quotation marks.';

$userPrompt = 'Word: "' . $word . '"\nLanguage: ' . $lang . '\nReturn only the JSON object.';

$payload = [
    'model' => $MODEL,
    'messages' => [
        ['role' => 'system', 'content' => $systemPrompt],
        ['role' => 'user', 'content' => $userPrompt],
    ],
    'max_tokens' => 1200,
    'temperature' => 0.3,
    // Streamen: Verbindungsabbrüche des Clients prüfen (s. translate.php)
    'stream' => true,
];

// Reasoning-Schalter: "off" => kleinste unterstützte Reasoning-Stufe
$reasoning = isset($body['reasoning']) && is_string($body['reasoning']) ? strtolower($body['reasoning']) : 'on';
if ($reasoning === 'off') {
    $effort = resolveReasoningEffort($LM_BASE, $MODEL);
    if ($effort !== null) {
        $payload['reasoning_effort'] = $effort;
    }
}

// Streaming-Antwort – siehe translate.php
$content = '';
$buffer = '';
$aborted = false;

$ch = curl_init($LM_BASE . '/chat/completions');
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    CURLOPT_POSTFIELDS => json_encode($payload),
    CURLOPT_RETURNTRANSFER => false,
    CURLOPT_TIMEOUT => $config['timeout_synonyms'],
    CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$content, &$buffer, &$aborted) {
        if (connection_aborted()) {
            $aborted = true;
            return 0; // Abbruch – LM Studio stoppt die Generierung
        }
        $buffer .= $data;
        $lines = explode("\n", $buffer);
        $buffer = array_pop($lines);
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

// Try direct parse first, then extract the outermost JSON object.
$parsed = json_decode($content, true);
if (!is_array($parsed)) {
    $start = strpos($content, '{');
    $end = strrpos($content, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $parsed = json_decode(substr($content, $start, $end - $start + 1), true);
    }
}

$alternatives = [];
$dictionary = '';

if (is_array($parsed)) {
    if (isset($parsed['alternatives']) && is_array($parsed['alternatives'])) {
        foreach ($parsed['alternatives'] as $alt) {
            if (is_string($alt)) {
                $alt = trim($alt);
                if ($alt !== '' && mb_strtolower($alt) !== mb_strtolower($word)) {
                    $alternatives[] = $alt;
                }
            }
        }
    }
    if (isset($parsed['dictionary']) && is_string($parsed['dictionary'])) {
        $dictionary = trim($parsed['dictionary']);
    }
}

// Fallback: line-based extraction if parsing failed entirely.
if ($alternatives === [] && $dictionary === '') {
    $lines = preg_split('/\r\n|\r|\n/', $content);
    foreach ($lines as $line) {
        $line = trim($line);
        $line = preg_replace('/^["\'\s\-\*]+|["\'\s\-\*]+$/', '', $line);
        if ($line === '') {
            continue;
        }
        if (preg_match('/^dictionary\s*[:：]\s*(.+)$/i', $line, $m)) {
            $dictionary = trim($m[1], " \"'.");
            continue;
        }
        if (preg_match('/^alternatives\s*[:：]\s*(.+)$/i', $line, $m)) {
            $parts = preg_split('/[,;]/', $m[1]);
            foreach ($parts as $p) {
                $p = trim($p, " \"'[]");
                if ($p !== '' && mb_strtolower($p) !== mb_strtolower($word)) {
                    $alternatives[] = $p;
                }
            }
            continue;
        }
        if (preg_match('/^["\']?([a-zA-ZäöüÄÖÜß][a-zA-ZäöüÄÖÜß\-]{1,40})["\']?$/u', $line)) {
            $alternatives[] = $line;
        }
    }
}

$alternatives = array_values(array_unique(array_slice($alternatives, 0, 5)));

echo json_encode([
    'alternatives' => $alternatives,
    'dictionary' => $dictionary,
]);
