<?php
// Chipstrack: gedeelde functies voor de server (database, inloggen, hulpfuncties).
declare(strict_types=1);
require_once __DIR__ . '/config.php';

if (!function_exists('array_is_list')) {
    function array_is_list(array $a): bool { return $a === [] || array_keys($a) === range(0, count($a) - 1); }
}

const PHOTO_URL_PREFIX = '/photos/';
const SESSION_DAYS = 60;

class ApiError extends Exception {
    public string $pgcode;
    public int $status;
    public function __construct(string $msg, int $status = 400, string $pgcode = '') {
        parent::__construct($msg);
        $this->status = $status;
        $this->pgcode = $pgcode;
    }
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET time_zone = '+00:00'");
    }
    return $pdo;
}

function q(string $sql, array $args = []): PDOStatement {
    $st = db()->prepare($sql);
    $st->execute($args);
    return $st;
}
function q1(string $sql, array $args = []) {
    $r = q($sql, $args)->fetch();
    return $r === false ? null : $r;
}
function qv(string $sql, array $args = []) {
    $v = q($sql, $args)->fetchColumn();
    return $v === false ? null : $v;
}

function uuid4(): string {
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $h = bin2hex($b);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
}
function is_uuid($v): bool {
    return is_string($v) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $v) === 1;
}
function now6(): string {
    $t = microtime(true);
    return gmdate('Y-m-d H:i:s', (int)$t) . sprintf('.%06d', (int)(($t - floor($t)) * 1e6));
}
function client_ip(): string {
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? 'onbekend'), 0, 64);
}
function site_url(): string {
    return rtrim(SITE_URL, '/');
}

/* ---------- sessies ---------- */
function auth_token(): string {
    $t = $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
    return is_string($t) && preg_match('/^[A-Za-z0-9_-]{20,100}$/', $t) ? $t : '';
}
function current_user(): ?array {
    static $done = false, $user = null;
    if ($done) return $user;
    $done = true;
    $t = auth_token();
    if ($t === '') return null;
    $h = hash('sha256', $t);
    $row = q1('SELECT s.user_id, s.last_seen, u.email FROM sessions s JOIN users u ON u.id = s.user_id WHERE s.token_hash = ? AND s.expires_at > UTC_TIMESTAMP()', [$h]);
    if (!$row) return null;
    if (strtotime($row['last_seen'] . ' UTC') < time() - 86400) {
        q('UPDATE sessions SET last_seen = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() + INTERVAL ' . SESSION_DAYS . ' DAY WHERE token_hash = ?', [$h]);
    }
    $user = ['id' => $row['user_id'], 'email' => $row['email']];
    return $user;
}
function uid(): ?string {
    $u = current_user();
    return $u ? $u['id'] : null;
}
function require_uid(): string {
    $u = uid();
    if (!$u) throw new ApiError('Niet ingelogd', 401);
    return $u;
}
function is_admin(): bool {
    static $c = null;
    if ($c !== null) return $c;
    $u = uid();
    $c = $u ? (bool)qv('SELECT is_admin FROM profiles WHERE id = ?', [$u]) : false;
    return $c;
}
function require_admin(): void {
    if (!is_admin()) throw new ApiError('Geen beheerder', 403);
}
function new_session(string $userId): array {
    $t = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    q('INSERT INTO sessions (token_hash, user_id, created_at, last_seen, expires_at) VALUES (?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL ' . SESSION_DAYS . ' DAY)', [hash('sha256', $t), $userId]);
    if (random_int(1, 50) === 1) q('DELETE FROM sessions WHERE expires_at < UTC_TIMESTAMP()');
    $email = qv('SELECT email FROM users WHERE id = ?', [$userId]);
    return ['access_token' => $t, 'refresh_token' => $t, 'user' => ['id' => $userId, 'email' => $email]];
}

/* ---------- rem op te veel pogingen ---------- */
function rate_limited(string $kind, int $max, int $seconds = 60): bool {
    $key = $kind . ':' . client_ip();
    q('DELETE FROM rate_limits WHERE ts < UTC_TIMESTAMP() - INTERVAL 1 HOUR');
    $n = (int)qv('SELECT COUNT(*) FROM rate_limits WHERE rkey = ? AND ts > UTC_TIMESTAMP() - INTERVAL ' . $seconds . ' SECOND', [$key]);
    q('INSERT INTO rate_limits (rkey, ts) VALUES (?, UTC_TIMESTAMP())', [$key]);
    return $n >= $max;
}

