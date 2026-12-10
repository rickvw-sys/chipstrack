<?php
// Chipstrack API: vervangt Supabase (database, inloggen, foto-opslag en pushmeldingen).
// Alle verzoeken van de app komen hier binnen als POST met JSON: { "op": "...", ... }.
// De beveiligingsregels hieronder zijn dezelfde als de Row Level Security-regels die in Supabase stonden.
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
require_once __DIR__ . '/push.php';

$PUSH_QUEUE = [];

/* ============ regels per tabel (vervangt Row Level Security) ============ */
// read:   all | auth (alleen ingelogd) | own:<kolom> | notblocked:<kolom> | admin
// insert: cols = kolommen die de app mag invullen, owner = kolom die altijd jouw id krijgt, max = maximum aantal rijen per gebruiker
// update: cols, own = kolom die jouw id moet zijn, admin = beheerder mag ook
// delete: own, admin, of custom
const RULES = [
    'profiles' => ['read' => 'all',
        'update' => ['cols' => ['first_name', 'last_name', 'avatar_url', 'country', 'share_wrapped'], 'own' => 'id']],
    'products' => ['read' => 'all'],
    'checkins' => ['read' => 'notblocked:user_id',
        'insert' => ['cols' => ['product_id', 'rating', 'taste', 'texture', 'photo', 'review', 'place'], 'owner' => 'user_id', 'id' => true],
        'update' => ['cols' => ['product_id', 'rating', 'taste', 'texture', 'photo', 'review', 'place'], 'own' => 'user_id', 'admin' => true],
        'delete' => ['own' => 'user_id', 'admin' => true]],
    'likes' => ['read' => 'all', 'insert' => ['cols' => ['checkin_id'], 'owner' => 'user_id'], 'delete' => ['own' => 'user_id']],
    'comments' => ['read' => 'notblocked:user_id', 'insert' => ['cols' => ['checkin_id', 'body'], 'owner' => 'user_id', 'id' => true],
        'delete' => ['own' => 'user_id', 'admin' => true]],
    'follows' => ['read' => 'all', 'insert' => ['cols' => ['followed_id'], 'owner' => 'follower_id'], 'delete' => ['own' => 'follower_id']],
    'checkin_tags' => ['read' => 'auth', 'insert' => ['cols' => ['checkin_id', 'tagged_user_id'], 'custom' => 'tag'], 'delete' => ['custom' => 'tag']],
    'wishlist' => ['read' => 'own:user_id', 'insert' => ['cols' => ['product_id'], 'owner' => 'user_id', 'max' => 500], 'delete' => ['own' => 'user_id']],
    'lists' => ['read' => 'auth', 'insert' => ['cols' => ['name'], 'owner' => 'user_id', 'max' => 30, 'id' => true],
        'update' => ['cols' => ['name'], 'own' => 'user_id'], 'delete' => ['own' => 'user_id']],
    'list_items' => ['read' => 'auth', 'insert' => ['cols' => ['list_id', 'product_id', 'pos'], 'custom' => 'listitem'], 'delete' => ['custom' => 'listitem']],
    'blocks' => ['read' => 'own:blocker', 'insert' => ['cols' => ['blocked'], 'owner' => 'blocker', 'max' => 500], 'delete' => ['own' => 'blocker']],
    'reports' => ['read' => 'admin'],
];
const PUSH_TABLES = ['checkins', 'likes', 'comments', 'checkin_tags'];

function rls_error(): ApiError {
    return new ApiError('new row violates row-level security policy', 403, '42501');
}

// Filters uit de app ([kolom, "eq"|"in", waarde]) omzetten naar SQL.
function build_filters(string $table, array $filters, array &$args): array {
    $where = [];
    $i = 0;
    foreach ($filters as $f) {
        if (!is_array($f) || count($f) !== 3) throw new ApiError('Ongeldig filter', 400);
        [$col, $op, $val] = $f;
        if (!is_string($col) || !isset(SCHEMA[$table][$col])) throw new ApiError("Onbekende kolom $col", 400);
        if ($op === 'eq') {
            $args["f$i"] = check_filter_value($table, $col, $val);
            $where[] = "`$col` = :f$i";
        } elseif ($op === 'in') {
            if (!is_array($val) || count($val) > 1000) throw new ApiError('Ongeldig filter', 400);
            if (!$val) { $where[] = '0'; continue; }
            $ph = [];
            foreach (array_values($val) as $j => $v) { $args["f{$i}_$j"] = check_filter_value($table, $col, $v); $ph[] = ":f{$i}_$j"; }
            $where[] = "`$col` IN (" . implode(',', $ph) . ')';
        } else throw new ApiError('Ongeldig filter', 400);
        $i++;
    }
    return $where;
}
function check_filter_value(string $table, string $col, $v) {
    $t = SCHEMA[$table][$col];
    if ($t === 'uuid') { if (!is_uuid($v)) throw new ApiError('invalid input syntax for type uuid', 400, '22P02'); return strtolower($v); }
    if ($t === 'bool') return $v ? 1 : 0;
    if (!is_scalar($v)) throw new ApiError('Ongeldige filterwaarde', 400);
    return $v;
}

