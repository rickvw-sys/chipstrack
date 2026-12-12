<?php
// Chipstrack: sitemap met alle chipspagina's die minstens één beoordeling hebben.
$SB  = getenv("CT_SB") ?: "https://cjnixgeeqsezrepwkwfm.supabase.co";
$KEY = "sb_publishable_7_ECMcbL-K_Ma-EvzBVeqw_EfH9EgKC";
$SITE = (getenv("CT_SB") ? "http://" : "https://") . preg_replace('/[^a-z0-9.\-:]/i', '', $_SERVER['HTTP_HOST'] ?? 'app.chipstrack.nl');
function rest($path) { global $SB, $KEY;
    $ch = curl_init("$SB/rest/v1/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => ["apikey: $KEY", "Authorization: Bearer $KEY"]]);
    $b = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $c === 200 ? json_decode($b, true) : []; }
function slug($s) { $s = strtolower(iconv("UTF-8", "ASCII//TRANSLIT//IGNORE", (string)$s)); return trim(preg_replace('/[^a-z0-9]+/', '-', $s), "-"); }
$ids = [];
foreach (rest("checkins?select=product_id&limit=20000") as $r) $ids[$r["product_id"]] = true;
$prods = rest("products?select=id,brand,flavor,created_at&limit=20000");
header("Content-Type: application/xml; charset=utf-8");
header("Cache-Control: public, max-age=3600");
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($prods as $p) {
    if (!isset($ids[$p["id"]])) continue;
    $nm = trim(($p["brand"] ?? "") . " " . ($p["flavor"] ?? ""));
    echo "<url><loc>" . htmlspecialchars("$SITE/chips/" . $p["id"] . "-" . (slug($nm) ?: "chips")) . "</loc><lastmod>" . substr($p["created_at"] ?? date("c"), 0, 10) . "</lastmod></url>\n";
}
echo "</urlset>\n";
