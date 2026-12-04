<?php
/**
 * Gemeinsame Helfer für die Anbindung lokaler LLM-Server.
 *
 * Unterstützt werden zwei "Arten" (config: kind):
 *   - lmstudio: native REST-API (/api/v1/models, load/unload)
 *               + OpenAI-kompatibles /v1/chat/completions
 *   - ollama:   native API (/api/tags, /api/ps, /api/chat)
 *
 * Der Client schickt nur Provider-ID und Modell-ID. Basis-URLs kommen
 * ausschließlich aus der Konfiguration (kein SSRF über Client-Daten).
 */
declare(strict_types=1);

function app_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $cfg = require __DIR__ . '/config.php';
    if (!is_array($cfg)) {
        $cfg = [];
    }
    // Lokale, nicht versionierte Überschreibungen (z. B. andere Adresse).
    $local = __DIR__ . '/config.local.php';
    if (is_file($local)) {
        $override = require $local;
        if (is_array($override)) {
            $cfg = array_replace_recursive($cfg, $override);
        }
    }
    return $cfg;
}

/** @return array<string, array{id:string,label:string,kind:string,base:string,default_model:string}> */
function providers(): array
{
    $cfg = app_config();
    $list = [];
    foreach (($cfg['providers'] ?? []) as $id => $p) {
        if (!is_array($p) || empty($p['base']) || !is_string($p['base'])) {
            continue;
        }
        $base = rtrim((string)$p['base'], '/');
        // Optional mit /v1 am Ende angeben (übliche Schreibweise bei LM Studio).
        // Intern werden die API-Pfade selbst angehängt, daher hier entfernen.
        if (preg_match('~/v1$~i', $base)) {
            $base = rtrim(substr($base, 0, -3), '/');
        }
        $list[(string)$id] = [
            'id' => (string)$id,
            'label' => (string)($p['label'] ?? $id),
            'kind' => (string)($p['kind'] ?? 'lmstudio'),
            'base' => $base,
            'default_model' => (string)($p['default_model'] ?? ''),
        ];
    }
    return $list;
}

function provider_by_id(string $id): ?array
{
    $all = providers();
    return $all[$id] ?? null;
}

/** @return array{provider:string, model:string} */
function default_selection(): array
{
    $cfg = app_config();
    $all = providers();
    $id = (string)($cfg['default_provider'] ?? '');
    if (!isset($all[$id])) {
        $id = (string)(array_key_first($all) ?? '');
    }
    return [
        'provider' => $id,
        'model' => $id !== '' ? ($all[$id]['default_model'] ?? '') : '',
    ];
}

/**
 * Provider + Modell aus dem Request-Body lesen und gegen die Konfiguration
 * prüfen. Unbekannte Provider fallen auf den Standard-Provider zurück.
 *
 * @return array{provider:string, model:string, conf:?array}
 */
function selection_from_body(array $body): array
{
    $def = default_selection();

    $pid = isset($body['provider']) && is_string($body['provider']) ? $body['provider'] : $def['provider'];
    $conf = provider_by_id($pid);
    if ($conf === null) {
        $pid = $def['provider'];
        $conf = provider_by_id($pid);
    }

    $model = isset($body['model']) && is_string($body['model']) ? trim($body['model']) : '';
    if ($model === '' || mb_strlen($model) > 200) {
        $model = $def['model'];
    }
    if ($model === '' && $conf !== null) {
        $model = $conf['default_model'];
    }

    return ['provider' => $pid, 'model' => $model, 'conf' => $conf];
}

