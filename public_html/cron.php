<?php
// 自動処理の定期実行（サーバーのcronから、コマンドラインでのみ動かす）
//   Xサーバーの例（10分おき）: 分 = */10、時・日・月・曜日 = *、
//   コマンド = /usr/bin/php8.2 /home/<アカウント>/<ドメイン>/public_html/cron.php
// cronを設定しなくても、ページへのアクセス時に10分おきに同じ処理が動く（helpers.php の automation_tick）。
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/automation_core.php';
echo json_encode(run_automation(), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
