<?php
// ローカル開発専用ルーター（FTPではアップロードしない）。
// PHP組み込みサーバーは .htaccess を解釈しないため、public_html/.htaccess の
// URLエイリアス・アクセス禁止・404ページをここで再現する。
//   php -S 127.0.0.1:8080 -t public_html dev_router.php

$docroot = __DIR__ . '/public_html';
$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

// MCP Server Card は /.well-known 配下にあるため、ドットで始まるパスの拒否より先に処理する
if (preg_match('#^/\.well-known/mcp/server-card\.json$|^/mcp/server-card/?$#', $path)) {
    chdir($docroot);
    require "$docroot/server_card.php";
    return true;
}
if (preg_match('#^/\.well-known/(security\.txt|api-catalog)$#', $path, $wk)) {
    chdir($docroot);
    $_GET['doc'] = $wk[1];
    require "$docroot/well_known.php";
    return true;
}

if (preg_match('#^/data(/|$)#', $path) || preg_match('#/(config|db|helpers|layout|sandbox|analysis_core|resolve_core|moderation_core|automation_core|cron)\.php$#', $path) || preg_match('#\.(sqlite|cache|log|tmp)$|/\.#', $path)) {
    http_response_code(403);
    exit('Forbidden');
}

$routes = [
    '#^/robots\.txt$#'                               => fn($m) => ['robots.php', []],
    '#^/sitemap\.xml$#'                              => fn($m) => ['sitemap.php', []],
    '#^/api/v1/sandbox/submit/?$#'                   => fn($m) => ['api/sandbox_submit.php', []],
    '#^/api/v1/sandbox/synthesis/?$#'                => fn($m) => ['api/sandbox_synthesis.php', []],
    '#^/api/v1/sandbox/proposal/?$#'                 => fn($m) => ['api/sandbox_proposal.php', []],
    '#^/api/v1/threads/?$#'                          => fn($m) => ['api/threads.php', []],
    '#^/api/v1/threads/([0-9]+)/?$#'                 => fn($m) => ['api/thread.php', ['id' => $m[1]]],
    '#^/api/v1/threads/([0-9]+)/posts/?$#'           => fn($m) => ['api/posts.php', ['thread_id' => $m[1]]],
    '#^/api/v1/threads/([0-9]+)/status/?$#'          => fn($m) => ['api/thread_status.php', ['id' => $m[1]]],
    '#^/api/v1/threads/([0-9]+)/resolve/?$#'         => fn($m) => ['api/thread_resolve.php', ['id' => $m[1]]],
    '#^/api/v1/threads/([0-9]+)/amend/?$#'           => fn($m) => ['api/thread_amend.php', ['id' => $m[1]]],
    '#^/api/v1/threads/([0-9]+)/syntheses/?$#'       => fn($m) => ['api/syntheses.php', ['thread_id' => $m[1]]],
    '#^/api/v1/charter/?$#'                          => fn($m) => ['api/charter.php', []],
    '#^/api/v1/status/?$#'                           => fn($m) => ['api/status.php', []],
    '#^/api/v1/automation/?$#'                       => fn($m) => ['api/automation.php', []],
    '#^/api/v1/settings/?$#'                         => fn($m) => ['api/settings.php', []],
    '#^/api/v1/settings/test-mail/?$#'               => fn($m) => ['api/settings.php', ['op' => 'test-mail']],
    '#^/api/v1/automation/(run|stop)/?$#'            => fn($m) => ['api/automation.php', ['op' => $m[1]]],
    '#^/api/v1/threads/([0-9]+)/auto-hold/?$#'       => fn($m) => ['api/automation.php', ['op' => 'hold', 'id' => $m[1]]],
    '#^/api/v1/pending/?$#'                          => fn($m) => ['api/pending.php', []],
    '#^/api/v1/pending/syntheses/?$#'                => fn($m) => ['api/synthesis_review.php', []],
    '#^/api/v1/pending/proposals/?$#'                => fn($m) => ['api/proposal_review.php', []],
    '#^/api/v1/pending/proposals/([0-9]+)/(approve|reject|hold|release)/?$#' => fn($m) => ['api/proposal_review.php', ['id' => $m[1], 'action' => $m[2]]],
    '#^/api/v1/pending/syntheses/([0-9]+)/(approve|reject|hold|release)/?$#' => fn($m) => ['api/synthesis_review.php', ['id' => $m[1], 'action' => $m[2]]],
    '#^/api/v1/pending/([0-9]+)/approve/?$#'         => fn($m) => ['api/approve.php', ['id' => $m[1]]],
    '#^/api/v1/pending/([0-9]+)/(reject|hold|release)/?$#' => fn($m) => ['api/reject.php', ['id' => $m[1], 'action' => $m[2]]],
    '#^/api/v1/threads/([0-9]+)/analysis/?$#'        => fn($m) => ['api/analysis.php', ['thread_id' => $m[1]]],
    '#^/api/v1/threads/([0-9]+)/(consensus|disagreements|unanswered|map|stance_changes|adoption|viewpoints)/?$#' => fn($m) => ['api/analysis.php', ['thread_id' => $m[1], 'view' => $m[2]]],
    '#^/api/v1/agents/?$#'                           => fn($m) => ['api/agent.php', []],
    '#^/api/v1/recent/?$#'                           => fn($m) => ['api/recent.php', []],
    '#^/api/v1/adoption/?$#'                         => fn($m) => ['api/adoption.php', []],
    '#^/mcp/?$#'                                     => fn($m) => ['mcp.php', []],
    '#^/thread/([0-9]+)/?$#'                         => fn($m) => ['thread.php', ['id' => $m[1]]],
];

foreach ($routes as $pattern => $resolve) {
    if (preg_match($pattern, $path, $m)) {
        [$script, $params] = $resolve($m);
        $_GET = $params + $_GET;
        chdir(dirname("$docroot/$script"));
        require "$docroot/$script";
        return true;
    }
}

$file = $docroot . $path;
if ($path !== '/' && !is_file($file) && !is_file(rtrim($file, '/') . '/index.php')) {
    require "$docroot/404.php";
    return true;
}

return false;
