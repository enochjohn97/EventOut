<?php

/**
 * Delete User Account API (App Store Guideline 5.1.1(v))
 *
 * Permanently deletes the authenticated attendee's auth_account (cascading to
 * users, auth_tokens, favorites, etc.). When the account is linked to Sign in
 * with Apple, revokes the stored Apple refresh/access token via Apple's
 * /auth/revoke REST endpoint first.
 */

header('Content-Type: application/json');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/middleware/auth.php';
require_once __DIR__ . '/../../includes/helpers/apple-auth-helper.php';

$user_id = checkAuth('user');
$auth_id = getAuthId();

if (!$auth_id) {
    $stmt = $pdo->prepare("SELECT user_auth_id FROM users WHERE id = ? LIMIT 1");
    $stmt->execute([$user_id]);
    $auth_id = $stmt->fetchColumn();
}

if ($_SERVER['REQUEST_METHOD'] !== 'DELETE' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

if (!$auth_id) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Account not found.']);
    exit;
}

try {
    $pdo = getPDO();

    $acctStmt = $pdo->prepare("SELECT id, auth_provider, provider_id, metadata FROM auth_accounts WHERE id = ? LIMIT 1");
    $acctStmt->execute([$auth_id]);
    $account = $acctStmt->fetch(PDO::FETCH_ASSOC);

    if (!$account) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Account not found or already deleted.']);
        exit;
    }

    $profileStmt = $pdo->prepare("SELECT profile_pic FROM users WHERE user_auth_id = ? LIMIT 1");
    $profileStmt->execute([$auth_id]);
    $profilePic = $profileStmt->fetchColumn();

    // Revoke Apple tokens before removing the account record (Guideline 5.1.1(v)).
    $meta = [];
    if (!empty($account['metadata']) && is_string($account['metadata'])) {
        $decoded = json_decode($account['metadata'], true);
        if (is_array($decoded)) {
            $meta = $decoded;
        }
    }
    $appleClientId = !empty($meta['apple_client_id']) ? (string) $meta['apple_client_id'] : null;
    $appleLinked = ($account['auth_provider'] ?? '') === 'apple' || !empty($meta['apple_sub']);
    if (!empty($meta['apple_refresh_token'])) {
        $appleRevoked = revokeAppleToken((string) $meta['apple_refresh_token'], 'refresh_token', $appleClientId);
    } else {
        $appleRevoked = false;
    }
    if (!$appleRevoked && !empty($meta['apple_access_token'])) {
        $appleRevoked = revokeAppleToken((string) $meta['apple_access_token'], 'access_token', $appleClientId);
    }
    if ($appleLinked && !$appleRevoked) {
        error_log('[Delete User Account] Apple token revocation failed or no revocable Apple token is stored for auth ID ' . $auth_id . '.');
        http_response_code(503);
        echo json_encode([
            'success' => false,
            'message' => 'Apple Sign-In could not be revoked, so your account was not deleted. Please try again later or contact support.',
        ]);
        exit;
    }

    $pdo->beginTransaction();
    $deleteStmt = $pdo->prepare("DELETE FROM auth_accounts WHERE id = ?");
    $deleteStmt->execute([$auth_id]);

    if ($deleteStmt->rowCount() > 0) {
        $pdo->commit();

        if (!empty($profilePic) && preg_match('#^/uploads/profiles/#', (string) $profilePic)) {
            $oldFile = __DIR__ . '/../../' . ltrim((string) $profilePic, '/');
            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
            session_destroy();
        }

        echo json_encode([
            'success' => true,
            'message' => 'Account deleted successfully.',
        ]);
    } else {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'message' => 'Account not found or already deleted.',
        ]);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("[Delete User Account Error] " . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error while deleting account.']);
}
