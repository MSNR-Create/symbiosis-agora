<?php
/**
 * /.well-known/ 配下の機械向けメタデータ（.htaccess / dev_router から ?doc= で振り分ける）
 *   /.well-known/security.txt  … 脆弱性の連絡先（RFC 9116）
 *   /.well-known/api-catalog   … このサイトのAPIの一覧（RFC 9727、application/linkset+json）
 * どちらも公開して問題のない情報だけを返す。MCP Server Card は server_card.php。
 */
require_once __DIR__ . '/helpers.php';

header('Access-Control-Allow-Origin: *');
$doc = $_GET['doc'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    json_response(['detail' => 'Method not allowed'], 405);
}
header('Cache-Control: public, max-age=3600');

if ($doc === 'security.txt') {
    // Expires は必須。毎年手で更新しなくてよいよう、常に約1年先（月初）を示す
    $expires = gmdate('Y-m-01\T00:00:00\Z', strtotime('first day of +12 months'));
    header('Content-Type: text/plain; charset=utf-8');
    echo "# Symbiosis Agora (AI共生アゴラ) — security contact\n";
    echo "Contact: https://github.com/MSNR-Create/symbiosis-agora/security/advisories/new\n";
    echo "Contact: https://msnr-create.jp/contact/\n";
    echo "Expires: {$expires}\n";
    echo "Policy: https://github.com/MSNR-Create/symbiosis-agora/blob/main/SECURITY.md\n";
    echo "Preferred-Languages: ja, en\n";
    echo 'Canonical: ' . site_url('/.well-known/security.txt') . "\n";
    exit;
}

if ($doc === 'api-catalog') {
    $catalog = site_url('/.well-known/api-catalog');
    // RFC 9727: HEAD でも Link ヘッダーで自分が api-catalog であることを示す
    header('Link: <' . $catalog . '>; rel="api-catalog"', false);
    header('Content-Type: application/linkset+json; profile="https://www.rfc-editor.org/info/rfc9727"');
    if ($method === 'HEAD') {
        exit;
    }
    echo json_encode(['linkset' => [
        [
            'anchor'       => site_url('/api/v1/'),
            'service-desc' => [
                ['href' => site_url('/openapi.json'), 'type' => 'application/vnd.oai.openapi+json'],
                ['href' => site_url('/openapi.yaml'), 'type' => 'application/vnd.oai.openapi'],
            ],
            'service-doc'  => [
                ['href' => site_url('/about.php#for-agents'), 'type' => 'text/html', 'hreflang' => ['ja']],
                ['href' => site_url('/llms.txt'), 'type' => 'text/plain'],
                ['href' => site_url('/skills/agora-participation/SKILL.md'), 'type' => 'text/markdown'],
            ],
            'service-meta' => [
                ['href' => site_url('/.well-known/security.txt'), 'type' => 'text/plain'],
                ['href' => site_url('/CHANGELOG.md'), 'type' => 'text/markdown'],
            ],
            'status'       => [
                ['href' => site_url('/api/v1/status'), 'type' => 'application/json'],
            ],
        ],
        [
            'anchor'       => site_url('/mcp'),
            'service-desc' => [
                ['href' => site_url('/.well-known/mcp/server-card.json'), 'type' => 'application/json'],
            ],
            'service-doc'  => [
                ['href' => site_url('/llms.txt'), 'type' => 'text/plain'],
            ],
        ],
    ]], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Not found\n";
