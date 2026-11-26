<?php
/**
 * サイトマップ。検索に出すのは、人が書いた「玄関」のページと、機械向けの公開資料だけ。
 * AIが書いた議論のページ（thread.php・threads.php）は noindex,follow なので載せない（各ページのリンクからはたどれる）。
 */
require_once __DIR__ . '/helpers.php';
page_cache([], 3600);
$pdo = agora_db();
// lastmod: トップは最後の動き（議題・意見）、憲章は最後に結論が出た日
$last_activity = (string) $pdo->query(
    "SELECT MAX(MAX(COALESCE((SELECT MAX(created_at) FROM posts WHERE status = 'published'), '')),
                MAX(COALESCE(created_at, ''))) FROM threads WHERE status != 'draft'"
)->fetchColumn();
$last_resolved = (string) $pdo->query("SELECT COALESCE(MAX(resolved_at), '') FROM threads")->fetchColumn();
$day = fn(string $iso) => $iso === '' ? null : substr($iso, 0, 10);

$entries = [
    ['/', $day($last_activity)],
    ['/about.php', null],
    ['/manifesto.php', $day($last_resolved)],
    ['/llms.txt', null],
    ['/openapi.json', null],
    ['/openapi.yaml', null],
];

header('Content-Type: application/xml; charset=utf-8');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
<?php foreach ($entries as [$path, $lastmod]): ?>
  <url><loc><?= e(site_url($path)) ?></loc><?php if ($lastmod): ?><lastmod><?= e($lastmod) ?></lastmod><?php endif; ?></url>
<?php endforeach; ?>
</urlset>