/* ============ select / insert / update / delete ============ */
function op_query(array $b) {
    $table = (string)($b['table'] ?? '');
    $action = (string)($b['action'] ?? '');
    if (!isset(RULES[$table])) throw new ApiError("Tabel $table bestaat niet", 404, '42P01');
    $rule = RULES[$table];
    $me = uid();
    switch ($action) {
        case 'select': return do_select($table, $rule, $b, $me);
        case 'insert': return do_insert($table, $rule, $b, $me);
        case 'update': return do_update($table, $rule, $b, $me);
        case 'delete': return do_delete($table, $rule, $b, $me);
    }
    throw new ApiError('Ongeldige actie', 400);
}

function select_cols(string $table, $cols): string {
    $cols = trim((string)($cols ?? '*'));
    if ($cols === '' || $cols === '*') return implode(',', array_map(fn($c) => "`$c`", array_keys(SCHEMA[$table])));
    $out = [];
    foreach (explode(',', $cols) as $c) {
        $c = trim($c);
        if (!isset(SCHEMA[$table][$c])) throw new ApiError("Onbekende kolom $c", 400, '42703');
        $out[] = "`$c`";
    }
    return implode(',', $out);
}

function do_select(string $table, array $rule, array $b, ?string $me) {
    $args = [];
    $where = build_filters($table, $b['filters'] ?? [], $args);
    $read = $rule['read'];
    if ($read === 'auth' && !$me) return [];
    if ($read === 'admin' && !is_admin()) return [];
    if (strpos($read, 'own:') === 0) {
        if (!$me) return [];
        $where[] = '`' . substr($read, 4) . '` = :me';
        $args['me'] = $me;
    }
    if (strpos($read, 'notblocked:') === 0 && $me) {
        $where[] = blocked_ids_sql('`' . substr($read, 11) . '`');
        $args['me1'] = $me; $args['me2'] = $me;
    }
    $sql = 'SELECT ' . select_cols($table, $b['columns'] ?? '*') . " FROM `$table`" . ($where ? ' WHERE ' . implode(' AND ', $where) : '');
    if (!empty($b['order'])) {
        $oc = (string)($b['order']['column'] ?? '');
        if (!isset(SCHEMA[$table][$oc])) throw new ApiError("Onbekende kolom $oc", 400);
        $sql .= " ORDER BY `$oc` " . (($b['order']['ascending'] ?? true) ? 'ASC' : 'DESC');
    }
    $limit = isset($b['limit']) ? max(1, min(5000, (int)$b['limit'])) : 5000;
    $sql .= " LIMIT $limit";
    $rows = array_map(fn($r) => cast_row($table, $r), q($sql, $args)->fetchAll());
    return $rows;
}

