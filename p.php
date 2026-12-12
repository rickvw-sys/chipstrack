<?php
// Chipstrack: publieke chipspagina (/chips/<id>-<naam>) voor Google en delen. Plesk/PHP.
$SB   = getenv("CT_SB") ?: "https://cjnixgeeqsezrepwkwfm.supabase.co";
$KEY  = "sb_publishable_7_ECMcbL-K_Ma-EvzBVeqw_EfH9EgKC";
$HOST = preg_replace('/[^a-z0-9.\-:]/i', '', $_SERVER['HTTP_HOST'] ?? 'app.chipstrack.nl');
$SITE = (getenv("CT_SB") ? "http://" : "https://") . $HOST;
$MINR = 3; // pas vanaf zoveel beoordelingen sterren in Google (schema.org) tonen

function esc($s) { return htmlspecialchars((string)($s ?? ""), ENT_QUOTES, 'UTF-8'); }
function rest($path) {
    global $SB, $KEY;
    $ch = curl_init("$SB/rest/v1/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_HTTPHEADER => ["apikey: $KEY", "Authorization: Bearer $KEY"]]);
    $b = curl_exec($ch); $c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    return $c === 200 ? json_decode($b, true) : null;
}
function ok_img($u) { return is_string($u) && preg_match('#^https://[a-z0-9-]+\.supabase\.co/storage/v1/object/public/photos/#', $u) ? $u : ""; }
function slug($s) {
    $s = strtolower(iconv("UTF-8", "ASCII//TRANSLIT//IGNORE", (string)$s));
    return trim(preg_replace('/[^a-z0-9]+/', '-', $s), "-");
}
function f1($v) { return number_format((float)$v, 1, ",", ""); }
function stars($v) {
    $o = ""; for ($i = 1; $i <= 5; $i++) $o .= $v >= $i - .25 ? "★" : ($v >= $i - .75 ? "⯨" : "☆");
    return $o;
}
function notfound() {
    http_response_code(404); header("Content-Type: text/html; charset=utf-8");
    echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Niet gevonden – Chipstrack</title><body style="font-family:system-ui;background:#ffc20e;text-align:center;padding:60px"><h1>Deze chips vonden we niet</h1><p><a href="/">Naar Chipstrack</a></p>';
    exit;
}

$id = strtolower(trim($_GET['id'] ?? ""));
if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) notfound();
$p = rest("products?id=eq.$id&select=id,brand,variant,flavor,type,size_g,photo&limit=1");
$p = $p[0] ?? null; if (!$p) notfound();
$cs = rest("checkins?product_id=eq.$id&select=rating,taste,texture,review,created_at&order=created_at.desc&limit=300") ?: [];

$n = count($cs); $sum = 0; $st = 0; $sn = 0; $tx = 0; $tn = 0;
foreach ($cs as $c) {
    $sum += (float)$c["rating"];
    if ($c["taste"] !== null) { $st += (float)$c["taste"]; $sn++; }
    if ($c["texture"] !== null) { $tx += (float)$c["texture"]; $tn++; }
}
$avg = $n ? $sum / $n : 0; $avt = $sn ? $st / $sn : 0; $avx = $tn ? $tx / $tn : 0;
$brand = trim($p["brand"] ?? ""); $flavor = trim($p["flavor"] ?? "");
$name  = trim($brand . " " . $flavor) ?: "Chips";
$canon = "/chips/$id-" . (slug($name) ?: "chips");
if (strpos($_SERVER['REQUEST_URI'] ?? "", $canon) !== 0) { header("Location: $canon", true, 301); exit; }
$page  = $SITE . $canon;
$img   = ok_img($p["photo"] ?? "") ?: "$SITE/icon-512.png";
$title = $n >= $MINR ? "$name review – " . f1($avg) . " ★ | Chipstrack" : "$name | Chipstrack";
$desc  = $n >= 1
    ? "$name: gemiddeld " . f1($avg) . " van 5 sterren uit $n " . ($n == 1 ? "beoordeling" : "beoordelingen") . ". Lees wat chipsliefhebbers vinden van smaak en bite."
    : "$name: nog geen beoordelingen. Wees de eerste en geef je score op Chipstrack.";
