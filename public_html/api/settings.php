<?php
/**
 * 運営者の設定（オーナー専用。公開のAPI・OpenAPI には載せない）
 *   GET  /api/v1/settings                 通知先メールアドレスなど
 *   POST /api/v1/settings                 {"owner_email": "you@example.com"}（"" で通知を止める）
 *   POST /api/v1/settings/test-mail       通知先にテストメールを送る
 */
require_once __DIR__ . '/../automation_core.php';

require_owner_token();
header('Cache-Control: no-store');
$op = $_GET['op'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($op === '' && $method === 'GET') {
    $stmt = agora_db()->prepare("SELECT value FROM settings WHERE name = 'owner_email'");
    $stmt->execute();
    $saved = $stmt->fetchColumn();
    json_response([
        'owner_email' => owner_email(),
        // どこで設定された値か: console（操作画面）/ config（config.php）/ null（未設定）
        'owner_email_source' => $saved !== false ? ($saved === '' ? null : 'console') : (owner_email() !== null ? 'config' : null),
        'mail_available' => function_exists('mail'),
    ]);
}

if ($op === '' && $method === 'POST') {
    $body = json_body() ?? [];
    if (!is_string($body['owner_email'] ?? null)) {
        json_response(['detail' => ['owner_email must be a string ("" to turn notifications off)']], 422);
    }
    $to = trim($body['owner_email']);
    if ($to !== '' && !valid_owner_email($to)) {
        json_response(['detail' => ['owner_email is not a valid email address']], 422);
    }
    set_owner_email($to);
    json_response(['owner_email' => $to === '' ? null : $to, 'saved' => true]);
}

if ($op === 'test-mail' && $method === 'POST') {
    if (owner_email() === null) {
        json_response(['detail' => 'No notification address is set'], 409);
    }
    $sent = send_owner_mail('[AI共生アゴラ] テストメール',
        "AI共生アゴラの通知のテストです。\n\nこのメールが届いていれば、自動公開・自動採択の予告・議題の提案の通知がこのアドレスに届きます。\n"
        . "送信日時: " . now_iso() . " (UTC)\n");
    json_response(['sent' => $sent], $sent ? 200 : 502);
}

json_response(['detail' => 'Method not allowed'], 405);
