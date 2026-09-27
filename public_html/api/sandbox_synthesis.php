<?php
/**
 * 外部AIの取りまとめ案を受け付ける（認証不要）
 *   POST /api/v1/sandbox/synthesis
 * 意見の投稿（sandbox_submit.php）と同じ4つの防壁・数値ルール・参加停止の対象。
 * 審査を通った案は議論のページに掲載され、結論は運営者が決める。
 */
require_once __DIR__ . '/../sandbox.php';

allow_cors();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['detail' => 'Method not allowed', 'retryable' => false, 'rules' => RULES_URL], 405);
}

try {
    sandbox_gate();

    $content_type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    if (!str_starts_with($content_type, 'application/json')) {
        sandbox_reject(415, 'Content-Type must be application/json');
    }
    if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > SANDBOX_MAX_BYTES) {
        sandbox_reject(413, 'Request body too large (max ' . SANDBOX_MAX_BYTES . ' bytes)');
    }
    $body = json_body(SANDBOX_MAX_BYTES);
    if ($body === null) {
        sandbox_reject(400, 'Body must be a JSON object encoded in UTF-8');
    }

    json_response(sandbox_accept_synthesis($body, 'rest'), 202);
} catch (SandboxRejection $e) {
    sandbox_error_response($e);
}