$ld = ["@context" => "https://schema.org", "@type" => "Product", "name" => $name, "image" => $img, "description" => $desc];
if ($brand !== "") $ld["brand"] = ["@type" => "Brand", "name" => $brand];
if ($n >= $MINR) $ld["aggregateRating"] = ["@type" => "AggregateRating", "ratingValue" => round($avg, 1), "ratingCount" => $n, "bestRating" => 5, "worstRating" => 1];
$facts = array_filter([
    !empty($p["variant"]) ? "Variant: " . $p["variant"] : null,
    !empty($p["type"]) ? "Type: " . $p["type"] : null,
    !empty($p["size_g"]) ? "Verpakking: " . (int)$p["size_g"] . " g" : null]);
$rv = array_slice(array_values(array_filter($cs, fn($c) => trim((string)($c["review"] ?? "")) !== "")), 0, 6);
header("Content-Type: text/html; charset=utf-8");
header("Cache-Control: public, max-age=600");
?>
<!doctype html><html lang="nl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= esc($title) ?></title>
<meta name="description" content="<?= esc($desc) ?>">
<link rel="canonical" href="<?= esc($page) ?>">
<?php if ($n < 1): ?><meta name="robots" content="noindex,follow"><?php endif; ?>
<meta property="og:type" content="website"><meta property="og:site_name" content="Chipstrack">
<meta property="og:title" content="<?= esc($title) ?>"><meta property="og:description" content="<?= esc($desc) ?>">
<meta property="og:url" content="<?= esc($page) ?>"><meta property="og:image" content="<?= esc($img) ?>">
<meta name="twitter:card" content="summary_large_image">
<script type="application/ld+json"><?= json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?></script>
<style>
*{box-sizing:border-box}body{margin:0;font-family:'Bricolage Grotesque','Poppins',system-ui,sans-serif;background:#FFC20E radial-gradient(rgba(0,0,0,.12) 2px,transparent 2.5px) 0 0/28px 28px;color:#121212}
.bar{background:#121212;color:#FFC20E;font-weight:800;letter-spacing:.3em;text-align:center;padding:14px;font-size:14px}
header{display:flex;align-items:center;justify-content:space-between;max-width:980px;margin:0 auto;padding:14px 20px}
header a.l{font-size:22px;font-weight:800;color:#121212;text-decoration:none}.dl{background:#121212;color:#FFC20E;padding:10px 16px;border-radius:10px;font-weight:800;font-size:14px;text-decoration:none}
.crumb{max-width:980px;margin:0 auto;padding:0 20px;font-size:14px;opacity:.75}
main{max-width:980px;margin:14px auto 40px;padding:0 20px;display:grid;grid-template-columns:300px 1fr;gap:28px;align-items:start}
.zak{background:rgba(255,255,255,.35);border-radius:24px;padding:22px;text-align:center}.zak img{width:100%;max-height:420px;object-fit:contain;filter:drop-shadow(0 16px 14px rgba(0,0,0,.35))}
.br{font-weight:700;letter-spacing:.14em;text-transform:uppercase;font-size:14px}
h1{font-size:44px;line-height:1;margin:4px 0 14px}
.score{background:#121212;color:#fff;border-radius:24px;padding:22px 24px;display:grid;grid-template-columns:auto 1fr;gap:6px 22px;align-items:center}
.big{font-size:76px;font-weight:800;color:#FFC20E;line-height:.9}.st{color:#FFC20E;font-size:26px;letter-spacing:2px}.n{font-size:14px;opacity:.7}
.bars{grid-column:1/-1;display:grid;gap:8px;margin-top:10px}.r{display:grid;grid-template-columns:80px 1fr 36px;gap:10px;align-items:center;font-weight:700}.r i{height:10px;border-radius:6px;background:#333;position:relative}.r i:after{content:"";position:absolute;inset:0;width:var(--w);background:#FFC20E;border-radius:6px}.r b{color:#FFC20E;text-align:right}
.facts{display:flex;gap:10px;flex-wrap:wrap;margin:16px 0}.facts span{background:#fff;border-radius:999px;padding:8px 14px;font-weight:700;font-size:14px}
h2{font-size:22px;margin:22px 0 10px}
.rv{background:#fff;border-radius:18px;padding:14px 16px;margin-bottom:10px}.rv small{opacity:.6}.rv .s{color:#e5a800;letter-spacing:1px}
.cta{background:#121212;color:#fff;border-radius:24px;padding:22px;text-align:center;margin-top:22px}.cta b{color:#FFC20E;font-size:22px;display:block;margin-bottom:6px}.cta a{display:inline-block;margin-top:12px;background:#FFC20E;color:#121212;font-weight:800;padding:12px 20px;border-radius:12px;text-decoration:none}
footer{text-align:center;font-size:13px;padding:0 20px 30px;opacity:.75}footer a{color:#121212}
@media(max-width:760px){main{grid-template-columns:1fr}.zak{max-width:260px;margin:auto}h1{font-size:36px}}
</style></head><body>
<div class="bar">TASTE · RATE · DISCOVER</div>
<header><a class="l" href="/">Chipstrack</a><a class="dl" href="/">Open de app</a></header>
<div class="crumb">Chips<?= $brand !== "" ? " › " . esc($brand) : "" ?> › <?= esc($flavor ?: $name) ?></div>
<main>
<div class="zak"><img src="<?= esc($img) ?>" alt="Zak <?= esc($name) ?>"></div>
<div>
<?php if ($brand !== ""): ?><div class="br"><?= esc($brand) ?></div><?php endif; ?>
<h1><?= esc($flavor ?: $name) ?></h1>
<?php if ($n >= 1): ?>
<div class="score"><div class="big"><?= f1($avg) ?></div><div><div class="st"><?= stars($avg) ?></div><div class="n"><?= $n ?> <?= $n == 1 ? "beoordeling" : "beoordelingen" ?> van chipsliefhebbers</div></div>
<div class="bars">
<?php if ($sn): ?><div class="r"><span>Smaak</span><i style="--w:<?= round($avt / 5 * 100) ?>%"></i><b><?= f1($avt) ?></b></div><?php endif; ?>
<?php if ($tn): ?><div class="r"><span>Bite</span><i style="--w:<?= round($avx / 5 * 100) ?>%"></i><b><?= f1($avx) ?></b></div><?php endif; ?>
</div></div>
<?php else: ?><div class="score"><div class="n" style="grid-column:1/-1;font-size:18px;opacity:1">Nog geen beoordelingen. Wees de eerste!</div></div><?php endif; ?>
<?php if ($facts): ?><div class="facts"><?php foreach ($facts as $f) echo "<span>" . esc($f) . "</span>"; ?></div><?php endif; ?>
<?php if ($rv): ?><h2>Wat vinden chipsliefhebbers?</h2>
<?php foreach ($rv as $c): ?><div class="rv"><span class="s"><?= stars((float)$c["rating"]) ?></span> <small><?= esc(date("j M Y", strtotime($c["created_at"]))) ?></small><br><?= esc(mb_substr(trim($c["review"]), 0, 400)) ?></div><?php endforeach; endif; ?>
<div class="cta"><b>Heb jij ze geproefd?</b>Geef je eigen score en vergelijk met je vrienden.<br><a href="/">Check in op Chipstrack</a></div>
</div></main>
<footer><a href="/privacy.html">Privacy</a> · <a href="/voorwaarden.html">Voorwaarden</a> · © Chipstrack</footer>
</body></html>
