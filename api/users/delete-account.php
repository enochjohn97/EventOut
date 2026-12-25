<?php
/**
 * Privacy-safe attendee account deletion.
 * The account/profile are anonymised and access disabled. Ticket, payment,
 * order and refund records remain linked to a non-identifying profile so entry,
 * refunds, disputes and statutory record keeping are not broken.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/middleware/auth.php';
require_once __DIR__ . '/../../includes/helpers/apple-auth-helper.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['POST', 'DELETE'], true)) {
    http_response_code(405);
    header('Allow: POST, DELETE');
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}
$userId = checkAuth('user');
$authId = function_exists('getAuthId') ? getAuthId() : ($_SESSION['auth_id'] ?? null);
if (!$userId || !$authId) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in again and retry.']);
    exit;
}
try {
    $pdo = getPDO();
    $accountStmt = $pdo->prepare("SELECT id, auth_provider, metadata, deleted_at FROM auth_accounts WHERE id = ? AND role = 'user' LIMIT 1");
    $accountStmt->execute([(int) $authId]);
    $account = $accountStmt->fetch(PDO::FETCH_ASSOC);
    if (!$account || !empty($account['deleted_at'])) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Account not found or already deleted.']);
        exit;
    }
    $profileStmt = $pdo->prepare("SELECT profile_pic FROM users WHERE id = ? AND user_auth_id = ? LIMIT 1");
    $profileStmt->execute([(int) $userId, (int) $authId]);
    $profilePic = $profileStmt->fetchColumn();
    if ($profilePic === false) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Account profile not found.']);
        exit;
    }

    $meta = [];
    if (is_string($account['metadata'] ?? null) && $account['metadata'] !== '') {
        $decoded = json_decode($account['metadata'], true);
        if (is_array($decoded)) $meta = $decoded;
    }
    $requestData = json_decode(file_get_contents('php://input'), true);
    if (!is_array($requestData)) $requestData = $_POST;
    $freshAppleCode = trim((string) ($requestData['authorization_code'] ?? $requestData['authorizationCode'] ?? ''));

    $appleLinked = ($account['auth_provider'] ?? '') === 'apple' || !empty($meta['apple_sub']);
    if ($appleLinked) {
        $appleClientId = !empty($meta['apple_client_id']) ? (string) $meta['apple_client_id'] : null;
        $appleRevoked = false;
        if (!empty($meta['apple_refresh_token'])) {
            $appleRevoked = revokeAppleToken((string) $meta['apple_refresh_token'], 'refresh_token', $appleClientId);
        }
        if (!$appleRevoked && !empty($meta['apple_access_token'])) {
            $appleRevoked = revokeAppleToken((string) $meta['apple_access_token'], 'access_token', $appleClientId);
        }
        if (!$appleRevoked && $freshAppleCode !== '') {
            $freshTokens = exchangeAppleAuthorizationCode($freshAppleCode, $appleClientId ?: 'com.eventoutmobile');
            if (is_array($freshTokens)) {
                if (!empty($freshTokens['refresh_token'])) {
                    $appleRevoked = revokeAppleToken((string) $freshTokens['refresh_token'], 'refresh_token', $appleClientId);
                }
                if (!$appleRevoked && !empty($freshTokens['access_token'])) {
                    $appleRevoked = revokeAppleToken((string) $freshTokens['access_token'], 'access_token', $appleClientId);
                }
            }
        }
        if (!$appleRevoked) {
            error_log('[Delete User Account] Apple revocation unavailable for auth ID ' . (int) $authId . '.');
            if ($freshAppleCode === '') {
                http_response_code(409);
                echo json_encode([
                    'success' => false,
                    'requires_apple_reauth' => true,
                    'message' => 'Please confirm your Apple sign-in to finish deleting your account.'
                ]);
            } else {
                http_response_code(503);
                echo json_encode(['success' => false, 'message' => 'We could not disconnect Sign in with Apple. Your account is unchanged. Please try again later or contact support.']);
            }
            exit;
        }
    }

    $pdo->beginTransaction();
    $lock = $pdo->prepare("SELECT id FROM auth_accounts WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
    $lock->execute([(int) $authId]);
    if (!$lock->fetchColumn()) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Account not found or already deleted.']);
        exit;
    }
    $deletedEmail = 'deleted+' . (int) $authId . '@deleted.eventout.invalid';
    $deletedUsername = 'deleted_' . (int) $authId;
    $pdo->prepare("UPDATE auth_accounts SET email = ?, username = ?, password = NULL, auth_provider = 'local', provider_id = NULL, metadata = NULL, is_active = 0, is_online = 0, last_seen = NULL, deleted_at = NOW(), updated_at = NOW() WHERE id = ?")
        ->execute([$deletedEmail, $deletedUsername, (int) $authId]);
    $pdo->prepare("UPDATE users SET name = 'Deleted user', phone = NULL, dob = NULL, gender = NULL, address = NULL, city = NULL, state = NULL, country = NULL, kyc_status = 'unverified', smile_id_result_text = NULL, kyc_document_name = NULL, profile_pic = NULL, metadata = NULL, status = 'offline', deleted_at = NOW(), updated_at = NOW() WHERE id = ? AND user_auth_id = ?")
        ->execute([(int) $userId, (int) $authId]);

    // Orders must remain auditable, but the attendee's direct contact/name
    // fields are not needed once their profile has been anonymised.
    $pdo->prepare("UPDATE orders
        SET metadata = JSON_SET(
            JSON_REMOVE(metadata,
                '$.contact_info.email', '$.contact_info.fname',
                '$.contact_info.lname', '$.contact_info.phone'
            ),
            '$.user_name', 'Deleted user'
        ), updated_at = NOW()
        WHERE user_id = ? AND metadata IS NOT NULL")
        ->execute([(int) $userId]);

    // Remove credentials, device identifiers and transient personal data.
    // Preserve ticket/payment/order/refund records for legitimate obligations.
    foreach ([
        ['DELETE FROM auth_tokens WHERE auth_id = ?', (int) $authId],
        ['DELETE FROM device_push_tokens WHERE auth_id = ?', (int) $authId],
        ['DELETE FROM favorites WHERE user_id = ?', (int) $userId],
        ['DELETE FROM notifications WHERE recipient_auth_id = ?', (int) $authId],
        ['DELETE FROM chat_participants WHERE auth_id = ?', (int) $authId],
        ['DELETE FROM chat_messages WHERE sender_auth_id = ?', (int) $authId],
        ['DELETE FROM payment_otps WHERE user_id = ?', (int) $userId],
        ['DELETE FROM user_temporary_recipients WHERE creator_user_id = ?', (int) $userId]
    ] as [$sql, $id]) {
        $pdo->prepare($sql)->execute([$id]);
    }
    $pdo->commit();

    if (is_string($profilePic) && preg_match('#^/uploads/profiles/#', $profilePic)) {
        $oldFile = __DIR__ . '/../../' . ltrim($profilePic, '/');
        if (is_file($oldFile)) @unlink($oldFile);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }
    echo json_encode(['success' => true, 'message' => 'Your account has been deleted. Ticket, payment and refund records required for entry, refunds, disputes or legal obligations are retained in anonymised form.']);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Delete User Account Error] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'We could not delete your account right now. Please try again or contact support.']);
}
