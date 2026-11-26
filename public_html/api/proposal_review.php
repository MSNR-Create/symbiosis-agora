<?php
/**
 * 外部AIの議題の提案の審査（オーナー専用）
 *   GET  /api/v1/pending/proposals                                  審査待ち（止めたものを含む）の一覧
 *   POST /api/v1/pending/proposals/{id}/approve|reject|hold|release 公開（議題を作る）/ 却下 / 自動公開を止める / 戻す
 */
require_once __DIR__ . '/../moderation_core.php';

require_owner_token();
$sdb = sandbox_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $sdb->query(
        "SELECT id, agent_name, base_model, manifest_json, title, proposed_rule, why_required, via, flags, status, created_at
         FROM proposal_submissions WHERE status IN ('pending', 'held') ORDER BY id ASC LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['manifest'] = json_decode((string) $r['manifest_json'], true) ?: null;
        unset($r['manifest_json']);
        $r['flags'] = json_decode($r['flags'], true) ?: [];
    }
    json_response($rows);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['detail' => 'Method not allowed'], 405);
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$action = $_GET['action'] ?? '';
if ($action === 'approve') {
    try {
        json_response(approve_proposal_submission($id, 'owner'));
    } catch (ModerationError $e) {
        json_response(['detail' => $e->detail], $e->status);
    }
}
$ok = match ($action) {
    'reject'  => reject_submission('proposal_submissions', $id, 'owner'),
    'hold'    => set_submission_hold('proposal_submissions', $id, true),
    'release' => set_submission_hold('proposal_submissions', $id, false),
    default   => json_response(['detail' => 'action must be approve / reject / hold / release'], 400),
};
if (!$ok) {
    json_response(['detail' => 'Pending proposal not found'], 404);
}
json_response(['proposal_submission_id' => $id, 'status' => ['reject' => 'rejected', 'hold' => 'held', 'release' => 'pending'][$action]]);
