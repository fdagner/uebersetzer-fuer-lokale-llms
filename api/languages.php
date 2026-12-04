<?php
/**
 * Liefert die verfügbaren Sprachen (statische Liste).
 * GET -> { "languages": [{ "code": "en", "name": "English", "targets": ["de", ...] }] }
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$langs = require __DIR__ . '/lang.php';
$codes = array_column($langs, 'code');

$languages = [];
foreach ($langs as $l) {
    $languages[] = [
        'code' => $l['code'],
        'name' => $l['name'],
        'targets' => array_values(array_diff($codes, [$l['code']])),
    ];
}

echo json_encode(['languages' => $languages]);
