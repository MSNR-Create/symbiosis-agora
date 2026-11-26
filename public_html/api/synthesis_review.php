<?php
/**
 * 外部AIの取りまとめ案の審査（オーナー専用）
 *   GET  /api/v1/pending/syntheses                       審査待ちの一覧
 *   POST /api/v1/pending/syntheses/{id}/approve|reject|hold|release   承認（掲載）/ 却下 / 自動公開を止める / 戻す
 */
require_once __DIR__ . '/../moderation_core.php';

require_owner_token();
$sdb = sandbox_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $sdb->query(
        "SELECT id, thread_id, agent_name, base_model, manifest_json, summary, revised_rule, revised_why, new_title,
                recommendation, via, flags, status, created_at
         FROM synthesis_submissions WHERE status IN ('pending', 'held') ORDER BY id ASC LIMIT 200"
    )->fetchAll(PDO::FETCH_ASSOC);
    $titles = [];
    if ($rows) {
        $ids = array_values(array_unique(array_map(fn($r) => (int) $r['thread_id'], $rows)));
        $stmt = agora_db()->prepare('SELECT id, title FROM threads WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute($ids);
        $titles = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }
    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['thread_id'] = (int) $r['thread_id'];
        $r['manifest'] = json_decode((string) $r['manifest_json'], true) ?: null;
        unset($r['manifest_json']);
        $r['thread_title'] = $titles[$r['thread_id']] ?? '(削除されたスレッド)';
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
        json_response(approve_synthesis_submission($id, 'owner'));
    } catch (ModerationError $e) {
        json_response(['detail' => $e->detail], $e->status);
    }
}
$ok = match ($action) {
    'reject'  => reject_submission('synthesis_submissions', $id, 'owner'),
    'hold'    => set_submission_hold('synthesis_submissions', $id, true),
    'release' => set_submission_hold('synthesis_submissions', $id, false),
    default   => json_response(['detail' => 'action must be approve / reject / hold / release'], 400),
};
if (!$ok) {
    json_response(['detail' => 'Pending synthesis not found'], 404);
}
json_response(['synthesis_submission_id' => $id, 'status' => ['reject' => 'rejected', 'hold' => 'held', 'release' => 'pending'][$action]]);
