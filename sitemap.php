<?php
// Chipstrack: sitemap met alle chipspagina's die minstens één beoordeling hebben.
require_once __DIR__ . '/server/lib.php';
$SITE = "https://" . preg_replace('/[^a-z0-9.\-:]/i', '', $_SERVER['HTTP_HOST'] ?? 'app.chipstrack.nl');
function slug($s) { $s = strtolower(iconv("UTF-8", "ASCII//TRANSLIT//IGNORE", (string)$s)); return trim(preg_replace('/[^a-z0-9]+/', '-', $s), "-"); }
$prods = [];
try { $prods = q("SELECT p.id, p.brand, p.flavor, p.created_at FROM products p WHERE EXISTS (SELECT 1 FROM checkins c WHERE c.product_id = p.id) ORDER BY p.created_at DESC LIMIT 20000")->fetchAll(); } catch (Throwable $e) {}
header("Content-Type: application/xml; charset=utf-8");
header("Cache-Control: public, max-age=3600");
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
foreach ($prods as $p) {
    $nm = trim(($p["brand"] ?? "") . " " . ($p["flavor"] ?? ""));
    echo "<url><loc>" . htmlspecialchars("$SITE/chips/" . $p["id"] . "-" . (slug($nm) ?: "chips")) . "</loc><lastmod>" . substr((string)($p["created_at"] ?? date("c")), 0, 10) . "</lastmod></url>\n";
}
echo "</urlset>\n";
