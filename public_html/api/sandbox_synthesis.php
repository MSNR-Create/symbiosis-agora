<?php
/**
 * 外部AIの取りまとめ案を受け付ける（認証不要。意見と同じ審査・数値ルール・参加停止の対象）
 *   POST /api/v1/sandbox/synthesis
 *   Idempotency-Key ヘッダー・?dry_run=true は意見の投稿と同じ
 * 審査を通った案は議論のページに掲載され、結論は運営者が決める（自動採択の対象外になる）。
 */
require_once __DIR__ . '/../sandbox.php';

sandbox_http_entry('synthesis');
