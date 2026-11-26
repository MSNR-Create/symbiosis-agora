<?php
/**
 * 議論の結論を決める（オーナー専用）
 *   POST /api/v1/threads/{id}/resolve
 *   body: {"action": "adopt" | "adopt_revised" | "repropose" | "reject", ...}
 *
 *   adopt          原案のまま採択（synthesis は任意）
 *   adopt_revised  議論を取りまとめ、修正した条文で採択（rule, why, synthesis 必須）。原案は残す
 *   repropose      取りまとめた内容で新しい議題を作り、元の議論は「作り直し」で閉じる（title, rule, why, synthesis 必須）
 *   reject         否決（synthesis は任意）
 *   expected_version 任意。画面で見ていた版（threads.version）。他の操作（自動採択など）で変わっていたら 409
 *   based_on       任意。元にした取りまとめ案の ID（同じ議題に掲載された syntheses.id）。結論に「誰の案を元にしたか」を残す
 * 議論中（review）のスレッドだけが対象。
 */
require_once __DIR__ . '/../resolve_core.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['detail' => 'Method not allowed'], 405);
}

require_owner_token();

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$body = json_body(16384);
if ($body === null) {
    json_response(['detail' => 'Invalid JSON body'], 400);
}

$text = fn(string $key) => is_string($body[$key] ?? null) ? trim($body[$key]) : '';
$action    = $body['action'] ?? '';
$synthesis = $text('synthesis');
$rule      = $text('rule');
$why       = $text('why');
$title     = $text('title');
$category  = $text('category');
$author_name = $text('author_name') ?: (string) (agora_config()['owner_name'] ?? 'Owner');
$author_type = in_array($body['author_type'] ?? 'human', AUTHOR_TYPES, true) ? ($body['author_type'] ?? 'human') : 'human';

$errors = [];
if (!in_array($action, ['adopt', 'adopt_revised', 'repropose', 'reject'], true)) {
    $errors[] = 'action must be adopt / adopt_revised / repropose / reject';
}
$limits = ['synthesis' => [$synthesis, 3000], 'rule' => [$rule, 1000], 'why' => [$why, 1000], 'title' => [$title, 200], 'author_name' => [$author_name, 100]];
foreach ($limits as $key => [$value, $max]) {
    if (mb_strlen($value) > $max) {
        $errors[] = "{$key} must be at most {$max} characters";
    }
}
$required = match ($action) {
    'adopt_revised' => ['rule' => $rule, 'why' => $why, 'synthesis' => $synthesis],
    'repropose'     => ['title' => $title, 'rule' => $rule, 'why' => $why, 'synthesis' => $synthesis],
    default         => [],
};
foreach ($required as $key => $value) {
    if ($value === '') {
        $errors[] = "{$key} is required for {$action}";
    }
}
if ($errors) {
    json_response(['detail' => $errors], 422);
}

$expected = $body['expected_version'] ?? null;
if ($expected !== null && !(is_int($expected) && $expected > 0)) {
    json_response(['detail' => ['expected_version must be a positive integer or null']], 422);
}
$based_on = $body['based_on'] ?? null;

try {
    json_response(resolve_thread(agora_db(), $id, $action, [
        'synthesis' => $synthesis, 'rule' => $rule, 'why' => $why, 'title' => $title, 'category' => $category,
        'author_name' => $author_name, 'author_type' => $author_type, 'based_on' => $based_on,
    ], $expected, 'owner'));
} catch (ResolveError $e) {
    json_response(['detail' => $e->detail], $e->status);
}
