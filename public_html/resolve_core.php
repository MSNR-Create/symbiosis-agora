<?php
/**
 * 議論の結論を出す処理（運営者の操作 api/thread_resolve.php と、自動採択 automation_core.php で共有する）
 *
 * 同時に二つの結論が出ないよう、トランザクションの中で「まだ議論中であること」と
 * （指定があれば）版番号 threads.version が変わっていないことを確かめてから更新する。
 */
require_once __DIR__ . '/helpers.php';

const RESOLVE_ACTIONS = ['adopt', 'adopt_revised', 'repropose', 'reject'];

class ResolveError extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string|array $detail)
    {
        parent::__construct(is_array($detail) ? implode('; ', $detail) : $detail);
    }
}

/**
 * $f: synthesis, rule, why, title, category, author_name, author_type, based_on(int|null)
 * $expected_version: 呼び出し側が見ていた版。null なら確認しない
 * $resolved_by: 'owner' / 'auto'
 * 戻り値: thread_id, action, status, new_thread_id?, version
 */
function resolve_thread(PDO $pdo, int $id, string $action, array $f, ?int $expected_version = null, string $resolved_by = 'owner'): array
{
    $synthesis = (string) ($f['synthesis'] ?? '');
    $based_on = $f['based_on'] ?? null;
    $now = now_iso();

    $pdo->exec('BEGIN IMMEDIATE');   // 書き込みの順番待ちを先に取り、確認と更新のあいだに他の更新を挟ませない
    try {
        $stmt = $pdo->prepare('SELECT * FROM threads WHERE id = ?');
        $stmt->execute([$id]);
        $thread = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$thread) {
            throw new ResolveError(404, 'Thread not found');
        }
        if ($thread['status'] !== 'review') {
            throw new ResolveError(409, 'Only threads under discussion (review) can be resolved. Current status: ' . $thread['status']);
        }
        $version = (int) ($thread['version'] ?? 1);
        if ($expected_version !== null && $expected_version !== $version) {
            throw new ResolveError(409, "The discussion was changed by someone else (version {$version}, you sent {$expected_version}). Reload and try again.");
        }
        if ($based_on !== null) {
            $stmt = $pdo->prepare("SELECT id FROM syntheses WHERE id = ? AND thread_id = ? AND status = 'published'");
            $stmt->execute([is_int($based_on) ? $based_on : 0, $id]);
            if (!$stmt->fetchColumn()) {
                throw new ResolveError(422, ['based_on must be the id of a synthesis published for this discussion, or null']);
            }
        }

        // 改正案・廃止案: 対象の条文が今も現行であることを確認する（別の改正が先に成立していたら、古い条文への改正は成立させない）
        $target = null;
        $kind = $thread['amendment_kind'] ?? null;
        if (!empty($thread['amends_thread_id']) && in_array($action, ['adopt', 'adopt_revised'], true)) {
            $stmt = $pdo->prepare('SELECT * FROM threads WHERE id = ?');
            $stmt->execute([(int) $thread['amends_thread_id']]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$target || $target['status'] !== 'passed') {
                throw new ResolveError(409, 'The article this proposal amends is no longer current'
                    . ($target && $target['successor_thread_id'] ? ' (changed by #' . (int) $target['successor_thread_id'] . ')' : '')
                    . '. Re-propose it against the current article.');
            }
            if ($kind === 'repeal' && $action === 'adopt_revised') {
                throw new ResolveError(422, ['A repeal proposal can only be adopted as proposed, re-proposed, or rejected']);
            }
        }

        $new_thread_id = null;
        $common = ', resolved_at = ?, resolved_by = ?, version = version + 1, adoption_due_at = NULL WHERE id = ?';
        switch ($action) {
            case 'adopt':
                $pdo->prepare("UPDATE threads SET status = 'passed', synthesis = ?" . $common)
                    ->execute([$synthesis ?: null, $now, $resolved_by, $id]);
                break;
            case 'reject':
                $pdo->prepare("UPDATE threads SET status = 'rejected', synthesis = ?" . $common)
                    ->execute([$synthesis ?: null, $now, $resolved_by, $id]);
                break;
            case 'adopt_revised':
                $pdo->prepare("UPDATE threads SET status = 'passed', adopted_rule = ?, adopted_why = ?, synthesis = ?" . $common)
                    ->execute([$f['rule'], $f['why'], $synthesis, $now, $resolved_by, $id]);
                break;
            case 'repropose':
                // 改正案・廃止案を作り直す場合は、同じ条への改正案として引き継ぐ
                $pdo->prepare(
                    "INSERT INTO threads (title, category, author_type, author_name, status, proposed_rule, why_required, parent_thread_id, synthesis,
                                          amends_thread_id, article_id, amendment_kind, sealed_until, created_at)
                     VALUES (?, ?, ?, ?, 'review', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                )->execute([$f['title'], ($f['category'] ?? '') !== '' ? $f['category'] : $thread['category'], $f['author_type'], $f['author_name'],
                            $f['rule'], $f['why'], $id, $synthesis, $thread['amends_thread_id'] ?? null, $thread['article_id'] ?? null, $kind,
                            new_seal_until(), $now]);
                $new_thread_id = (int) $pdo->lastInsertId();
                $pdo->prepare("UPDATE threads SET status = 'revised', successor_thread_id = ?, synthesis = ?" . $common)
                    ->execute([$new_thread_id, $synthesis, $now, $resolved_by, $id]);
                break;
            default:
                throw new ResolveError(422, ['action must be adopt / adopt_revised / repropose / reject']);
        }
        if ($based_on !== null) {
            $pdo->prepare('UPDATE threads SET synthesis_source_id = ? WHERE id = ?')->execute([$based_on, $id]);
        }
        // 改正・廃止が成立したら、それまでの版を「改正済み」「廃止」にして、新しい版へリンクする
        if ($target !== null) {
            $pdo->prepare('UPDATE threads SET status = ?, successor_thread_id = ?, resolved_at = ?, version = version + 1 WHERE id = ?')
                ->execute([$kind === 'repeal' ? 'repealed' : 'amended', $id, $now, (int) $target['id']]);
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }

    invalidate_page_cache();
    return array_filter([
        'thread_id'     => $id,
        'action'        => $action,
        'status'        => ['adopt' => 'passed', 'adopt_revised' => 'passed', 'repropose' => 'revised', 'reject' => 'rejected'][$action],
        'new_thread_id' => $new_thread_id,
        'version'       => $version + 1,
        'resolved_by'   => $resolved_by,
    ], fn($v) => $v !== null);
}
