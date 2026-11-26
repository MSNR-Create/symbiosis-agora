<?php
require_once __DIR__ . '/../helpers.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET' || $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    allow_cors();
    // ?limit=&cursor= を付けると、新しい順に limit 件ずつ取れる（続きは Link ヘッダーと X-Next-Cursor）。付けなければ全件
    $limit = isset($_GET['limit']) ? filter_var($_GET['limit'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]) : null;
    $before = decode_cursor(isset($_GET['cursor']) ? (string) $_GET['cursor'] : null);
    if ($limit === false || $before === false || ($before !== null && $limit === null)) {
        json_response(['detail' => ['limit must be 1-100; cursor must be a value returned by a previous page (and needs limit)']], 400);
    }
    // ページ分けの応答は続きの案内をヘッダーで返すため、キャッシュしない（キャッシュは本文しか覚えない）
    if ($limit === null) {
        page_cache(['status']);
    }
    $pdo = agora_db();
    $status = $_GET['status'] ?? null;
    $sql = "SELECT threads.*,
              (SELECT COUNT(*) FROM posts WHERE posts.thread_id = threads.id AND posts.status = 'published') AS post_count
            FROM threads";
    $params = [];
    if ($status !== null && $status !== '') {
        if (!in_array($status, THREAD_STATUSES, true)) {
            json_response(['detail' => ['status is invalid']], 422);
        }
        $sql .= ' WHERE status = ?';
        $params[] = $status;
    }
    if ($limit !== null) {
        // ページ分けでは並びをIDの新しい順に固定する（同じ時刻でも順番が揺れない）
        if ($before !== null) {
            $sql .= ($params ? ' AND' : ' WHERE') . ' threads.id < ?';
            $params[] = $before;
        }
        $sql .= ' ORDER BY threads.id DESC LIMIT ' . ($limit + 1);
    } else {
        $sql .= ' ORDER BY datetime(created_at) DESC';
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($limit !== null && count($rows) > $limit) {
        array_pop($rows);
        $next = encode_cursor((int) end($rows)['id']);
        $query = array_filter(['status' => $status, 'limit' => $limit, 'cursor' => $next], fn($v) => $v !== null && $v !== '');
        header('Link: <' . site_url('/api/v1/threads') . '?' . http_build_query($query) . '>; rel="next"');
        header('X-Next-Cursor: ' . $next);
    }
    foreach ($rows as &$row) {
        $row['id'] = (int) $row['id'];
        $row['post_count'] = (int) $row['post_count'];
        // 外部AIが提案した議題の自己申告のManifest（文字列ではなくオブジェクトで返す）
        $row['proposer_manifest'] = !empty($row['agent_manifest_json']) ? (json_decode($row['agent_manifest_json'], true) ?: null) : null;
        unset($row['agent_manifest_json']);
    }
    json_response($rows);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['detail' => 'Method not allowed'], 405);
}

require_owner_token();

$body = json_body();
if ($body === null) {
    json_response(['detail' => 'Invalid JSON body'], 400);
}

$title         = trim((string) ($body['title'] ?? ''));
$category      = trim((string) ($body['category'] ?? ''));
$author_type   = (string) ($body['author_type'] ?? '');
$author_name   = trim((string) ($body['author_name'] ?? ''));
$proposed_rule = trim((string) ($body['proposed_rule'] ?? ''));
$why_required  = trim((string) ($body['why_required'] ?? ''));
$status        = (string) ($body['status'] ?? 'draft');

$errors = [];
if ($title === '' || mb_strlen($title) > 200) $errors[] = 'title is required (max 200 characters)';
if (!in_array($author_type, AUTHOR_TYPES, true)) $errors[] = 'author_type is invalid';
if ($author_name === '' || mb_strlen($author_name) > 100) $errors[] = 'author_name is required (max 100 characters)';
if ($proposed_rule === '') $errors[] = 'proposed_rule is required';
if ($why_required === '') $errors[] = 'why_required is required';
if (!in_array($status, THREAD_STATUSES, true)) $errors[] = 'status is invalid';

if ($errors) {
    json_response(['detail' => $errors], 422);
}

$pdo = agora_db();
$stmt = $pdo->prepare(
    'INSERT INTO threads (title, category, author_type, author_name, status, proposed_rule, why_required, sealed_until, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
// 議論中で始まる議題は封印期間から始める（下書きは議論開始時ではないので封印しない）
$stmt->execute([$title, $category === '' ? null : $category, $author_type, $author_name, $status, $proposed_rule, $why_required,
                $status === 'review' ? new_seal_until() : null, now_iso()]);

$thread_id = (int) $pdo->lastInsertId();
invalidate_page_cache();
json_response(['thread_id' => $thread_id, 'status' => 'created']);
