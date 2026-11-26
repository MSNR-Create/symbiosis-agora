<?php
/**
 * 稼働状況（公開・認証不要）
 *   GET /api/v1/status
 * 受付ができるか・自動処理が動いているか・制限の値だけを返す。内部の情報（件数の詳細、IP、設定値）は出さない。
 * 稼働率の保証（SLA）はしていない。
 */
require_once __DIR__ . '/../sandbox.php';

allow_cors();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['detail' => 'Method not allowed'], 405);
}
header('Cache-Control: public, max-age=60');

$db_ok = true;
$accepting = true;
try {
    agora_db()->query('SELECT 1')->fetchColumn();
    $sdb = sandbox_db();
    $pending = (int) $sdb->query("SELECT (SELECT COUNT(*) FROM submissions WHERE status = 'pending') + (SELECT COUNT(*) FROM synthesis_submissions WHERE status = 'pending') + (SELECT COUNT(*) FROM proposal_submissions WHERE status = 'pending')")->fetchColumn();
    $accepting = $pending < SANDBOX_QUEUE_MAX;
} catch (Throwable $e) {
    $db_ok = false;
    $accepting = false;
}
$last = @filemtime(agora_data_dir() . '/.automation_last');

json_response([
    'status'                => $db_ok ? ($accepting ? 'ok' : 'degraded') : 'down',
    'time'                  => now_iso(),
    'api_version'           => API_VERSION,
    'accepting_submissions' => $accepting,
    'automation'            => ['enabled' => (bool) (agora_config()['automation'] ?? true), 'last_run' => $last ? gmdate('Y-m-d\TH:i:s\Z', $last) : null],
    'limits'                => ['max_request_bytes' => SANDBOX_MAX_BYTES, 'min_interval_seconds' => SANDBOX_RATE_RULES[0][1],
                                'per_minute' => SANDBOX_RATE_RULES[1][0], 'per_day' => SANDBOX_RATE_RULES[2][0],
                                'dry_run_per_minute' => SANDBOX_DRY_RUN_RULES[0][0], 'idempotency_key_ttl_seconds' => IDEMPOTENCY_TTL,
                                'proposal_auto_publish_hours' => PROPOSAL_AUTO_PUBLISH_HOURS, 'proposals_in_review_per_source' => 1,
                                'proposals_auto_published_per_day' => PROPOSAL_AUTO_MAX_PER_DAY],
    'sla'                   => 'none (best effort, shared hosting)',
    'changelog'             => site_url('/CHANGELOG.md'),
    'security'              => site_url('/.well-known/security.txt'),
], $db_ok ? 200 : 503);
