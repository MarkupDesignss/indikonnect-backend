<?php
// Usage: php export_ignite_registration_trace.php /path/to/log user_id [BA_ID] > HQ_trace.txt
// Read only. Output contains sanitized SDK-level traces and local registration events.
if (PHP_SAPI !== 'cli' || $argc < 3 || !ctype_digit($argv[2])) {
    fwrite(STDERR, "Usage: php export_ignite_registration_trace.php LOG_FILE USER_ID [BA_ID]\n");
    exit(1);
}
$path = $argv[1]; $uid = (string)$argv[2]; $ba = strtoupper(trim($argv[3] ?? ''));
if (!is_readable($path)) { fwrite(STDERR, "Log file not readable.\n"); exit(1); }
function compactJson(mixed $value): string { return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); }
function records(string $path): Generator {
    $file = new SplFileObject($path, 'r');
    foreach ($file as $line) {
        if (!is_string($line) || !preg_match('/(\[(?:IGNITE|REGISTRATION)\]\[[A-Z_]+\])\s+(\{.*\})\s*$/', trim($line), $m)) { continue; }
        $data = json_decode($m[2], true);
        if (is_array($data)) { yield [$m[1], $data]; }
    }
}
function matchScope(array $d, string $uid, string $ba): bool {
    return (string)($d['user_id'] ?? '') === $uid || ($ba !== '' && strtoupper((string)($d['ba_id'] ?? '')) === $ba);
}
// Include other calls within a matched registration HTTP request; never match arbitrary BA strings inside tree responses.
$requestIds = [];
foreach (records($path) as [$event,$data]) {
    if (matchScope($data,$uid,$ba) && !empty($data['request_id'])) { $requestIds[$data['request_id']] = true; }
}
$pending = []; $count = 0;
echo "INDIEKONNECT - IGNITE API TRACE\nUser ID: $uid\nBA ID: " . ($ba ?: 'Not supplied') . "\nTimezone: Asia/Hong_Kong\nSDK arguments and decoded HQ responses; sensitive fields redacted.\n\n";
foreach (records($path) as [$event,$data]) {
    if (!matchScope($data,$uid,$ba) && !isset($requestIds[$data['request_id'] ?? ''])) { continue; }
    $callId = $data['call_id'] ?? '';
    if ($event === '[IGNITE][REQUEST]') { if ($callId !== '') $pending[$callId] = $data; continue; }
    if (in_array($event, ['[IGNITE][RESPONSE]','[IGNITE][EXCEPTION]'], true)) {
        unset($pending[$callId]); $count++;
        echo 'HK time ' . ($data['request_hk_time'] ?? $data['hk_time'] ?? 'Not recorded') . "\n";
        echo 'IDK sent a ' . ($data['http_method'] ?? 'UNKNOWN') . ' req to ' . ($data['api_url'] ?? 'Unknown endpoint') . "\n";
        echo "Parameter provided by IDK\n" . compactJson($data['parameter_provided_by_idk'] ?? null) . "\n";
        echo "Response provided by HQ\n";
        echo $event === '[IGNITE][RESPONSE]' ? compactJson($data['response_provided_by_hq'] ?? null) . "\n" : "No decoded response recorded (remote write outcome may be unknown).\n";
        echo 'Request ID: ' . ($data['request_id'] ?? '-') . ' | Call ID: ' . $callId . ' | Duration: ' . ($data['duration_ms'] ?? '-') . " ms\n\n";
    } elseif (str_starts_with($event, '[REGISTRATION]')) {
        $count++; echo 'HK time ' . ($data['hk_time'] ?? 'Not recorded') . "\n";
        echo "IDK local event (not an HQ response): $event\n" . compactJson($data) . "\n\n";
    }
}
foreach ($pending as $data) {
    $count++; echo 'HK time ' . ($data['request_hk_time'] ?? '-') . "\n";
    echo 'IDK sent/attempted a ' . ($data['http_method'] ?? '-') . ' req to ' . ($data['api_url'] ?? '-') . "\n";
    echo "Parameter provided by IDK\n" . compactJson($data['parameter_provided_by_idk'] ?? null) . "\nResponse provided by HQ\nNo response event recorded.\n\n";
}
if ($count === 0) { echo "No matching events in this log. Verify date, user ID and log file.\n"; }