/** Fehlertext aus einer JSON-Antwort ziehen (OpenAI, Ollama, LM Studio). */
function extract_error(string $raw): ?string
{
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }
    if (isset($data['error']) && is_string($data['error']) && $data['error'] !== '') {
        return $data['error'];
    }
    if (isset($data['error']['message']) && is_string($data['error']['message'])) {
        return $data['error']['message'];
    }
    foreach (['message', 'detail'] as $key) {
        if (isset($data[$key]) && is_string($data[$key]) && $data[$key] !== '') {
            return $data[$key];
        }
    }
    return null;
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function http_get_json(string $url, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeout)),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $err !== '' ? $err : 'not reachable'];
    }
    $data = json_decode((string)$raw, true);
    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => extract_error((string)$raw) ?? ('HTTP ' . $status)];
    }
    if (!is_array($data)) {
        return ['ok' => false, 'status' => $status, 'data' => null, 'error' => 'invalid JSON response'];
    }
    return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function http_post_json(string $url, array $payload, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => min(5, max(1, $timeout)),
        CURLOPT_TIMEOUT => $timeout,
    ]);
    $raw = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => $err !== '' ? $err : 'not reachable'];
    }
    $data = json_decode((string)$raw, true);
    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'data' => $data, 'error' => extract_error((string)$raw) ?? ('HTTP ' . $status)];
    }
    return ['ok' => true, 'status' => $status, 'data' => $data, 'error' => null];
}

/**
 * Modellliste eines Providers, normalisiert.
 *
 * @return array{models:array<int,array{id:string,label:string,type:string,loaded:bool,size:?int,params:?string}>, error:?string}
 */
