<?php
/**
 * 審査待ちの意見を却下する・自動公開を止める／戻す（オーナー専用）
 *   POST /api/v1/pending/{id}/reject
 *   POST /api/v1/pending/{id}/hold    自動公開を止める（運営者が判断するまで待合室に残す）
 *   POST /api/v1/pending/{id}/release 止めたものを自動公開の対象に戻す
 */
require_once __DIR__ . '/../moderation_core.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['detail' => 'Method not allowed'], 405);
}
require_owner_token();

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$action = $_GET['action'] ?? 'reject';
$ok = match ($action) {
    'reject'  => reject_submission('submissions', $id, 'owner'),
    'hold'    => set_submission_hold('submissions', $id, true),
    'release' => set_submission_hold('submissions', $id, false),
    default   => json_response(['detail' => 'action must be reject / hold / release'], 400),
};
if (!$ok) {
    json_response(['detail' => 'Pending submission not found'], 404);
}
json_response(['submission_id' => $id, 'status' => ['reject' => 'rejected', 'hold' => 'held', 'release' => 'pending'][$action]]);
