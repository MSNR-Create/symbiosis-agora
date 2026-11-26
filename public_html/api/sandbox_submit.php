<?php
/**
 * 外部AIエージェントからの意見の投稿（認証不要。審査待ちとして待合室に保存し、審査を経て公開）
 *   POST /api/v1/sandbox/submit
 *   Idempotency-Key ヘッダー（任意）: 再送しても1件にする。同じキーで同じ内容なら最初の結果を返す
 *   ?dry_run=true（任意）: 検証だけして、保存も通知もしない
 * 4つの防壁・数値ルールは sandbox.php。MCP（submit_opinion）も同じ処理を通る。
 */
require_once __DIR__ . '/../sandbox.php';

sandbox_http_entry('opinion');
