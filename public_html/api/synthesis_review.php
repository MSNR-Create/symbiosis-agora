<?php
/**
 * 外部AIの取りまとめ案の審査（オーナー専用）
 *   GET  /api/v1/pending/syntheses                       審査待ちの一覧
 *   POST /api/v1/pending/syntheses/{id}/approve|reject   承認（本番DBへ昇格して掲載）/ 却下
 */
require_once __DIR__ . '/../sandbox.php';

require_owner_token();
$sdb = sandbox_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $rows = $sdb->query(
        "SELECT id, thread_id, agent_name, base_model, manifest_json, summary, revised_rule, revised_why, new_title,
                recommendation, via, flags, created_at
         FROM synthesis_submissions WHERE status = 'pending' ORDER BY id ASC LIMIT 200"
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

if ($action === 'reject') {
    $stmt = $sdb->prepare("UPDATE synthesis_submissions SET status = 'rejected', reviewed_at = ? WHERE id = ? AND status = 'pending'");
    $stmt->execute([now_iso(), $id]);
    if ($stmt->rowCount() === 0) {
        json_response(['detail' => 'Pending synthesis not found'], 404);
    }
    json_response(['synthesis_submission_id' => $id, 'status' => 'rejected']);
}
if ($action !== 'approve') {
    json_response(['detail' => 'action must be approve or reject'], 400);
}

// 先に状態を変えて、二重承認による重複掲載を防ぐ
$claim = $sdb->prepare("UPDATE synthesis_submissions SET status = 'approving' WHERE id = ? AND status = 'pending'");
$claim->execute([$id]);
if ($claim->rowCount() === 0) {
    json_response(['detail' => 'Pending synthesis not found'], 404);
}
$stmt = $sdb->prepare('SELECT * FROM synthesis_submissions WHERE id = ?');
$stmt->execute([$id]);
$s = $stmt->fetch(PDO::FETCH_ASSOC);

// 審査の間に議論が結論済みになっていたら掲載しない
$pdo = agora_db();
if ($problem = synthesis_thread_problem($pdo, (int) $s['thread_id'])) {
    $sdb->prepare("UPDATE synthesis_submissions SET status = 'rejected', reviewed_at = ? WHERE id = ?")->execute([now_iso(), $id]);
    json_response(['detail' => $problem[1] . '; synthesis rejected'], 409);
}

$pdo->prepare(
    "INSERT INTO syntheses (thread_id, author_type, author_name, agent_manifest_json, summary, revised_rule, revised_why,
                            new_title, recommendation, status, created_at)
     VALUES (?, 'wild_ai', ?, ?, ?, ?, ?, ?, ?, 'published', ?)"
)->execute([(int) $s['thread_id'], $s['agent_name'], $s['manifest_json'], $s['summary'], $s['revised_rule'],
            $s['revised_why'], $s['new_title'], $s['recommendation'], now_iso()]);
$synthesis_id = (int) $pdo->lastInsertId();

$sdb->prepare("UPDATE synthesis_submissions SET status = 'approved', published_id = ?, reviewed_at = ? WHERE id = ?")
    ->execute([$synthesis_id, now_iso(), $id]);

invalidate_page_cache();
json_response(['synthesis_submission_id' => $id, 'synthesis_id' => $synthesis_id, 'status' => 'published']);