function list_models(array $provider, int $timeout): array
{
    if ($provider['kind'] === 'ollama') {
        $tags = http_get_json($provider['base'] . '/api/tags', $timeout);
        if (!$tags['ok']) {
            return ['models' => [], 'error' => $tags['error']];
        }

        $loaded = [];
        $ps = http_get_json($provider['base'] . '/api/ps', $timeout);
        if ($ps['ok'] && isset($ps['data']['models']) && is_array($ps['data']['models'])) {
            foreach ($ps['data']['models'] as $m) {
                if (isset($m['name']) && is_string($m['name'])) {
                    $loaded[$m['name']] = true;
                }
            }
        }

        $models = [];
        foreach (($tags['data']['models'] ?? []) as $m) {
            if (!is_array($m) || !isset($m['name']) || !is_string($m['name']) || $m['name'] === '') {
                continue;
            }
            $id = $m['name'];
            // Ollama liefert keinen Typ in /api/tags – Embedding-Modelle am Namen erkennen.
            $type = preg_match('/(embed|bge|minilm|gte-|\/e5|e5-)/i', $id) ? 'embedding' : 'llm';
            $models[] = [
                'id' => $id,
                'label' => $id,
                'type' => $type,
                'loaded' => isset($loaded[$id]),
                'size' => isset($m['size']) ? (int)$m['size'] : null,
                'params' => isset($m['details']['parameter_size']) ? (string)$m['details']['parameter_size'] : null,
            ];
        }
        return ['models' => $models, 'error' => null];
    }

    // LM Studio: v1-API (0.4+), sonst v0-Fallback für ältere Versionen.
    $res = http_get_json($provider['base'] . '/api/v1/models', $timeout);
    if ($res['ok']) {
        $models = [];
        foreach (($res['data']['models'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $id = (string)($m['key'] ?? $m['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $models[] = [
                'id' => $id,
                'label' => (string)($m['display_name'] ?? $id),
                'type' => (($m['type'] ?? 'llm') === 'llm') ? 'llm' : 'other',
                'loaded' => !empty($m['loaded_instances']),
                'size' => isset($m['size_bytes']) ? (int)$m['size_bytes'] : null,
                'params' => isset($m['params_string']) ? (string)$m['params_string'] : null,
            ];
        }
        return ['models' => $models, 'error' => null];
    }

    $res = http_get_json($provider['base'] . '/api/v0/models', $timeout);
    if (!$res['ok']) {
        return ['models' => [], 'error' => $res['error']];
    }
    $models = [];
    foreach (($res['data']['data'] ?? []) as $m) {
        if (!is_array($m) || !isset($m['id'])) {
            continue;
        }
        $models[] = [
            'id' => (string)$m['id'],
            'label' => (string)$m['id'],
            'type' => (($m['type'] ?? 'llm') === 'llm') ? 'llm' : 'other',
            'loaded' => (($m['state'] ?? '') === 'loaded'),
            'size' => null,
            'params' => null,
        ];
    }
    return ['models' => $models, 'error' => null];
}

/**
 * Chat-Anfrage streamend ausführen.
 *
 * Für LM Studio wird /v1/chat/completions (SSE) benutzt, für Ollama die native
 * /api/chat (NDJSON) – nur dort lässt sich Reasoning sauber per "think" schalten.
 * Bricht der Client ab (Abbrechen-Button), wird die Verbindung zum Modell
 * geschlossen, damit die Generierung stoppt.
 *
 * @param array{reasoning?:bool, temperature?:float, max_tokens?:int} $opts
 * @return array{content:string, aborted:bool, error:?string, status:int, raw:string}
 */
function chat_stream(array $provider, string $model, array $messages, array $opts, int $timeout): array
{
    $reasoning = !empty($opts['reasoning']);
    $temperature = isset($opts['temperature']) ? (float)$opts['temperature'] : 0.2;
    $maxTokens = isset($opts['max_tokens']) ? (int)$opts['max_tokens'] : 3000;
    $kind = $provider['kind'];

    if ($kind === 'ollama') {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => true,
            'options' => [
                'temperature' => $temperature,
                'num_predict' => $maxTokens,
            ],
        ];
        if (!$reasoning) {
            $payload['think'] = false;
        }
        $url = $provider['base'] . '/api/chat';
    } else {
        $payload = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
            'stream' => true,
        ];
        if (!$reasoning) {
            require_once __DIR__ . '/reasoning.php';
            $effort = resolveReasoningEffort($provider['base'] . '/v1', $model);
            if ($effort !== null) {
                $payload['reasoning_effort'] = $effort;
            }
        }
        $url = $provider['base'] . '/v1/chat/completions';
    }

    $content = '';
    $buffer = '';
    $rawAll = '';
    $aborted = false;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Accept: text/event-stream, application/x-ndjson, application/json',
        ],
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_WRITEFUNCTION => function ($ch, $data) use (&$content, &$buffer, &$rawAll, &$aborted, $kind) {
            if (connection_aborted()) {
                $aborted = true;
                return 0; // Verbindung zum Modell kappen
            }
            if (strlen($rawAll) < 4000) {
                $rawAll .= $data; // nur für Fehlermeldungen
            }
            $buffer .= $data;
            $lines = explode("\n", $buffer);
            $buffer = array_pop($lines); // unvollständige Zeile behalten
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                if ($kind === 'ollama') {
                    $obj = json_decode($line, true);
                    if (is_array($obj) && isset($obj['message']['content']) && is_string($obj['message']['content'])) {
                        $content .= $obj['message']['content'];
                    }
                    continue;
                }
                if ($line === 'data: [DONE]') {
                    continue;
                }
                if (strncmp($line, 'data: ', 6) === 0) {
                    $chunk = json_decode(substr($line, 6), true);
                    if (!is_array($chunk)) {
                        continue;
                    }
                    $delta = $chunk['choices'][0]['delta']['content'] ?? null;
                    if (is_string($delta) && $delta !== '') {
                        $content .= $delta;
                        continue;
                    }
                    // Fallback: nicht gestreamte Antwort
                    $msgContent = $chunk['choices'][0]['message']['content'] ?? null;
                    if (is_string($msgContent) && $msgContent !== '') {
                        $content .= $msgContent;
                    }
                }
            }
            return strlen($data);
        },
    ]);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    $err = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);

    return [
        'content' => $content,
        'aborted' => $aborted,
        'error' => (!$ok || $errno) ? ($err !== '' ? $err : 'request failed') : null,
        'status' => $status,
        'raw' => $rawAll,
    ];
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function load_model(array $provider, string $model, int $timeout): array
{
    if ($provider['kind'] === 'ollama') {
        return http_post_json($provider['base'] . '/api/generate', [
            'model' => $model,
            'keep_alive' => '10m',
            'stream' => false,
        ], $timeout);
    }
    return http_post_json($provider['base'] . '/api/v1/models/load', [
        'model' => $model,
    ], $timeout);
}

/** @return array{ok:bool,status:int,data:mixed,error:?string} */
function unload_model(array $provider, string $model, int $timeout): array
{
    if ($provider['kind'] === 'ollama') {
        return http_post_json($provider['base'] . '/api/generate', [
            'model' => $model,
            'keep_alive' => 0,
            'stream' => false,
        ], $timeout);
    }
    return http_post_json($provider['base'] . '/api/v1/models/unload', [
        'instance_id' => $model,
    ], $timeout);
}
