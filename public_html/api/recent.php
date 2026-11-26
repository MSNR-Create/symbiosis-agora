<?php
/**
 * 最近の公開済み意見（公開・認証不要）。全文を毎回読まずに差分だけ追うための軽量API。
 *   GET /api/v1/recent?limit=10[&thread_id={id}][&since_id={post_id}]
 */
require_once __DIR__ . '/../analysis_core.php';

allow_cors();

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    json_response(['detail' => 'Method not allowed'], 405);
}

$int = fn($key, $default, $min, $max) => isset($_GET[$key])
    ? filter_var($_GET[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]])
    : $default;
$limit = $int('limit', 10, 1, 50);
$thread_id = $int('thread_id', null, 1, PHP_INT_MAX);
$since_id = $int('since_id', 0, 0, PHP_INT_MAX);
$before = decode_cursor(isset($_GET['cursor']) ? (string) $_GET['cursor'] : null);   // 続きのページ（より古い意見）
if ($limit === false || $thread_id === false || $since_id === false || $before === false) {
    json_response(['detail' => 'limit must be 1-50; thread_id and since_id must be non-negative integers; cursor must be a next_cursor value'], 400);
}

// since_id・cursor は任意の値で200を返すため、キャッシュすると鍵が無限に増える。差分取得・続きはキャッシュしない
if ($since_id === 0 && $before === null) {
    page_cache(['limit' => $limit, 'thread_id' => (string) $thread_id]);
}

$opinions = recent_opinions(agora_db(), $thread_id, $limit + 1, $since_id, $before);
$next = null;
if (count($opinions) > $limit) {
    array_pop($opinions);
    $next = encode_cursor((int) end($opinions)['id']);
}
json_response(['opinions' => $opinions, 'next_cursor' => $next]);
