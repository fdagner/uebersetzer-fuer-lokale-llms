<?php
/**
 * Hilfsfunktion: wie lässt sich „Reasoning abschalten“ beim geladenen Modell
 * am besten umsetzen?
 *
 * Jedes Modell unterstützt unterschiedliche Reasoning-Stufen (z. B.
 * "low"/"medium"/"high"/"xhigh" oder nur "off"/"on"). Schauen wir uns die
 * Capabilities über die native LM-Studio-API an und wählen die kleinste
 * unterstützte Stufe (bei Schalter-Modellen "off").
 *
 * Liefert den Wert, der als "reasoning_effort" im Chat-Completions-Request
 * gesetzt wird, oder null, wenn keine Einstellung nötig ist.
 */

/**
 * Ermittelt die Reasoning-Stufe für „aus“-Zustand.
 *
 * @param string $lmBase Basis-URL des LM-Servers (…/v1)
 * @param string $model  Modell-ID, wie sie in config.php eingetragen ist
 */
function resolveReasoningEffort(string $lmBase, string $model): ?string
{
    $root = rtrim($lmBase, '/');
    $root = preg_replace('#/v1$#', '', $root);
    $url = $root . '/api/v1/models';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
    ]);
    $raw = curl_exec($ch);
    curl_close($ch);

    $allowed = null;
    if ($raw !== false) {
        $data = json_decode($raw, true);
        foreach ((is_array($data) && isset($data['models']) && is_array($data['models'])) ? $data['models'] : [] as $m) {
            if (!is_array($m)) {
                continue;
            }
            if (($m['key'] ?? $m['id'] ?? '') === $model) {
                $allowed = $m['capabilities']['reasoning']['allowed_options'] ?? null;
                break;
            }
        }
    }

    if (!is_array($allowed) || $allowed === []) {
        return 'low'; // Sicherer Fallback (kleinste Stufe bei Stufenmodellen)
    }
    if (in_array('off', $allowed, true)) {
        return 'off';
    }
    if (in_array('none', $allowed, true)) {
        return 'none';
    }
    return $allowed[0]; // kleinste Stufe (z. B. "low")
}
