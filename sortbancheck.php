<?php
// ============================================================
//  sortbancheck.php — file di hosting/VPS kedua
//  Tujuan: menerima userId, lalu melakukan request TERKONTROL
//          ke i.unjse.com dengan costKey coinCard00099.
//  Catatan penting: skrip ini menerapkan jeda/backoff sederhana
//  agar tidak menabrak rate-limit. Jangan dipakai untuk spam.
// ============================================================

/* ================== KONFIGURASI ================== */
$CONNECT_TIMEOUT  = 5;   // detik
$TOTAL_TIMEOUT    = 15;  // detik
$GLOBAL_RPS_LIMIT = 8;   // maksimal 2 request/detik dari skrip ini
$COOLDOWN_HINT_S  = 0;  // jika caller menandai "baru rate limited", tunggu minimal 10s

header('Content-Type: text/plain; charset=UTF-8');

/* ====================== INPUT ====================== */
$userId  = $_POST['userId'] ?? '';
$costKey = $_POST['costKey'] ?? 'com.neptune.domino.sc.coincard00099'; // default sesuai permintaan
$hintRL  = isset($_POST['hint_rate_limited']) ? 1 : 0; // jika host utama baru kena rate-limit

if (!preg_match('/^\d+$/', (string)$userId)) {
    http_response_code(400);
    echo "invalid_userid";
    exit;
}
if (stripos($costKey, 'com.neptune.domino') !== 0) {
    http_response_code(400);
    echo "invalid_costKey";
    exit;
}

/* =================== RATE LIMIT SEDERHANA =================== */
$rateFile = sys_get_temp_dir().'/sb_rl_bucket.json';
$now = microtime(true);
$bucket = ['tokens'=>$GLOBAL_RPS_LIMIT, 'ts'=>$now];
if (is_file($rateFile)) {
    $json = @file_get_contents($rateFile);
    $tmp  = json_decode($json, true);
    if (is_array($tmp) && isset($tmp['tokens'],$tmp['ts'])) $bucket = $tmp;
}
$elapsed = max(0, $now - (float)$bucket['ts']);
$bucket['tokens'] = min($GLOBAL_RPS_LIMIT, $bucket['tokens'] + $elapsed * $GLOBAL_RPS_LIMIT);
$bucket['ts'] = $now;
if ($bucket['tokens'] < 1) { usleep(250000); }           // tunggu 250ms jika kosong
$bucket['tokens'] = max(0, $bucket['tokens'] - 1);
@file_put_contents($rateFile, json_encode($bucket));

/* ===== Jika caller bilang baru rate-limited, tunggu cooldown ===== */
if ($hintRL) {
    // tunggu COOLDOWN_HINT_S detik + jitter 0-2 detik
    $jitter = random_int(0, 2000);
    usleep(($COOLDOWN_HINT_S * 1000000) + ($jitter * 1000));
}

/* ===================== CURL UTIL ===================== */
function curlDirect(string $url, array $headers=[], int $ct=5, int $to=15): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>$ct,
        CURLOPT_TIMEOUT=>$to,
        CURLOPT_TCP_KEEPALIVE=>1,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_ENCODING=>'',
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>array_merge([
            'User-Agent: Mozilla/5.0',
            'Accept: */*',
        ], $headers),
    ]);
    $body = curl_exec($ch);
    $err  = $body===false ? curl_error($ch) : null;
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$body,$code,$err];
}

function callInfull(array $params, int $ct, int $to): array {
    $url = 'https://i.unjse.com/infull/infullRequest.do?'.http_build_query($params);
    return curlDirect($url, [], $ct, $to); // [body, http, err]
}

/* ====================== REQUEST ====================== */
$params = ['costKey'=>$costKey, 'userId'=>$userId];
list($body,$http,$err) = callInfull($params, $CONNECT_TIMEOUT, $TOTAL_TIMEOUT);

// fallback sekali dengan infullType=40 jika error/empty
if ($err || $http >= 400 || $body === '' || $body === false) {
    $params['infullType'] = 40;
    list($body,$http,$err) = callInfull($params, $CONNECT_TIMEOUT, $TOTAL_TIMEOUT);
}

if ($body === false || $body === '') {
    // balikan minimal jelas agar caller tahu gagal
    echo "1025# retry later"; // atau teks lain yang caller-mu pahami
    exit;
}

echo $body; // KEMBALIKAN RAW PERSIS DARI i.unjse.com
