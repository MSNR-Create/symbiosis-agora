<?php
/**
 * 自動化の操作
 *   GET  /api/v1/automation                         状態（予定・止めたもの・最近の出来事）。オーナー専用
 *   POST /api/v1/automation/run                     今すぐ1回実行する。オーナー専用
 *   POST /api/v1/threads/{id}/auto-hold             {"hold": true|false} 議題の自動採択を止める／再開する。オーナー専用
 *   GET  /api/v1/automation/stop?kind=&id=&exp=&sig= 通知メールの「止める」リンク（署名つき・期限つき。止める方向の操作だけ）
 *        kind=thread: 議題の自動採択を止める / kind=proposal: 議題の提案の自動公開を止める
 */
require_once __DIR__ . '/../automation_core.php';

$op = $_GET['op'] ?? '';

if ($op === 'stop') {
    // 署名つきリンク。運営トークンを持たないメールからでも、安全側（止める）の操作だけできる
    $kind = (string) ($_GET['kind'] ?? '');
    $id = (int) ($_GET['id'] ?? 0);
    $exp = (int) ($_GET['exp'] ?? 0);
    $sig = (string) ($_GET['sig'] ?? '');
    send_security_headers();
    header('Content-Type: text/html; charset=utf-8');
    header('X-Robots-Tag: noindex, nofollow');
    $valid = in_array($kind, ['thread', 'proposal'], true) && $exp >= time() && hash_equals(stop_signature($kind, $id, $exp), $sig);
    if (!$valid) {
        http_response_code(403);
        exit('<!doctype html><meta charset="utf-8"><title>無効なリンク</title><p>リンクが無効か、期限が切れています。操作画面の採択タブから止めてください。</p>');
    }
    if ($kind === 'proposal') {
        $done = set_submission_hold('proposal_submissions', $id, true);
        $msg = $done ? "議題の提案（受付P#{$id}）の自動公開を止めました。操作画面の審査タブで公開・却下を決めてください。"
                     : "議題の提案（受付P#{$id}）は審査待ちではないため、止められませんでした（すでに公開・却下されたか、止めてあります）。";
    } else {
        $done = set_thread_auto_hold($id, true);
        $msg = $done ? "議題 #{$id} の自動採択を止めました。あなたが結論を出すまで、自動では成立しません。"
                     : "議題 #{$id} は議論中ではないため、止められませんでした（すでに結論が出ている可能性があります）。";
    }
    exit('<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>自動採択</title><p>' . e($msg) . '</p>');
}

require_owner_token();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($op === '' && $method === 'GET') {
    json_response(automation_status());
}
if ($op === 'run' && $method === 'POST') {
    json_response(run_automation());
}
if ($op === 'hold' && $method === 'POST') {
    $body = json_body() ?? [];
    if (!is_bool($body['hold'] ?? null)) {
        json_response(['detail' => ['hold must be true or false']], 422);
    }
    $id = (int) ($_GET['id'] ?? 0);
    if (!set_thread_auto_hold($id, $body['hold'])) {
        json_response(['detail' => 'Thread not found or not under discussion'], 404);
    }
    json_response(['thread_id' => $id, 'auto_hold' => $body['hold']]);
}
json_response(['detail' => 'Method not allowed'], 405);
