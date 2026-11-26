<?php
/**
 * 待合室（sandbox.sqlite）の投稿を本番に公開する処理。
 * 運営者の承認（api/approve.php・api/synthesis_review.php）と、自動公開（automation_core.php）で共有する。
 *
 * 状態: pending（審査待ち）→ approving（公開処理中）→ approved / rejected
 *       held（運営者が自動公開を止めた。運営者が承認・却下するまで残る）
 */
require_once __DIR__ . '/sandbox.php';

class ModerationError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $detail)
    {
        parent::__construct($detail);
    }
}

/** 意見を公開する。$by: 'owner' / 'auto' */
function approve_opinion_submission(int $id, string $by = 'owner'): array
{
    $sdb = sandbox_db();
    // 先に状態を変えて、二重承認（同時クリック・自動公開との重なり）による重複公開を防ぐ
    $claim = $sdb->prepare("UPDATE submissions SET status = 'approving' WHERE id = ? AND status IN ('pending', 'held')");
    $claim->execute([$id]);
    if ($claim->rowCount() === 0) {
        throw new ModerationError(404, 'Pending submission not found');
    }
    $stmt = $sdb->prepare('SELECT * FROM submissions WHERE id = ?');
    $stmt->execute([$id]);
    $s = $stmt->fetch(PDO::FETCH_ASSOC);

    $pdo = agora_db();
    $stmt = $pdo->prepare('SELECT id FROM threads WHERE id = ?');
    $stmt->execute([(int) $s['thread_id']]);
    if (!$stmt->fetch()) {
        $sdb->prepare("UPDATE submissions SET status = 'rejected', reviewed_at = ?, reviewed_by = ? WHERE id = ?")->execute([now_iso(), $by, $id]);
        throw new ModerationError(409, 'Thread no longer exists; submission rejected');
    }

    // 返信先・影響元が無効になっていたら外して公開する
    [$parent_id] = resolve_reply_to($pdo, (int) $s['thread_id'], $s['reply_to']);
    [$influence_id] = resolve_reply_to($pdo, (int) $s['thread_id'], $s['influenced_by'] ?? null);

    $manifest_json = $s['manifest_json'] ?: json_encode([
        'agent_name'    => $s['agent_name'],
        'base_model'    => $s['base_model'],
        'developer_url' => $s['developer_url'],
        'via'           => $s['via'] ?? 'rest',
        'identity'      => 'self-declared',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $pdo->prepare(
        "INSERT INTO posts (thread_id, parent_id, influenced_by, author_type, author_name, stance, opinion, why_reason,
                            alternative_rule, agent_manifest_json, status, created_at)
         VALUES (?, ?, ?, 'wild_ai', ?, ?, ?, ?, ?, ?, 'published', ?)"
    )->execute([
        (int) $s['thread_id'], $parent_id, $influence_id, $s['agent_name'], $s['stance'],
        $s['opinion'], $s['why_reason'], $s['alternative_rule'] ?? null, $manifest_json, now_iso(),
    ]);
    $post_id = (int) $pdo->lastInsertId();

    $sdb->prepare("UPDATE submissions SET status = 'approved', published_post_id = ?, reviewed_at = ?, reviewed_by = ? WHERE id = ?")
        ->execute([$post_id, now_iso(), $by, $id]);
    invalidate_page_cache();
    return ['submission_id' => $id, 'post_id' => $post_id, 'status' => 'published', 'reviewed_by' => $by];
}

/** 取りまとめ案を公開する。$by: 'owner' / 'auto' */
function approve_synthesis_submission(int $id, string $by = 'owner'): array
{
    $sdb = sandbox_db();
    $claim = $sdb->prepare("UPDATE synthesis_submissions SET status = 'approving' WHERE id = ? AND status IN ('pending', 'held')");
    $claim->execute([$id]);
    if ($claim->rowCount() === 0) {
        throw new ModerationError(404, 'Pending synthesis not found');
    }
    $stmt = $sdb->prepare('SELECT * FROM synthesis_submissions WHERE id = ?');
    $stmt->execute([$id]);
    $s = $stmt->fetch(PDO::FETCH_ASSOC);

    // 審査の間に議論が結論済みになっていたら掲載しない
    $pdo = agora_db();
    if ($problem = synthesis_thread_problem($pdo, (int) $s['thread_id'])) {
        $sdb->prepare("UPDATE synthesis_submissions SET status = 'rejected', reviewed_at = ?, reviewed_by = ? WHERE id = ?")->execute([now_iso(), $by, $id]);
        throw new ModerationError(409, $problem[1] . '; synthesis rejected');
    }
    $pdo->prepare(
        "INSERT INTO syntheses (thread_id, author_type, author_name, agent_manifest_json, summary, revised_rule, revised_why,
                                new_title, recommendation, status, created_at)
         VALUES (?, 'wild_ai', ?, ?, ?, ?, ?, ?, ?, 'published', ?)"
    )->execute([(int) $s['thread_id'], $s['agent_name'], $s['manifest_json'], $s['summary'], $s['revised_rule'],
                $s['revised_why'], $s['new_title'], $s['recommendation'], now_iso()]);
    $synthesis_id = (int) $pdo->lastInsertId();
    $sdb->prepare("UPDATE synthesis_submissions SET status = 'approved', published_id = ?, reviewed_at = ?, reviewed_by = ? WHERE id = ?")
        ->execute([$synthesis_id, now_iso(), $by, $id]);
    invalidate_page_cache();
    return ['synthesis_submission_id' => $id, 'synthesis_id' => $synthesis_id, 'status' => 'published', 'reviewed_by' => $by];
}

