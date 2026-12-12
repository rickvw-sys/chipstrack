<?php
// Chipstrack: pushmeldingen versturen (vervangt de Supabase-functie "send-push").
// Versleuteling volgens de Web Push-standaard (RFC 8291, aes128gcm) en VAPID (RFC 8292), zonder extra bibliotheken.
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

function b64u_enc(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function b64u_dec(string $s): string { return (string)base64_decode(strtr($s, '-_', '+/') . str_repeat('=', (4 - strlen($s) % 4) % 4)); }

function ec_public_pem(string $raw65): string {
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $raw65;
    return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
}
function der_to_raw_sig(string $der): string {
    // ECDSA-handtekening van DER naar 64 bytes r||s (nodig voor JWT ES256)
    $o = 2;
    if (ord($der[1]) & 0x80) $o += ord($der[1]) & 0x7f;
    $rl = ord($der[$o + 1]); $r = substr($der, $o + 2, $rl); $o += 2 + $rl;
    $sl = ord($der[$o + 1]); $s = substr($der, $o + 2, $sl);
    $fix = fn($x) => str_pad(ltrim($x, "\0"), 32, "\0", STR_PAD_LEFT);
    return $fix($r) . $fix($s);
}
function vapid_jwt(string $endpoint): string {
    $p = parse_url($endpoint);
    $aud = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    $h = b64u_enc(json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
    $c = b64u_enc(json_encode(['aud' => $aud, 'exp' => time() + 12 * 3600, 'sub' => VAPID_SUBJECT], JSON_UNESCAPED_SLASHES));
    $key = openssl_pkey_get_private(VAPID_PRIVATE_PEM);
    openssl_sign("$h.$c", $der, $key, OPENSSL_ALGO_SHA256);
    return "$h.$c." . b64u_enc(der_to_raw_sig($der));
}
function webpush_encrypt(string $payload, string $p256dh, string $auth): string {
    $uaPub = b64u_dec($p256dh);
    $authSecret = b64u_dec($auth);
    $eph = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $d = openssl_pkey_get_details($eph);
    $asPub = "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    $shared = openssl_pkey_derive(openssl_pkey_get_public(ec_public_pem($uaPub)), $eph, 32);
    $prkKey = hash_hmac('sha256', $shared, $authSecret, true);
    $ikm = hash_hmac('sha256', "WebPush: info\0" . $uaPub . $asPub . "\x01", $prkKey, true);
    $salt = random_bytes(16);
    $prk = hash_hmac('sha256', $ikm, $salt, true);
    $cek = substr(hash_hmac('sha256', "Content-Encoding: aes128gcm\0\x01", $prk, true), 0, 16);
    $nonce = substr(hash_hmac('sha256', "Content-Encoding: nonce\0\x01", $prk, true), 0, 12);
    $ct = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    return $salt . pack('N', 4096) . chr(65) . $asPub . $ct . $tag;
}
function webpush_send(string $endpoint, string $p256dh, string $auth, string $payload): int {
    if (!preg_match('#^https://#', $endpoint)) return 400;
    $body = webpush_encrypt($payload, $p256dh, $auth);
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => [
            'Authorization: vapid t=' . vapid_jwt($endpoint) . ', k=' . VAPID_PUBLIC,
            'Content-Encoding: aes128gcm', 'Content-Type: application/octet-stream', 'TTL: 86400', 'Urgency: normal',
        ],
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code;
}

// Stuur een melding naar deze gebruikers, behalve wie dit soort melding uitzette (Instellingen > Meldingen).
function push_notify(array $userIds, array $msg, string $kind): int {
    $userIds = array_values(array_unique(array_filter($userIds)));
    if (!$userIds) return 0;
    $in = implode(',', array_fill(0, count($userIds), '?'));
    $off = [];
    foreach (q("SELECT user_id, prefs FROM push_prefs WHERE user_id IN ($in)", $userIds) as $r) {
        $p = json_decode((string)$r['prefs'], true);
        if (is_array($p) && array_key_exists($kind, $p) && $p[$kind] === false) $off[$r['user_id']] = 1;
    }
    $userIds = array_values(array_filter($userIds, fn($u) => !isset($off[$u])));
    if (!$userIds) return 0;
    $in = implode(',', array_fill(0, count($userIds), '?'));
    $payload = json_encode($msg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $sent = 0;
    foreach (q("SELECT endpoint, p256dh, auth_key FROM push_subscriptions WHERE user_id IN ($in)", $userIds)->fetchAll() as $s) {
        try {
            $code = webpush_send($s['endpoint'], $s['p256dh'], $s['auth_key'], $payload);
            if ($code >= 200 && $code < 300) $sent++;
            elseif ($code === 404 || $code === 410) q('DELETE FROM push_subscriptions WHERE endpoint = ?', [$s['endpoint']]); // verlopen apparaat
        } catch (Throwable $e) { /* volgende */ }
    }
    return $sent;
}

// Absolute URL van een eigen foto (/photos/<uuid>/bestand) voor in de melding, of '' als er geen geldige foto is.
function push_photo($u): string {
    return (is_string($u) && valid_photo_url($u)) ? site_url() . $u : '';
}
function push_avatar(string $userId): string {
    return push_photo(qv('SELECT avatar_url FROM profiles WHERE id = ?', [$userId]));
}

// Zelfde regels als de oude send-push-functie: like, reactie, tag of nieuwe check-in.
function push_event(string $table, array $rec): void {
    $uname = fn($id) => qv('SELECT username FROM profiles WHERE id = ?', [$id]) ?? 'Iemand';
    $prodOf = function ($checkinId) {
        return q1('SELECT c.user_id, p.brand, p.flavor FROM checkins c LEFT JOIN products p ON p.id = c.product_id WHERE c.id = ?', [$checkinId]);
    };
    if ($table === 'checkin_tags') {
        $ck = $prodOf($rec['checkin_id']);
        if (!$ck || $ck['user_id'] === $rec['tagged_user_id']) return;
        $prod = $ck['brand'] !== null ? $ck['brand'] . ' ' . $ck['flavor'] : 'chips';
        push_notify([$rec['tagged_user_id']], ['title' => 'Chipstrack', 'body' => $uname($ck['user_id']) . " heeft je getagd bij $prod. Check ze ook in!",
            'tag' => 'checkin-' . $rec['checkin_id'], 'icon' => push_avatar($ck['user_id']), 'url' => './?c=' . $rec['checkin_id'] . '&k=tag'], 'tag');
        return;
    }
    $actor = $rec['user_id'];
    $who = $uname($actor);
    if ($table === 'checkins') {
        $p = q1('SELECT brand, flavor FROM products WHERE id = ?', [$rec['product_id']]);
        $ids = q('SELECT follower_id FROM follows WHERE followed_id = ?', [$actor])->fetchAll(PDO::FETCH_COLUMN);
        $ids = array_filter($ids, fn($i) => $i !== $actor);
        $name = $p ? $p['brand'] . ' ' . $p['flavor'] : 'nieuwe chips';
        $img = push_photo(qv('SELECT photo FROM checkins WHERE id = ?', [$rec['id']]));
        push_notify($ids, ['title' => 'Chipstrack', 'body' => "$who heeft $name ingecheckt", 'tag' => 'checkin-' . $rec['id'],
            'icon' => push_avatar($actor), 'image' => $img, 'url' => './?c=' . $rec['id'] . '&k=post'], 'post');
        return;
    }
    $ck = $prodOf($rec['checkin_id']);
    if (!$ck || $ck['user_id'] === $actor) return;
    $prod = $ck['brand'] !== null ? $ck['brand'] . ' ' . $ck['flavor'] : 'je chips';
    $body = $table === 'likes' ? "$who vond jouw check-in van $prod leuk" : "$who reageerde op $prod: " . mb_substr((string)($rec['body'] ?? ''), 0, 100, 'UTF-8');
    push_notify([$ck['user_id']], ['title' => 'Chipstrack', 'body' => $body, 'tag' => $table . '-' . $rec['checkin_id'], 'icon' => push_avatar($actor),
        'url' => './?c=' . $rec['checkin_id'] . '&k=' . ($table === 'likes' ? 'like' : 'cm')], $table === 'likes' ? 'like' : 'cm');
}