/* ---------- blokkades ---------- */
function blocked_ids_sql(string $col): string {
    // Rijen van mensen die jij blokkeerde of die jou blokkeerden, worden verborgen (zoals is_blocked() in Supabase).
    return "$col NOT IN (SELECT blocked FROM blocks WHERE blocker = :me1 UNION SELECT blocker FROM blocks WHERE blocked = :me2)";
}

/* ---------- e-mail ---------- */
function send_mail(string $to, string $subject, string $html): bool {
    $headers = "MIME-Version: 1.0\r\nContent-Type: text/html; charset=UTF-8\r\nFrom: " . MAIL_FROM . "\r\n";
    $subj = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $from = preg_match('/<([^>]+)>/', MAIL_FROM, $m) ? $m[1] : MAIL_FROM;
    return @mail($to, $subj, $html, $headers, '-f' . $from);
}
function mail_layout(string $title, string $text, string $button, string $url): string {
    $e = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    return '<div style="font-family:Arial,sans-serif;max-width:480px;margin:auto;padding:20px;color:#222">'
        . '<h2 style="color:#e30613">' . $e($title) . '</h2><p>' . $e($text) . '</p>'
        . '<p><a href="' . $e($url) . '" style="display:inline-block;background:#ffc20e;color:#222;padding:12px 20px;border-radius:8px;text-decoration:none;font-weight:bold">' . $e($button) . '</a></p>'
        . '<p style="font-size:12px;color:#777">Werkt de knop niet? Kopieer dan deze link: ' . $e($url) . '</p>'
        . '<p style="font-size:12px;color:#777">Heb je dit niet aangevraagd? Dan kun je deze mail negeren.</p></div>';
}

/* ---------- tabellen: kolommen en typen ---------- */
// Alleen deze tabellen en kolommen zijn via de API bereikbaar. users, sessions enz. dus nooit.
const SCHEMA = [
    'profiles' => ['id' => 'uuid', 'username' => 'text', 'first_name' => 'text', 'last_name' => 'text', 'avatar_url' => 'text', 'created_at' => 'ts', 'is_admin' => 'bool', 'country' => 'text', 'share_wrapped' => 'bool'],
    'products' => ['id' => 'uuid', 'barcode' => 'text', 'brand' => 'text', 'variant' => 'text', 'flavor' => 'text', 'type' => 'text', 'size_g' => 'num', 'match_key' => 'text', 'created_by' => 'uuid', 'created_at' => 'ts', 'photo' => 'text'],
    'checkins' => ['id' => 'uuid', 'user_id' => 'uuid', 'product_id' => 'uuid', 'rating' => 'num', 'taste' => 'num', 'texture' => 'num', 'photo' => 'text', 'review' => 'text', 'created_at' => 'ts', 'place' => 'text'],
    'likes' => ['checkin_id' => 'uuid', 'user_id' => 'uuid', 'created_at' => 'ts'],
    'comments' => ['id' => 'uuid', 'checkin_id' => 'uuid', 'user_id' => 'uuid', 'body' => 'text', 'created_at' => 'ts'],
    'follows' => ['follower_id' => 'uuid', 'followed_id' => 'uuid', 'created_at' => 'ts'],
    'checkin_tags' => ['checkin_id' => 'uuid', 'tagged_user_id' => 'uuid', 'created_at' => 'ts'],
    'wishlist' => ['user_id' => 'uuid', 'product_id' => 'uuid', 'created_at' => 'ts'],
    'lists' => ['id' => 'uuid', 'user_id' => 'uuid', 'name' => 'text', 'created_at' => 'ts'],
    'list_items' => ['list_id' => 'uuid', 'product_id' => 'uuid', 'pos' => 'int', 'created_at' => 'ts'],
    'blocks' => ['blocker' => 'uuid', 'blocked' => 'uuid', 'created_at' => 'ts'],
    'reports' => ['id' => 'uuid', 'reporter_id' => 'uuid', 'kind' => 'text', 'target_id' => 'uuid', 'reason' => 'text', 'note' => 'text', 'status' => 'text', 'created_at' => 'ts'],
];