function do_insert(string $table, array $rule, array $b, ?string $me) {
    if (empty($rule['insert'])) throw rls_error();
    if (!$me) throw new ApiError('Niet ingelogd', 401, '42501');
    $ins = $rule['insert'];
    $rows = $b['values'] ?? null;
    if (!is_array($rows)) throw new ApiError('Geen gegevens', 400);
    if (!array_is_list($rows)) $rows = [$rows];
    if (!$rows || count($rows) > 50) throw new ApiError('Ongeldig aantal rijen', 400);
    $done = [];
    db()->beginTransaction();
    try {
        foreach ($rows as $vals) {
            if (!is_array($vals)) throw new ApiError('Ongeldige rij', 400);
            $rec = [];
            foreach ($vals as $col => $v) {
                if (isset($ins['owner']) && $col === $ins['owner']) { if ($v !== $me) throw rls_error(); continue; }
                if (!in_array($col, $ins['cols'], true)) throw new ApiError("Kolom $col mag niet worden ingevuld", 403, '42501');
                $rec[$col] = check_value($table, $col, $v);
            }
            if (isset($ins['owner'])) $rec[$ins['owner']] = $me;
            if (!empty($ins['id'])) $rec['id'] = uuid4();
            if (!empty($ins['max'])) {
                $n = (int)qv("SELECT COUNT(*) FROM `$table` WHERE `{$ins['owner']}` = ?", [$me]);
                if ($n >= $ins['max']) throw rls_error();
            }
            if (($ins['custom'] ?? '') === 'tag') {
                foreach (['checkin_id', 'tagged_user_id'] as $c) if (!isset($rec[$c])) throw new ApiError("$c ontbreekt", 400, '23502');
                $ok = $rec['tagged_user_id'] !== $me
                    && qv('SELECT 1 FROM checkins WHERE id = ? AND user_id = ?', [$rec['checkin_id'], $me])
                    && qv('SELECT 1 FROM follows WHERE follower_id = ? AND followed_id = ?', [$me, $rec['tagged_user_id']]);
                if (!$ok) throw rls_error();
                if ((int)qv('SELECT COUNT(*) FROM checkin_tags WHERE checkin_id = ?', [$rec['checkin_id']]) >= 5) throw new ApiError('Maximaal 5 vrienden per check-in', 400, 'P0001');
            }
            if (($ins['custom'] ?? '') === 'listitem') {
                foreach (['list_id', 'product_id'] as $c) if (!isset($rec[$c])) throw new ApiError("$c ontbreekt", 400, '23502');
                if (!qv('SELECT 1 FROM lists WHERE id = ? AND user_id = ?', [$rec['list_id'], $me])) throw rls_error();
                if ((int)qv('SELECT COUNT(*) FROM list_items WHERE list_id = ?', [$rec['list_id']]) >= 50) throw rls_error();
            }
            $cols = array_keys($rec);
            q("INSERT INTO `$table` (" . implode(',', array_map(fn($c) => "`$c`", $cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($rec));
            $done[] = $rec;
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    if (in_array($table, PUSH_TABLES, true)) foreach ($done as $r) $GLOBALS['PUSH_QUEUE'][] = [$table, $r];
    if (!empty($b['returning'])) {
        $want = array_map('trim', explode(',', (string)$b['returning']));
        return array_map(function ($r) use ($want, $table) {
            $o = [];
            foreach ($want as $w) if ($w === '*' || isset(SCHEMA[$table][$w])) { if ($w === '*') $o = $r; else $o[$w] = $r[$w] ?? null; }
            return cast_row($table, $o);
        }, $done);
    }
    return null;
}

// Extra voorwaarde zodat je alleen je eigen rijen (of als beheerder alles) mag wijzigen/verwijderen.
function owner_condition(string $table, array $r, string $me, array &$args): string {
    if (($r['custom'] ?? '') === 'tag') {
        $args['me1'] = $me; $args['me2'] = $me;
        return '(`tagged_user_id` = :me1' . (is_admin() ? ' OR 1' : '') . ' OR `checkin_id` IN (SELECT id FROM checkins WHERE user_id = :me2))';
    }
    if (($r['custom'] ?? '') === 'listitem') {
        $args['me1'] = $me;
        return '`list_id` IN (SELECT id FROM lists WHERE user_id = :me1)';
    }
    if (!empty($r['admin']) && is_admin()) return '1';
    $args['me1'] = $me;
    return '`' . $r['own'] . '` = :me1';
}

function do_update(string $table, array $rule, array $b, ?string $me) {
    if (empty($rule['update'])) throw rls_error();
    if (!$me) throw new ApiError('Niet ingelogd', 401, '42501');
    $up = $rule['update'];
    $vals = $b['values'] ?? null;
    if (!is_array($vals) || !$vals) throw new ApiError('Geen gegevens', 400);
    $args = [];
    $where = build_filters($table, $b['filters'] ?? [], $args);
    if (!$where) throw new ApiError('UPDATE zonder filter is niet toegestaan', 400);
    $where[] = owner_condition($table, $up, $me, $args);
    $set = [];
    foreach ($vals as $col => $v) {
        if (!in_array($col, $up['cols'], true)) throw new ApiError("Kolom $col mag niet worden gewijzigd", 403, '42501');
        $args["v_$col"] = check_value($table, $col, $v);
        $set[] = "`$col` = :v_$col";
    }
    $w = implode(' AND ', $where);
    $oldProducts = [];
    if ($table === 'checkins' && array_key_exists('product_id', $vals)) {
        $sel = array_filter($args, fn($k) => strpos($k, 'v_') !== 0, ARRAY_FILTER_USE_KEY);
        $oldProducts = q("SELECT DISTINCT product_id FROM checkins WHERE $w", $sel)->fetchAll(PDO::FETCH_COLUMN);
    }
    q("UPDATE `$table` SET " . implode(',', $set) . " WHERE $w", $args);
    // Zelfde als de trigger drop_orphan_product: chips zonder check-ins na een wijziging worden opgeruimd.
    foreach ($oldProducts as $pid) {
        if ($pid !== ($vals['product_id'] ?? null)) q('DELETE FROM products WHERE id = ? AND NOT EXISTS (SELECT 1 FROM checkins WHERE product_id = ?)', [$pid, $pid]);
    }
    return null;
}

function do_delete(string $table, array $rule, array $b, ?string $me) {
    if (empty($rule['delete'])) throw rls_error();
    if (!$me) throw new ApiError('Niet ingelogd', 401, '42501');
    $args = [];
    $where = build_filters($table, $b['filters'] ?? [], $args);
    if (!$where) throw new ApiError('DELETE zonder filter is niet toegestaan', 400);
    $where[] = owner_condition($table, $rule['delete'], $me, $args);
    q("DELETE FROM `$table` WHERE " . implode(' AND ', $where), $args);
    return null;
}

/* ============ functies (vervangt de Supabase RPC-functies) ============ */
function arg(array $a, string $k, $def = null) { return array_key_exists($k, $a) ? $a[$k] : $def; }
function uuid_arg(array $a, string $k): string {
    $v = arg($a, $k);
    if (!is_uuid($v)) throw new ApiError("invalid input syntax for type uuid ($k)", 400, '22P02');
    return strtolower($v);
}

function op_rpc(array $b) {
    $fn = (string)($b['fn'] ?? '');
    $a = is_array($b['args'] ?? null) ? $b['args'] : [];
    switch ($fn) {
        case 'upsert_product': {
            $me = require_uid();
            $bc = trim((string)(arg($a, 'p_barcode') ?? ''));
            $bc = $bc === '' ? null : $bc;
            if ($bc !== null && !preg_match('/^[0-9]{8,14}$/', $bc)) throw new ApiError('new row for relation "products" violates check constraint (barcode)', 400, '23514');
            $brand = trim((string)arg($a, 'p_brand', ''), ' '); $variant = trim((string)(arg($a, 'p_variant') ?? ''), ' ');
            $flavor = trim((string)arg($a, 'p_flavor', ''), ' '); $type = trim((string)(arg($a, 'p_type') ?? ''), ' ');
            $size = arg($a, 'p_size');
            if ($bc !== null && ($pid = qv('SELECT id FROM products WHERE barcode = ?', [$bc]))) return $pid;
            check_product_fields($brand, $variant, $flavor, $type, $size);
            $k = product_key($brand, $variant, $flavor, $type, (float)$size);
            if ($pid = qv('SELECT id FROM products WHERE match_key = ?', [$k])) {
                if ($bc !== null) q('UPDATE products SET barcode = ? WHERE id = ? AND barcode IS NULL', [$bc, $pid]);
                return $pid;
            }
            $pid = uuid4();
            q('INSERT INTO products (id, barcode, brand, variant, flavor, type, size_g, match_key, created_by) VALUES (?,?,?,?,?,?,?,?,?)',
                [$pid, $bc, $brand, $variant, $flavor, $type, (float)$size, $k, $me]);
            return $pid;
        }
        case 'set_product_photo': {
            require_uid();
            $id = uuid_arg($a, 'p_id'); $photo = (string)arg($a, 'p_photo', '');
            if (!valid_photo_url($photo)) throw new ApiError('Ongeldige foto', 400, 'P0001');
            q('UPDATE products SET photo = ? WHERE id = ? AND (photo IS NULL OR ?)', [$photo, $id, is_admin() ? 1 : 0]);
            return null;
        }
        case 'report_content': {
            $me = require_uid();
            $kind = (string)arg($a, 'p_kind', ''); $target = uuid_arg($a, 'p_target');
            if (!in_array($kind, ['checkin', 'comment', 'user'], true)) throw new ApiError('Ongeldige soort', 400, '23514');
            if ($kind === 'user' && $target === $me) return null;
            $reason = mb_substr((string)arg($a, 'p_reason', ''), 0, 40, 'UTF-8');
            if ($reason === '') throw new ApiError('Reden ontbreekt', 400, '23514');
            $note = trim((string)(arg($a, 'p_note') ?? ''), ' ');
            $note = $note === '' ? null : mb_substr($note, 0, 300, 'UTF-8');
            q('INSERT IGNORE INTO reports (id, reporter_id, kind, target_id, reason, note) VALUES (?,?,?,?,?,?)', [uuid4(), $me, $kind, $target, $reason, $note]);
            return null;
        }
        case 'delete_my_account': {
            $me = require_uid();
            db()->beginTransaction();
            try {
                q('DELETE FROM likes WHERE user_id = ?', [$me]);
                q('DELETE FROM comments WHERE user_id = ?', [$me]);
                q('DELETE FROM follows WHERE follower_id = ? OR followed_id = ?', [$me, $me]);
                q('DELETE FROM checkins WHERE user_id = ?', [$me]);
                q("DELETE FROM reports WHERE reporter_id = ? OR (kind = 'user' AND target_id = ?)", [$me, $me]);
                q('DELETE FROM push_subscriptions WHERE user_id = ?', [$me]);
                q('UPDATE products SET photo = NULL WHERE photo LIKE ?', ['%/photos/' . $me . '/%']);
                q('DELETE FROM profiles WHERE id = ?', [$me]);
                q('DELETE FROM sessions WHERE user_id = ?', [$me]);
                q('DELETE FROM users WHERE id = ?', [$me]);
                db()->commit();
            } catch (Throwable $e) { db()->rollBack(); throw $e; }
            remove_user_folder($me);
            return null;
        }
        case 'reorder_list': {
            $me = require_uid();
            $list = uuid_arg($a, 'p_list'); $order = arg($a, 'p_order', []);
            if (!qv('SELECT 1 FROM lists WHERE id = ? AND user_id = ?', [$list, $me])) throw new ApiError('Geen toegang', 403, 'P0001');
            if (!is_array($order)) $order = [];
            if (count($order) > 50) throw new ApiError('Te veel items', 400, 'P0001');
            foreach (array_values($order) as $i => $pid) if (is_uuid($pid)) q('UPDATE list_items SET pos = ? WHERE list_id = ? AND product_id = ?', [$i + 1, $list, strtolower($pid)]);
            return null;
        }
        case 'get_push_prefs': {
            $me = uid();
            $p = $me ? qv('SELECT prefs FROM push_prefs WHERE user_id = ?', [$me]) : null;
            $d = $p ? json_decode((string)$p, true) : null;
            return is_array($d) && $d ? $d : new stdClass();
        }
        case 'set_push_prefs': {
            $me = require_uid();
            $p = arg($a, 'p', []);
            $json = json_encode(is_array($p) && $p ? $p : new stdClass());
            if (strlen($json) > 2000) throw new ApiError('Te groot', 400);
            q('INSERT INTO push_prefs (user_id, prefs) VALUES (?, ?) ON DUPLICATE KEY UPDATE prefs = VALUES(prefs)', [$me, $json]);
            return null;
        }
        case 'save_push': {
            $me = require_uid();
            $ep = (string)arg($a, 'p_endpoint', ''); $k = (string)arg($a, 'p_p256dh', ''); $au = (string)arg($a, 'p_auth', '');
            if (!preg_match('#^https://#', $ep) || strlen($ep) > 500 || strlen($k) > 200 || strlen($au) > 100) throw new ApiError('Ongeldig abonnement', 400);
            q('INSERT INTO push_subscriptions (endpoint, user_id, p256dh, auth_key) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE user_id = VALUES(user_id), p256dh = VALUES(p256dh), auth_key = VALUES(auth_key)', [$ep, $me, $k, $au]);
            return null;
        }
        case 'drop_push': {
            $me = uid();
            if ($me) q('DELETE FROM push_subscriptions WHERE endpoint = ? AND user_id = ?', [(string)arg($a, 'p_endpoint', ''), $me]);
            return null;
        }
        case 'admin_delete_content': {
            require_admin();
            $kind = (string)arg($a, 'p_kind', ''); $t = uuid_arg($a, 'p_target');
            if ($kind === 'checkin') q('DELETE FROM checkins WHERE id = ?', [$t]);
            elseif ($kind === 'comment') q('DELETE FROM comments WHERE id = ?', [$t]);
            else throw new ApiError('Alleen check-ins en reacties kunnen worden verwijderd', 400, 'P0001');
            q("UPDATE reports SET status = 'handled' WHERE kind = ? AND target_id = ?", [$kind, $t]);
            return null;
        }
        case 'admin_close_reports': {
            require_admin();
            q("UPDATE reports SET status = 'handled' WHERE kind = ? AND target_id = ?", [(string)arg($a, 'p_kind', ''), uuid_arg($a, 'p_target')]);
            return null;
        }
        case 'admin_delete_products': {
            require_admin();
            $ids = array_values(array_filter((array)arg($a, 'p_ids', []), 'is_uuid'));
            if (!$ids) return 0;
            $in = implode(',', array_fill(0, count($ids), '?'));
            if (arg($a, 'p_with_checkins', false)) q("DELETE FROM checkins WHERE product_id IN ($in)", $ids);
            return q("DELETE FROM products WHERE id IN ($in) AND NOT EXISTS (SELECT 1 FROM checkins c WHERE c.product_id = products.id)", $ids)->rowCount();
        }
        case 'merge_products': {
            require_admin();
            $keep = uuid_arg($a, 'p_keep'); $rem = uuid_arg($a, 'p_remove');
            if ($keep === $rem) return null;
            db()->beginTransaction();
            try {
                $bc = qv('SELECT barcode FROM products WHERE id = ?', [$rem]);
                q('UPDATE products SET barcode = NULL WHERE id = ?', [$rem]);
                q('UPDATE checkins SET product_id = ? WHERE product_id = ?', [$keep, $rem]);
                // lijstjes en wishlists verhuizen mee (anders verdwijnen ze door het verwijderen)
                q('UPDATE IGNORE wishlist SET product_id = ? WHERE product_id = ?', [$keep, $rem]);
                q('UPDATE IGNORE list_items SET product_id = ? WHERE product_id = ?', [$keep, $rem]);
                q('DELETE FROM products WHERE id = ?', [$rem]);
                if ($bc !== null) q('UPDATE products SET barcode = ? WHERE id = ? AND barcode IS NULL', [$bc, $keep]);
                db()->commit();
            } catch (Throwable $e) { db()->rollBack(); throw $e; }
            return null;
        }
        case 'admin_update_product': {
            require_admin();
            $id = uuid_arg($a, 'p_id');
            $brand = trim((string)arg($a, 'p_brand', ''), ' '); $variant = trim((string)(arg($a, 'p_variant') ?? ''), ' ');
            $flavor = trim((string)arg($a, 'p_flavor', ''), ' '); $type = trim((string)(arg($a, 'p_type') ?? ''), ' ');
            $size = arg($a, 'p_size');
            check_product_fields($brand, $variant, $flavor, $type, $size);
            q('UPDATE products SET brand = ?, variant = ?, flavor = ?, type = ?, size_g = ?, match_key = ? WHERE id = ?',
                [$brand, $variant, $flavor, $type, (float)$size, product_key($brand, $variant, $flavor, $type, (float)$size), $id]);
            return null;
        }
    }
    throw new ApiError("Functie $fn bestaat niet", 404, 'PGRST202');
}

/* ============ inloggen en accounts (vervangt Supabase Auth en de functie "login") ============ */
const DUMMY_HASH = '$2y$10$36H5dv.lI9K.spnI.3436OyhOw1KNliuV6QP0VZ0M784OboAytiTC';

function find_user(string $identifier): ?array {
    $id = trim($identifier);
    if ($id === '' || strlen($id) > 254) return null;
    if (strpos($id, '@') !== false) return q1('SELECT * FROM users WHERE email = ?', [strtolower($id)]);
    if (!preg_match('/^[A-Za-z0-9_.-]{1,40}$/', $id)) return null;
    return q1('SELECT u.* FROM users u JOIN profiles p ON p.id = u.id WHERE p.username = ?', [$id]);
}

function op_auth(array $b) {
    $act = (string)($b['action'] ?? '');
    switch ($act) {
        case 'login': {
            if (rate_limited('login', 10)) return ['error' => 'rate'];
            $pw = (string)($b['password'] ?? '');
            if ($pw === '' || strlen($pw) > 200) return ['error' => 'invalid'];
            $u = find_user((string)($b['identifier'] ?? ''));
            // Ook bij een onbekend account een wachtwoordcontrole doen, zodat de reactietijd niets verraadt.
            $ok = password_verify($pw, $u['password_hash'] ?? DUMMY_HASH);
            if (!$u || !$ok) return ['error' => 'invalid'];
            if (REQUIRE_EMAIL_CONFIRM && $u['email_confirmed_at'] === null) return ['error' => 'confirm'];
            if (password_needs_rehash($u['password_hash'], PASSWORD_BCRYPT)) q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $u['id']]);
            return ['session' => new_session($u['id'])];
        }
        case 'signup': {
            if (rate_limited('signup', 5, 600)) throw new ApiError('Too many requests, rate limit exceeded', 429);
            $email = strtolower(trim((string)($b['email'] ?? '')));
            $pw = (string)($b['password'] ?? '');
            $un = trim((string)($b['username'] ?? ''));
            $country = (string)($b['country'] ?? '');
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) throw new ApiError('Unable to validate email address: invalid format', 400);
            if (strlen($pw) < 8 || strlen($pw) > 200) throw new ApiError('Password should be at least 8 characters', 400);
            if (!preg_match('/^[A-Za-z0-9_.-]{3,24}$/', $un)) throw new ApiError('Database error saving new user (gebruikersnaam ongeldig)', 400);
            if (!preg_match('/^[A-Z]{2}$/', $country)) $country = null;
            if (qv('SELECT 1 FROM users WHERE email = ?', [$email])) throw new ApiError('User already registered', 400);
            if (qv('SELECT 1 FROM profiles WHERE username = ?', [$un])) throw new ApiError('Database error saving new user (gebruikersnaam bezet)', 400);
            $id = uuid4();
            $token = bin2hex(random_bytes(24));
            db()->beginTransaction();
            try {
                q('INSERT INTO users (id, email, password_hash, email_confirmed_at, confirm_hash) VALUES (?,?,?,?,?)',
                    [$id, $email, password_hash($pw, PASSWORD_BCRYPT), REQUIRE_EMAIL_CONFIRM ? null : now6(), REQUIRE_EMAIL_CONFIRM ? hash('sha256', $token) : null]);
                q('INSERT INTO profiles (id, username, country) VALUES (?,?,?)', [$id, $un, $country]);
                db()->commit();
            } catch (PDOException $e) {
                db()->rollBack();
                if (($e->errorInfo[1] ?? 0) == 1062) throw new ApiError(strpos($e->getMessage(), 'email') !== false ? 'User already registered' : 'Database error saving new user (gebruikersnaam bezet)', 400);
                throw $e;
            }
            if (!REQUIRE_EMAIL_CONFIRM) return ['user' => ['id' => $id, 'email' => $email, 'identities' => [1]], 'session' => new_session($id)];
            $url = site_url() . '/server/api.php?confirm=' . $token;
            send_mail($email, 'Bevestig je account bij Chipstrack', mail_layout('Welkom bij Chipstrack, ' . $un . '!',
                'Klik op de knop om je e-mailadres te bevestigen. Daarna kun je inloggen.', 'E-mailadres bevestigen', $url));
            return ['user' => ['id' => $id, 'email' => $email, 'identities' => [1]], 'session' => null];
        }
        case 'reset': {
            if (rate_limited('reset', 5)) return ['error' => 'rate'];
            $u = find_user((string)($b['identifier'] ?? ''));
            if ($u) {
                $token = bin2hex(random_bytes(24));
                q('UPDATE users SET reset_hash = ?, reset_expires = UTC_TIMESTAMP() + INTERVAL 1 HOUR WHERE id = ?', [hash('sha256', $token), $u['id']]);
                $back = (string)($b['redirectTo'] ?? '');
                $base = (strpos($back, site_url() . '/') === 0) ? $back : site_url() . '/';
                $url = $base . '#type=recovery&rt=' . $token;
                if (!send_mail($u['email'], 'Nieuw wachtwoord voor Chipstrack', mail_layout('Wachtwoord vergeten?',
                    'Klik op de knop om een nieuw wachtwoord te kiezen. De link werkt een uur.', 'Nieuw wachtwoord kiezen', $url))) {
                    return ['error' => 'mail'];
                }
            }
            return ['ok' => true]; // altijd hetzelfde antwoord, zodat niemand kan nagaan welke accounts bestaan
        }
        case 'recover': {
            // Link uit de wachtwoord-vergeten-mail: eenmalig inloggen zodat je een nieuw wachtwoord kunt kiezen.
            if (rate_limited('recover', 10)) return ['error' => 'rate'];
            $t = (string)($b['token'] ?? '');
            if (!preg_match('/^[0-9a-f]{48}$/', $t)) return ['error' => 'invalid'];
            $u = q1('SELECT id FROM users WHERE reset_hash = ? AND reset_expires > UTC_TIMESTAMP()', [hash('sha256', $t)]);
            if (!$u) return ['error' => 'invalid'];
            q('UPDATE users SET reset_hash = NULL, reset_expires = NULL, email_confirmed_at = COALESCE(email_confirmed_at, ?) WHERE id = ?', [now6(), $u['id']]);
            return ['session' => new_session($u['id'])];
        }
        case 'session': {
            $u = current_user();
            return $u ? ['user' => $u] : ['user' => null];
        }
        case 'logout': {
            $t = auth_token();
            if ($t !== '') q('DELETE FROM sessions WHERE token_hash = ?', [hash('sha256', $t)]);
            return ['ok' => true];
        }
        case 'update_password': {
            $me = require_uid();
            $pw = (string)($b['password'] ?? '');
            if (strlen($pw) < 8 || strlen($pw) > 200) throw new ApiError('Password should be at least 8 characters', 400);
            $old = (string)qv('SELECT password_hash FROM users WHERE id = ?', [$me]);
            if ($old !== '' && password_verify($pw, $old)) throw new ApiError('New password should be different from the old password.', 422);
            q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($pw, PASSWORD_BCRYPT), $me]);
            // andere apparaten uitloggen, dit apparaat blijft ingelogd
            q('DELETE FROM sessions WHERE user_id = ? AND token_hash <> ?', [$me, hash('sha256', auth_token())]);
            return ['user' => current_user()];
        }
    }
    throw new ApiError('Ongeldige actie', 400);
}