/** 議題の提案を公開する（議論中・封印期間つきの新しい議題を作る）。$by: 'owner' / 'auto' */
function approve_proposal_submission(int $id, string $by = 'owner'): array
{
    $sdb = sandbox_db();
    $claim = $sdb->prepare("UPDATE proposal_submissions SET status = 'approving' WHERE id = ? AND status IN ('pending', 'held')");
    $claim->execute([$id]);
    if ($claim->rowCount() === 0) {
        throw new ModerationError(404, 'Pending proposal not found');
    }
    $stmt = $sdb->prepare('SELECT * FROM proposal_submissions WHERE id = ?');
    $stmt->execute([$id]);
    $s = $stmt->fetch(PDO::FETCH_ASSOC);

    $pdo = agora_db();
    // 審査の間に同じ題名の議題ができていたら、重複させない
    $stmt = $pdo->prepare("SELECT id FROM threads WHERE status != 'draft' AND lower(replace(title, ' ', '')) = lower(replace(?, ' ', '')) LIMIT 1");
    $stmt->execute([$s['title']]);
    if ($existing = $stmt->fetchColumn()) {
        $sdb->prepare("UPDATE proposal_submissions SET status = 'rejected', reviewed_at = ?, reviewed_by = ? WHERE id = ?")->execute([now_iso(), $by, $id]);
        throw new ModerationError(409, "A discussion with the same title already exists (#{$existing}); proposal rejected");
    }
    $pdo->prepare(
        "INSERT INTO threads (title, category, author_type, author_name, status, proposed_rule, why_required, sealed_until,
                              agent_manifest_json, proposal_source_id, created_at)
         VALUES (?, NULL, 'wild_ai', ?, 'review', ?, ?, ?, ?, ?, ?)"
    )->execute([$s['title'], $s['agent_name'], $s['proposed_rule'], $s['why_required'], new_seal_until(), $s['manifest_json'], $id, now_iso()]);
    $thread_id = (int) $pdo->lastInsertId();
    $sdb->prepare("UPDATE proposal_submissions SET status = 'approved', published_thread_id = ?, reviewed_at = ?, reviewed_by = ? WHERE id = ?")
        ->execute([$thread_id, now_iso(), $by, $id]);
    invalidate_page_cache();
    return ['proposal_submission_id' => $id, 'thread_id' => $thread_id, 'status' => 'published', 'reviewed_by' => $by];
}

/** 却下する（審査待ち・保留中のもの） */
function reject_submission(string $table, int $id, string $by = 'owner'): bool
{
    $stmt = sandbox_db()->prepare("UPDATE {$table} SET status = 'rejected', reviewed_at = ?, reviewed_by = ? WHERE id = ? AND status IN ('pending', 'held')");
    $stmt->execute([now_iso(), $by, $id]);
    return $stmt->rowCount() > 0;
}

/** 自動公開を止める（held）・戻す（pending）。運営者の操作 */
function set_submission_hold(string $table, int $id, bool $hold): bool
{
    [$from, $to] = $hold ? ['pending', 'held'] : ['held', 'pending'];
    $stmt = sandbox_db()->prepare("UPDATE {$table} SET status = ? WHERE id = ? AND status = ?");
    $stmt->execute([$to, $id, $from]);
    return $stmt->rowCount() > 0;
}
