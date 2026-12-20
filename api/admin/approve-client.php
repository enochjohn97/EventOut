<?php

/**
 * Approve / Decline Client API
 * Supports optional admin notes stored to DB and included in client notification.
 */

header('Content-Type: application/json');
require_once '../../config/database.php';
require_once '../../includes/middleware/auth.php';
require_once '../../includes/helpers/client-onboarding.php';

// Unified admin middleware (consistent with other admin APIs)
$admin_id = checkAuth('admin');

$data = json_decode(file_get_contents('php://input'), true);
$client_id   = $data['client_id'] ?? null;
$status      = $data['status'] ?? null;      // 1 = approve, 0 = decline
$admin_notes = trim($data['admin_notes'] ?? '');

// SECURITY: admin notes are echoed into client notification emails and the
// client dashboard — strip tags + cap length to prevent HTML injection.
$admin_notes = mb_substr(strip_tags($admin_notes), 0, 500);

if (!$client_id || !in_array($status, [0, 1], true)) {
    echo json_encode(['success' => false, 'message' => 'Invalid parameters. Need client_id and status (0 or 1).']);
    exit;
}

try {
    $verification_status = $status ? 'verified' : 'rejected';

    // A new client must complete the profile and identity KYC before admin approval.
    if ($status) {
        $onboardingStmt = $pdo->prepare("SELECT id, admin_status, verification_status FROM clients WHERE id = ? AND deleted_at IS NULL");
        $onboardingStmt->execute([$client_id]);
        $onboardingClientId = $onboardingStmt->fetchColumn();
        if (!$onboardingClientId) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Client not found or has been deleted.']);
            exit;
        }
        $onboardingRow = $pdo->prepare("SELECT admin_status, verification_status FROM clients WHERE id = ? LIMIT 1");
        $onboardingRow->execute([$onboardingClientId]);
        $priorApproval = $onboardingRow->fetch(PDO::FETCH_ASSOC) ?: [];
        $alreadyApproved = ($priorApproval['admin_status'] ?? '') === 'approved'
            && ($priorApproval['verification_status'] ?? '') === 'verified';
        $onboarding = getClientOnboardingStatus($pdo, (int) $onboardingClientId);
        if (!$alreadyApproved && (!$onboarding['profile_complete'] || !$onboarding['kyc_complete'])) {
            http_response_code(422);
            echo json_encode([
                'success' => false,
                'code' => 'CLIENT_PROFILE_KYC_INCOMPLETE',
                'message' => 'Cannot approve this client until the profile and KYC requirements are complete.',
                'onboarding' => $onboarding,
            ]);
            exit;
        }
    }

    // 1. If approving, check that client has Paystack connected (v2 model) or has a valid secret key
    if ($status) {
        $checkPaymentStmt = $pdo->prepare("
            SELECT c.paystack_connection_status, c.paystack_auth_token, c.name, c.business_name, c.client_auth_id, a.email
            FROM clients c
            JOIN auth_accounts a ON c.client_auth_id = a.id
            WHERE c.id = ? AND c.deleted_at IS NULL
        ");
        $checkPaymentStmt->execute([$client_id]);
        $paymentInfo = $checkPaymentStmt->fetch(PDO::FETCH_ASSOC);

        if (!$paymentInfo) {
            echo json_encode([
                'success' => false,
                'message' => 'Client not found or has been deleted.'
            ]);
            exit;
        }

        // Ensure Paystack Connect is active OR a valid secret key is provided before approving
        $isConnected = ($paymentInfo['paystack_connection_status'] ?? 'disconnected') === 'connected';
        $hasSecretKey = !empty($paymentInfo['paystack_auth_token']);
        
        if (!$isConnected && !$hasSecretKey) {
            echo json_encode([
                'success' => false,
                'message' => 'Cannot approve: Client has not connected their Paystack account or no valid Paystack Secret Key was found.'
            ]);
            exit;
        }
    }

    // 2. Update verification_status, admin_status and persist admin_notes
    $admin_status_value = $status ? 'approved' : 'rejected';
    $stmt = $pdo->prepare("
        UPDATE clients 
        SET verification_status = ?, admin_status = ?, admin_notes = ?, updated_at = NOW() 
        WHERE id = ?
    ");
    $stmt->execute([$verification_status, $admin_status_value, $admin_notes ?: null, $client_id]);

    $stmtStatusCheck = $pdo->prepare("SELECT verification_status FROM clients WHERE id = ?");
    $stmtStatusCheck->execute([$client_id]);
    $current_status = $stmtStatusCheck->fetchColumn();

    if ($stmt->rowCount() > 0 || $current_status === $verification_status) {
        $status_text = $status ? 'Approved' : 'Declined';

        // Send notification to client with decision + notes
        require_once '../utils/notification-helper.php';
        require_once '../../includes/helpers/email-helper.php';

        $clientStmt = $pdo->prepare("SELECT c.id, c.client_auth_id, c.name, c.business_name, a.email FROM clients c JOIN auth_accounts a ON c.client_auth_id = a.id WHERE c.id = ?");
        $clientStmt->execute([$client_id]);
        $client = $clientStmt->fetch();

        if ($client) {
            $display_name = $client['business_name'] ?: $client['name'];
            $recipient_auth_id = $client['client_auth_id'];
            $admin_auth_id = getAuthId();

            if ($status) {
                $msg = "🎉 Congratulations, {$display_name}! Your Event Planner account has been verified and approved. You can now create unlimited events and receive payments from ticket sales.";
                $type = 'account_approved';
            } else {
                $msg = "Your Event Planner account verification has been declined.";
                if (!empty($admin_notes)) {
                    $msg .= " Reason: {$admin_notes}";
                } else {
                    $msg .= " Please ensure your profile details (NIN, BVN, and bank account) are complete and accurate, then contact support for re-review.";
                }
                $type = 'account_declined';
            }

            // Create HTML message for Email (with EventOut brand header/logo)
            $brandHeaderHtml = EmailHelper::brandEmailHeaderHtml('20px');
            $msg_html = "
            <div style='font-family: Arial, sans-serif; color: #333; line-height: 1.6; max-width: 600px; margin: 0 auto; padding: 20px; border: 1px solid #f1f5f9; border-radius: 8px; background: #ffffff;'>
                {$brandHeaderHtml}
                <div style='margin-bottom: 20px; font-size: 15px;'>
                    <p style='margin-top: 0;'>{$msg}</p>
                </div>
                <div style='border-top: 1px solid #eaeaea; margin: 30px 0 20px;'></div>
                <table width='100%' cellpadding='0' cellspacing='0' style='margin-bottom: 30px;'>
                    <tr>
                        <td width='50%' style='vertical-align: top; font-size: 14px; color: #555;'>
                            Kind regards,<br>
                            <a href='#' style='color: #3b82f6; text-decoration: none;'>EventOut</a>
                        </td>
                        <td width='50%' style='vertical-align: top; text-align: right; font-size: 14px; color: #555;'>
                            Have any questions?<br>
                            <a href='mailto:attoneex@gmail.com' style='color: #3b82f6; text-decoration: none;'>Contact support</a>
                        </td>
                    </tr>
                </table>
                <div style='font-size: 10px; color: #999; line-height: 1.5; text-align: justify;'>
                    <p>Legal Information. EventOut is a company providing event management and ticketing solutions. Services are provided in accordance with our terms and conditions.</p>
                    <p>Notice to the recipient. This message and any attachments are confidential and intended only for the use of the addressee(s) herein. If you are not the intended recipient, please notify the sender immediately and delete the original message.</p>
                </div>
            </div>";

            createNotification(
                $recipient_auth_id,
                $msg,
                $type,
                $admin_auth_id,
                'client',
                'admin',
                ['admin_notes' => $admin_notes, 'decision' => $verification_status]
            );

            // Every admin gets an in-app notice of the decision. Clicking it in
            // the dashboard opens the review summary (Approved, or Declined with
            // the reason and the information still needed).
            $missingInfo = '';
            if (!$status && trim((string) $admin_notes) === '') {
                $missingInfo = 'No decline reason was recorded. Confirm the client’s NIN, BVN, business details and settlement (bank) account are complete and accurate.';
            }
            $adminReviewData = [
                'client_id' => (int) $client_id,
                'business_name' => (string) $display_name,
                'client_name' => (string) ($client['name'] ?? ''),
                'company' => (string) ($client['business_name'] ?? ''),
                'email' => (string) ($client['email'] ?? ''),
                'phone' => '',
                'status' => $status ? 'approved' : 'declined',
                'reason' => !$status ? (string) $admin_notes : '',
                'missing' => $missingInfo,
                'reviewed_at' => date('Y-m-d H:i:s'),
            ];
            $adminMessage = $status
                ? "Client account approved: {$display_name}."
                : "Client account declined: {$display_name}."
                    . ($admin_notes ? " Reason: {$admin_notes}" : '');
            $adminRecipients = $pdo->query("SELECT DISTINCT admin_auth_id FROM admins WHERE admin_auth_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
            foreach ($adminRecipients as $adminRecipientAuthId) {
                createNotification(
                    (int) $adminRecipientAuthId,
                    $adminMessage,
                    'client_account_review',
                    $admin_auth_id,
                    'admin',
                    'admin',
                    $adminReviewData
                );
            }

            // Send email notification
            EmailHelper::sendEmail($client['email'], $status ? 'Account Approved' : 'Account Declined', $msg_html);
        }

        echo json_encode([
            'success' => true,
            'message' => "Client profile successfully " . strtolower($status_text),
            'client' => [
                'id' => $client['id'],
                'name' => $client['business_name'] ?: $client['name'],
                'verification_status' => $verification_status
            ]
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'Client not found or no changes made.']);
    }
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error. Please try again or contact support if it persists.']);
}
