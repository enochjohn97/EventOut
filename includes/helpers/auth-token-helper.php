<?php
/** Keep up to five independent active 30-day access sessions per account. */
if (!function_exists('pruneRecentAccessTokens')) {
    function pruneRecentAccessTokens(PDO $pdo, int $authId, int $keep = 5): void
    {
        $keep = max(1, min(10, $keep));
        $stmt = $pdo->prepare("SELECT id FROM auth_tokens
            WHERE auth_id = ? AND type = 'access' AND COALESCE(revoked, 0) = 0
              AND expires_at > NOW()
            ORDER BY created_at DESC, id DESC LIMIT {$keep}");
        $stmt->execute([$authId]);
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if ($ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $delete = $pdo->prepare("DELETE FROM auth_tokens
                WHERE auth_id = ? AND type = 'access'
                  AND (COALESCE(revoked, 0) <> 0 OR expires_at <= NOW() OR id NOT IN ({$marks}))");
            $delete->execute(array_merge([$authId], $ids));
        } else {
            $pdo->prepare("DELETE FROM auth_tokens WHERE auth_id = ? AND type = 'access'")->execute([$authId]);
        }
    }
}