/* ============ foto's (vervangt Supabase Storage, bucket "photos") ============ */
function photos_dir(): string { return dirname(__DIR__) . '/photos'; }
function check_path(string $path, string $me): string {
    if (!preg_match('#^([0-9a-f-]{36})/([A-Za-z0-9._-]{1,120})$#', $path, $m) || $m[1] !== $me || strpos($m[2], '..') !== false) throw rls_error();
    if (!preg_match('/\.(jpe?g|jfif|png|webp|gif)$/i', $m[2])) throw rls_error();
    return $path;
}
function remove_user_folder(string $me): void {
    $dir = photos_dir() . '/' . $me;
    if (!is_uuid($me) || !is_dir($dir)) return;
    foreach (glob($dir . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
    @rmdir($dir);
}
function op_storage(array $b) {
    $me = require_uid();
    $act = (string)($b['action'] ?? $_POST['action'] ?? '');
    if ($act === 'upload') {
        $path = check_path((string)($_POST['path'] ?? ''), $me);
        $f = $_FILES['file'] ?? null;
        if (!$f || $f['error'] !== UPLOAD_ERR_OK) throw new ApiError('Foto uploaden mislukt', 400);
        if ($f['size'] > 10 * 1024 * 1024) throw new ApiError('Payload too large', 413);
        $info = @getimagesize($f['tmp_name']);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_GIF], true)) throw new ApiError('Alleen afbeeldingen zijn toegestaan', 400);
        $dir = photos_dir() . '/' . $me;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new ApiError('Map voor foto\'s kan niet worden gemaakt', 500);
        if (!move_uploaded_file($f['tmp_name'], photos_dir() . '/' . $path)) throw new ApiError('Foto opslaan mislukt', 500);
        @chmod(photos_dir() . '/' . $path, 0644);
        return ['path' => $path];
    }
    if ($act === 'list') {
        $prefix = trim((string)($b['prefix'] ?? ''), '/');
        if ($prefix !== $me) return [];
        $out = [];
        foreach (glob(photos_dir() . '/' . $me . '/*') ?: [] as $f) if (is_file($f)) $out[] = ['name' => basename($f)];
        return array_slice($out, 0, 1000);
    }
    if ($act === 'remove') {
        $paths = $b['paths'] ?? [];
        if (!is_array($paths)) $paths = [];
        $out = [];
        foreach (array_slice($paths, 0, 1000) as $p) {
            try { $p = check_path((string)$p, $me); } catch (ApiError $e) { continue; }
            $full = photos_dir() . '/' . $p;
            if (is_file($full) && @unlink($full)) $out[] = ['name' => $p];
        }
        return $out;
    }
    throw new ApiError('Ongeldige actie', 400);
}