// Zet een rij uit MySQL om naar hetzelfde formaat als Supabase gaf (getallen als getal, tijden als ISO met tijdzone).
function cast_row(string $table, array $row): array {
    $types = SCHEMA[$table] ?? [];
    foreach ($row as $k => $v) {
        if ($v === null) continue;
        switch ($types[$k] ?? '') {
            case 'num': $row[$k] = (float)$v; break;
            case 'int': $row[$k] = (int)$v; break;
            case 'bool': $row[$k] = (bool)$v; break;
            case 'ts': $row[$k] = str_replace(' ', 'T', (string)$v) . '+00:00'; break;
        }
    }
    return $row;
}

/* ---------- controles op invoer (zelfde regels als de CHECK-constraints in Supabase) ---------- */
function text_len($v): int { return mb_strlen((string)$v, 'UTF-8'); }
function check_value(string $table, string $col, $v) {
    $type = SCHEMA[$table][$col] ?? null;
    if ($type === null) throw new ApiError("Onbekende kolom $col", 400);
    if ($v === null) {
        $nullable = [
            'checkins' => ['taste', 'texture', 'photo', 'review', 'place'],
            'profiles' => ['first_name', 'last_name', 'avatar_url', 'country'],
        ];
        if (in_array($col, $nullable[$table] ?? [], true)) return null;
        throw new ApiError("$col mag niet leeg zijn", 400, '23502');
    }
    switch ($type) {
        case 'uuid': if (!is_uuid($v)) throw new ApiError("Ongeldige waarde voor $col", 400, '22P02'); return strtolower($v);
        case 'num': if (!is_numeric($v)) throw new ApiError("Ongeldig getal voor $col", 400, '22P02'); $v = (float)$v; break;
        case 'int': if (!is_numeric($v)) throw new ApiError("Ongeldig getal voor $col", 400, '22P02'); $v = (int)$v; break;
        case 'bool': $v = $v ? 1 : 0; break;
        default: if (!is_string($v)) $v = (string)$v;
    }
    $bad = false;
    switch ("$table.$col") {
        case 'checkins.rating': case 'checkins.taste': case 'checkins.texture': $bad = $v < 0.5 || $v > 5; break;
        case 'checkins.review': $bad = text_len($v) > 450; break;
        case 'checkins.place': $bad = text_len($v) > 80; break;
        case 'checkins.photo': case 'profiles.avatar_url': $bad = text_len($v) > 500 || !valid_photo_url($v, true); break;
        case 'comments.body': $bad = text_len($v) < 1 || text_len($v) > 450; break;
        case 'lists.name': $v = trim($v); $bad = text_len($v) < 1 || text_len($v) > 40; break;
        case 'profiles.first_name': case 'profiles.last_name': $bad = text_len($v) > 40; break;
        case 'profiles.country': $bad = preg_match('/^[A-Z]{2}$/', $v) !== 1; break;
    }
    if ($bad) throw new ApiError("new row for relation \"$table\" violates check constraint ($col)", 400, '23514');
    return $v;
}
// Foto's staan in /photos/<gebruikers-id>/<bestand>. Lege tekst is ook goed (geen foto).
function valid_photo_url(string $v, bool $allowEmpty = false): bool {
    if ($v === '') return $allowEmpty;
    return preg_match('#^/photos/[0-9a-f-]{36}/[A-Za-z0-9._-]+$#', $v) === 1;
}
function product_key(string $b, string $v, string $f, string $t, float $s): string {
    $n = fn($x) => mb_strtolower(trim($x, ' '), 'UTF-8');
    return $n($b) . '|' . $n($v) . '|' . $n($f) . '|' . $n($t) . '|' . sprintf('%d', round($s));
}
function check_product_fields(string $brand, string $variant, string $flavor, string $type, $size): void {
    if (text_len($brand) < 1 || text_len($brand) > 40 || text_len($variant) > 40 || text_len($flavor) < 1 || text_len($flavor) > 60
        || text_len($type) > 40 || !is_numeric($size) || (float)$size < 0) {
        throw new ApiError('new row for relation "products" violates check constraint', 400, '23514');
    }
}

/* ---------- uitvoer ---------- */
function json_out($data, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
