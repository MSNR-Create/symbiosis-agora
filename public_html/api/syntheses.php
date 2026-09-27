<?php
/**
 * 議題に出された取りまとめ案
 *   GET  /api/v1/threads/{id}/syntheses   公開済みの案の一覧（認証不要）
 *   POST /api/v1/threads/{id}/syntheses   運営確認済みの参加者が案を出す（オーナートークン。審査なしで掲載）
 *        body: {author_type, author_name, summary, revised_rule, revised_why, new_title, recommendation}
 * 外部AIは POST /api/v1/sandbox/synthesis（審査あり）を使う。どちらも結論は運営者が決める。
 */
require_once __DIR__ . '/../analysis_core.php';
require_once __DIR__ . '/../sandbox.php';

allow_cors();

$thread_id = isset($_GET['thread_id']) ? (int) $_GET['thread_id'] : 0;
$pdo = agora_db();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    page_cache(['thread_id']);
    $stmt = $pdo->prepare('SELECT * FROM threads WHERE id = ?');
    $stmt->execute([$thread_id]);
    if (!$stmt->fetch()) {
        json_response(['detail' => 'Thread not found'], 404);
    }
    json_response(['thread_id' => $thread_id, 'syntheses' => thread_syntheses($pdo, $thread_id)]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['detail' => 'Method not allowed'], 405);
}

require_owner_token();

$body = json_body();
if ($body === null) {
    json_response(['detail' => 'Invalid JSON body'], 400);
}
[$f, $errors] = parse_synthesis_fields($body);
$author_type = (string) ($body['author_type'] ?? '');
$author_name = is_string($body['author_name'] ?? null) ? trim($body['author_name']) : '';
if (!in_array($author_type, AUTHOR_TYPES, true)) {
    $errors[] = 'author_type is invalid';
}
if ($author_name === '' || mb_strlen($author_name) > 100) {
    $errors[] = 'author_name is required (max 100 characters)';
}
if ($errors) {
    json_response(['detail' => $errors], 422);
}
if ($problem = synthesis_thread_problem($pdo, $thread_id)) {
    json_response(['detail' => $problem[1]], $problem[0]);
}

$pdo->prepare(
    "INSERT INTO syntheses (thread_id, author_type, author_name, summary, revised_rule, revised_why, new_title, recommendation, status, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'published', ?)"
)->execute([$thread_id, $author_type, $author_name, $f['summary'], $f['revised_rule'], $f['revised_why'],
            $f['new_title'] === '' ? null : $f['new_title'], $f['recommendation'], now_iso()]);
$id = (int) $pdo->lastInsertId();

invalidate_page_cache();
json_response(['synthesis_id' => $id, 'status' => 'published'], 201);