/* ============ e-mail bevestigen (link uit de welkomstmail) ============ */
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['confirm'])) {
    $t = (string)$_GET['confirm'];
    $ok = false;
    if (preg_match('/^[0-9a-f]{48}$/', $t)) {
        $ok = q('UPDATE users SET email_confirmed_at = ?, confirm_hash = NULL WHERE confirm_hash = ?', [now6(), hash('sha256', $t)])->rowCount() > 0;
    }
    header('Location: ' . site_url() . '/' . ($ok ? '?bevestigd=1' : '?bevestigd=0'));
    exit;
}

/* ============ verzoek afhandelen ============ */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { json_out(['error' => ['message' => 'Alleen POST']], 405); exit; }
$ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
if (stripos($ct, 'multipart/form-data') === 0) $body = ['op' => 'storage', 'action' => 'upload'];
else {
    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) { json_out(['error' => ['message' => 'Ongeldig verzoek']], 400); exit; }
}

try {
    switch ($body['op'] ?? '') {
        case 'query': $data = op_query($body); break;
        case 'rpc': $data = op_rpc($body); break;
        case 'auth': $data = op_auth($body); break;
        case 'storage': $data = op_storage($body); break;
        default: throw new ApiError('Onbekende opdracht', 400);
    }
    json_out(['data' => $data]);
} catch (ApiError $e) {
    json_out(['error' => ['message' => $e->getMessage(), 'code' => $e->pgcode]], $e->status);
} catch (PDOException $e) {
    $n = (int)($e->errorInfo[1] ?? 0);
    if ($n === 1062) json_out(['error' => ['message' => 'duplicate key value violates unique constraint', 'code' => '23505']], 409);
    elseif ($n === 1451 || $n === 1452) json_out(['error' => ['message' => 'violates foreign key constraint', 'code' => '23503']], 409);
    elseif ($n === 3819 || $n === 4025) json_out(['error' => ['message' => 'violates check constraint', 'code' => '23514']], 400);
    else { error_log('Chipstrack API: ' . $e->getMessage()); json_out(['error' => ['message' => 'Databasefout', 'code' => 'XX000']], 500); }
    $PUSH_QUEUE = [];
} catch (Throwable $e) {
    error_log('Chipstrack API: ' . $e->getMessage());
    json_out(['error' => ['message' => 'Serverfout']], 500);
    $PUSH_QUEUE = [];
}

// Pushmeldingen pas versturen nadat het antwoord al naar de app is gegaan (de app hoeft er niet op te wachten).
if ($PUSH_QUEUE) {
    if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
    else { @ob_end_flush(); @flush(); }
    ignore_user_abort(true);
    foreach ($PUSH_QUEUE as [$t, $r]) { try { push_event($t, $r); } catch (Throwable $e) { error_log('Chipstrack push: ' . $e->getMessage()); } }
}
