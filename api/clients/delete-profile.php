<?php
/**
 * Privacy-safe organiser account deletion.
 *
 * The organiser's login/profile information is anonymised and access tokens
 * are revoked. Events, orders, tickets, payment and refund records are retained
 * because they may be required for fulfilment, disputes, refunds and statutory
 * record keeping. Keeping the client row preserves its foreign-key identity.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/middleware/auth.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['POST', 'DELETE'], true)) {
    http_response_code(405);
    header('Allow: POST, DELETE');
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$profileId = checkAuth('client');
$authId = function_exists('getAuthId') ? getAuthId() : ($_SESSION['auth_id'] ?? null);
if (!$profileId || !$authId) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in again and retry.']);
    exit;
}

try {
    $pdo = getPDO();
    $pdo->beginTransaction();

    $accountStmt = $pdo->prepare(
        "SELECT id, email, deleted_at FROM auth_accounts WHERE id = ? AND role = 'client' FOR UPDATE"
    );
    $accountStmt->execute([(int) $authId]);
    $account = $accountStmt->fetch(PDO::FETCH_ASSOC);

    $clientStmt = $pdo->prepare(
        "SELECT id, profile_pic, kyc_nin_file, kyc_bvn_file, kyc_voter_card_file,
                kyc_driver_license_file, kyc_cac_file
         FROM clients WHERE id = ? AND client_auth_id = ? FOR UPDATE"
    );
    $clientStmt->execute([(int) $profileId, (int) $authId]);
    $client = $clientStmt->fetch(PDO::FETCH_ASSOC);

    if (!$account || !$client || !empty($account['deleted_at'])) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Account not found or already deleted.']);
        exit;
    }

    $deletedEmail = 'deleted+' . (int) $authId . '@deleted.eventout.invalid';
    $deletedUsername = 'deleted_' . (int) $authId;

    // Keep auth_accounts and clients rows to preserve FK links to historical
    // events/orders. Disable access and remove identifying/authentication data.
    $pdo->prepare(
        "UPDATE auth_accounts
         SET email = ?, username = ?, password = NULL, auth_provider = 'local',
             provider_id = NULL, metadata = NULL, is_active = 0, is_online = 0,
             last_seen = NULL, deleted_at = NOW(), updated_at = NOW()
         WHERE id = ?"
    )->execute([$deletedEmail, $deletedUsername, (int) $authId]);

    $pdo->prepare(
        "UPDATE clients SET
            business_name = 'Deleted organiser', name = 'Deleted account',
            email = NULL, phone = NULL, job_title = NULL, company = NULL,
            dob = NULL, gender = NULL, address = NULL, city = NULL,
            state = NULL, country = NULL, profile_pic = NULL,
            kyc_nin_file = NULL, kyc_bvn = NULL, kyc_bvn_file = NULL,
            kyc_voter_card_file = NULL, kyc_driver_license_file = NULL,
            kyc_cac_file = NULL, settlement_bank_name = NULL,
            settlement_bank_code = NULL, settlement_account_number = NULL,
            settlement_account_name = NULL, paystack_connection_status = 'disconnected',
            paystack_merchant_id = NULL, paystack_auth_token = NULL,
            paystack_public_key = NULL, paystack_connected_at = NULL,
            paystack_last_sync_at = NULL, subaccount_code = NULL,
            verification_status = 'rejected', settlement_verification_status = 'failed',
            admin_status = 'suspended', status = 'offline', metadata = NULL,
            deleted_at = NOW(), updated_at = NOW()
         WHERE id = ? AND client_auth_id = ?"
    )->execute([(int) $profileId, (int) $authId]);

    // Revoke every login and remove device/session data. Financial, ticket,
    // event and refund rows are deliberately not deleted.
    foreach ([
        'DELETE FROM auth_tokens WHERE auth_id = ?',
        'DELETE FROM device_push_tokens WHERE auth_id = ?',
        'DELETE FROM notifications WHERE recipient_auth_id = ?',
        'DELETE FROM chat_participants WHERE auth_id = ?',
        'DELETE FROM chat_messages WHERE sender_auth_id = ?',
        'DELETE FROM sms_logs WHERE auth_id = ?'
    ] as $sql) {
        $pdo->prepare($sql)->execute([(int) $authId]);
    }

    $pdo->commit();

    // Remove only the organiser's profile/KYC files. Event media and ticket
    // assets are retained so existing listings and issued tickets still work.
    $uploadRoot = realpath(__DIR__ . '/../../uploads');
    if ($uploadRoot) {
        foreach ([
            $client['profile_pic'] ?? null, $client['kyc_nin_file'] ?? null,
            $client['kyc_bvn_file'] ?? null, $client['kyc_voter_card_file'] ?? null,
            $client['kyc_driver_license_file'] ?? null, $client['kyc_cac_file'] ?? null
        ] as $relative) {
            if (!is_string($relative) || $relative === '') continue;
            $candidate = realpath(__DIR__ . '/../../' . ltrim($relative, '/'));
            if ($candidate && str_starts_with($candidate, $uploadRoot . DIRECTORY_SEPARATOR) && is_file($candidate)) {
                @unlink($candidate);
            }
        }
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION = [];
        session_destroy();
    }

    echo json_encode([
        'success' => true,
        'message' => 'Your organiser account has been deleted. Events, tickets and transaction records that must be retained for attendees, refunds, disputes or legal obligations remain available in anonymised form.'
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    error_log('[Delete Client Profile] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'We could not delete your account right now. Please try again or contact support.']);
}
