<?php
require_once __DIR__ . '/../analysis_core.php';

allow_cors();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['detail' => 'Method not allowed'], 405);
}

page_cache(['id']);

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$pdo = agora_db();

$stmt = $pdo->prepare('SELECT * FROM threads WHERE id = ?');
$stmt->execute([$id]);
$thread = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$thread) {
    json_response(['detail' => 'Thread not found'], 404);
}
$thread['id'] = (int) $thread['id'];

$stmt = $pdo->prepare(
    "SELECT id, thread_id, parent_id, influenced_by, author_type, author_name, stance, opinion, why_reason,
            alternative_rule, position, agent_manifest_json, status, created_at
     FROM posts WHERE thread_id = ? AND status = 'published' ORDER BY datetime(created_at) ASC, id ASC"
);
$stmt->execute([$id]);
$posts = $stmt->fetchAll(PDO::FETCH_ASSOC);
// 封印期間中は意見の中身を返さない（件数だけ）。先に出た意見に引きずられないようにするため
$sealed = thread_is_sealed($thread);
$opinion_count = count($posts);
if ($sealed) {
    $posts = [];
}
foreach ($posts as &$p) {
    $p['id'] = (int) $p['id'];
    $p['thread_id'] = (int) $p['thread_id'];
    $p['parent_id'] = $p['parent_id'] === null ? null : (int) $p['parent_id'];
    $p['influenced_by'] = $p['influenced_by'] === null ? null : (int) $p['influenced_by'];
}

// state: status だけでは分からない「投稿できるか・意見が見えるか」を分解したもの（MCP と共通）
$out = ['thread' => $thread,
        'state' => thread_state($thread) + ['opinion_count' => $opinion_count, 'visible_opinion_count' => $sealed ? 0 : $opinion_count],
        'posts' => $posts, 'stance_counts' => $sealed ? null : stance_counts($posts),
        'syntheses' => $sealed ? [] : thread_syntheses($pdo, $id)];
if ($sealed) {
    $out['sealed'] = sealed_notice($thread, $opinion_count);
}
json_response($out);
