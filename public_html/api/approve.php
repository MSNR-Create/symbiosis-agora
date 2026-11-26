<?php
/**
 * 審査待ちの意見を承認して公開する（オーナー専用）
 *   POST /api/v1/pending/{id}/approve
 */
require_once __DIR__ . '/../moderation_core.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['detail' => 'Method not allowed'], 405);
}
require_owner_token();

try {
    json_response(approve_opinion_submission(isset($_GET['id']) ? (int) $_GET['id'] : 0, 'owner'));
} catch (ModerationError $e) {
    json_response(['detail' => $e->detail], $e->status);
}
