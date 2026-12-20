<?php

/**
 * Background Job Processor for Ticket Queue
 *
 * Processes pending ticket generation and notification jobs from the queue.
 * This script is called asynchronously to avoid blocking the payment verification endpoint.
 * Runs for a limited time then exits to prevent resource hogging.
 */

set_time_limit(300); // 5-minute max execution time

require_once __DIR__ . '/../../config/database.php';
// The webhook/verify include this file inside function scope — bind the global
// PDO handle explicitly so $pdo->prepare(...) calls below always resolve.
global $pdo;
if (!isset($pdo) || !$pdo instanceof PDO) {
    $pdo = getPDO();
}
$autoload = __DIR__ . '/../../vendor/autoload.php';
if (file_exists($autoload)) {
    require_once $autoload;
}
require_once __DIR__ . '/../../includes/helpers/ticket-helper.php';
require_once __DIR__ . '/../../includes/helpers/email-helper.php';
require_once __DIR__ . '/../../includes/helpers/sms-helper.php';
require_once __DIR__ . '/../../api/utils/notification-helper.php';

$jobDir = __DIR__ . '/../../jobs/';
$maxJobsPerRun = 5;
$jobCount = 0;

if (!isset($globalJobData)) {
    if (!is_dir($jobDir)) {
        if (defined('RUNNING_INLINE')) { return; } else { exit(0); }
    }

    // Find and process pending jobs
    $files = glob($jobDir . 'ticket_*.json');
    if (empty($files)) {
        if (defined('RUNNING_INLINE')) { return; } else { exit(0); }
    }

    sort($files); // Process oldest first
} else {
    $files = ['memory'];
}

foreach ($files as $jobFile) {
    if ($jobCount >= $maxJobsPerRun) {
        break;
    }

    if (!file_exists($jobFile) && !isset($globalJobData)) {
        continue;
    }

    try {
        if (isset($globalJobData)) {
            $jobData = $globalJobData;
            $files = ['memory']; // only run once
        } else {
            $jobData = json_decode(file_get_contents($jobFile), true);
        }
        
        if (!$jobData || $jobData['type'] !== 'generate_tickets_and_notify') {
            @unlink($jobFile);
            continue;
        }

        $reference = $jobData['reference'];
        $payment_id = $jobData['payment_id'];
        
        // --- Security Check: Ensure payment is confirmed in DB before sending ---
        $stmtStatus = $pdo->prepare("SELECT status FROM payments WHERE id = ?");
        $stmtStatus->execute([$payment_id]);
        $dbStatus = $stmtStatus->fetchColumn();

        if ($dbStatus !== 'paid' && $dbStatus !== 'success') {
            error_log("[process-ticket-queue.php] Skipping job for reference $reference: Payment status is $dbStatus (not paid/success).");
            @unlink($jobFile);
            continue;
        }

        $order_id = $jobData['order_id'];
        $barcodes = $jobData['barcodes'] ?? [];
        $ticket_ids = $jobData['ticket_ids'] ?? [];
        $ticketData = $jobData['ticket_data'] ?? [];
        $user_email = $jobData['user_email'];
        $ticket_emails = $jobData['ticket_emails'] ?? [$user_email];
        $user_phone = $jobData['user_phone'];
        $user_auth_accounts_id = $jobData['user_auth_accounts_id'];
        $organizer_auth_id = $jobData['organizer_auth_id'];
        $quantity = $jobData['quantity'] ?? count($barcodes);

        error_log("[process-ticket-queue.php] Processing job for reference: $reference");

        $failedEmailIndexes = [];
        foreach ($barcodes as $index => $barcode) {
            $ticketEmailFailed = false;
            try {
                $ticketDataForLoop = array_merge($ticketData, [
                    'barcode' => $barcode,
                    'user_id' => $jobData['ticket_owner_ids'][$index] ?? ($ticketData['user_id'] ?? null),
                    'user_name' => $jobData['ticket_owner_names'][$index] ?? ($ticketData['user_name'] ?? 'Attendee'),
                    'amount' => (float) ($ticketData['amount'] ?? 0) / max(1, (int) $quantity),
                ]);
                $ticket_id = $ticket_ids[$index] ?? null;

                // Generate QR code
                $qrCodePath = generateTicketQRCode($ticketDataForLoop);
                if ($qrCodePath && file_exists($qrCodePath)) {
                    // Update ticket with QR code path
                    if ($ticket_id) {
                        $stmt = $pdo->prepare("UPDATE tickets SET qr_code_path = ? WHERE id = ?");
                        $stmt->execute([toPublicRelativePath($qrCodePath), $ticket_id]);
                    }
                }

                // Enrich per-ticket data so emails can render the QR correctly
                $sendData = $ticketDataForLoop;
                if (!empty($qrCodePath) && file_exists($qrCodePath)) {
                    $sendData['qr_path'] = $qrCodePath;
                    // Use ticket helper's base64 encoder
                    if (function_exists('base64_encode_image')) {
                        $b64 = base64_encode_image($qrCodePath);
                        if ($b64 !== '') {
                            $sendData['qr_base64'] = $b64;
                        }
                    }
                }

                $ticketRecipients = isset($jobData['ticket_owner_emails'][$index])
                    ? [$jobData['ticket_owner_emails'][$index]]
                    : $ticket_emails;
                foreach (array_unique($ticketRecipients) as $emailRecipient) {
                    if (!filter_var($emailRecipient, FILTER_VALIDATE_EMAIL)) continue;
                    try {
                        $emailResult = EmailHelper::sendTicketEmailFull($emailRecipient, $sendData);
                        if (empty($emailResult['success'])) {
                            $ticketEmailFailed = true;
                            error_log("[process-ticket-queue.php] Email delivery failed for $emailRecipient, ticket $barcode, reference $reference: " . ($emailResult['message'] ?? 'unknown error'));
                        }
                    } catch (Throwable $e) {
                        $ticketEmailFailed = true;
                        error_log("[process-ticket-queue.php] Email send failed for $emailRecipient, ticket $barcode, reference $reference: " . $e->getMessage());
                    }
                }
                if ($ticketEmailFailed) {
                    $failedEmailIndexes[] = $index;
                }

            } catch (\Throwable $genError) {
                // Log structured failure
                error_log(sprintf(
                    '[process-ticket-queue.php] Ticket generation FAILED | barcode=%s ticket_id=%d order=%d error=%s',
                    $barcode,
                    $ticket_id ?? 0,
                    $order_id ?? 0,
                    $genError->getMessage()
                ));
                // Move job to dead-letter queue and abort this job
                $failedJobFile = str_replace('.json', '.failed.json', $jobFile);
                @rename($jobFile, $failedJobFile);
                continue 2; // Skip processing the rest of this job's barcodes
            }
        }

        // Send notifications after all QR codes are generated. A retry-only
        // job handles only email delivery and must not duplicate notifications.
        if (empty($jobData['email_retry_only'])) {
        try {
            // Send SMS
            if (!empty($user_phone) && !empty($ticketData['user_name']) && !empty($ticketData['event_name'])) {
                // SMS disabled per requirement
                // sendSMS($user_phone, "Hi {$ticketData['user_name']}, your ticket for {$ticketData['event_name']} is confirmed!");
            }

            // Create in-app notifications
            $ownerAuthIds = $jobData['ticket_owner_auth_ids'] ?? [$user_auth_accounts_id];
            foreach (array_unique($ownerAuthIds) as $ownerAuthId) {
                if ((int) $ownerAuthId > 0) {
                    createPaymentSuccessNotification((int) $ownerAuthId, $ticketData['event_name'], $ticketData['amount']);
                }
            }
            foreach ($barcodes as $index => $issuedBarcode) {
                $ownerAuthId = (int) ($ownerAuthIds[$index] ?? $user_auth_accounts_id);
                if ($ownerAuthId > 0) {
                    createTicketIssuedNotification($ownerAuthId, $ticketData['event_name'], $issuedBarcode);
                }
            }

            // Notify organizer of sale
            if ($organizer_auth_id) {
                createNewSaleNotification($organizer_auth_id, $ticketData['user_name'], $ticketData['event_name'], $ticketData['amount']);
            }

            error_log("[process-ticket-queue.php] Successfully processed job for reference: $reference");
        } catch (Exception $e) {
            error_log("[process-ticket-queue.php] Notification failed for reference $reference: " . $e->getMessage());
        }
        }

        // Keep only failed ticket emails for a bounded background retry. This
        // prevents successful recipients from receiving duplicate tickets.
        if (!empty($failedEmailIndexes) && !isset($globalJobData)) {
            $retryCount = (int) ($jobData['retry_count'] ?? 0) + 1;
            if ($retryCount <= 3) {
                $retryJob = $jobData;
                $retryJob['email_retry_only'] = true;
                $retryJob['retry_count'] = $retryCount;
                foreach (['barcodes', 'ticket_ids', 'ticket_owner_ids', 'ticket_owner_names', 'ticket_owner_emails', 'ticket_owner_auth_ids'] as $parallelKey) {
                    if (isset($retryJob[$parallelKey]) && is_array($retryJob[$parallelKey])) {
                        $retryJob[$parallelKey] = array_values(array_intersect_key($retryJob[$parallelKey], array_flip($failedEmailIndexes)));
                    }
                }
                $written = file_put_contents($jobFile, json_encode($retryJob, JSON_UNESCAPED_SLASHES), LOCK_EX);
                if ($written === false) {
                    error_log('[process-ticket-queue.php] Could not persist failed ticket-email retry for ' . $reference);
                    @rename($jobFile, str_replace('.json', '.email-failed.json', $jobFile));
                } else {
                    error_log('[process-ticket-queue.php] Queued ticket-email retry ' . $retryCount . '/3 for ' . $reference);
                    if (function_exists('exec')) {
                        $cmd = 'sleep 20; ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' > /dev/null 2>&1 &';
                        @exec('(' . $cmd . ')');
                    }
                }
            } else {
                error_log('[process-ticket-queue.php] Ticket email retry limit reached for ' . $reference);
                @rename($jobFile, str_replace('.json', '.email-failed.json', $jobFile));
            }
        } else {
            @unlink($jobFile);
        }
        $jobCount++;

    } catch (Throwable $e) {
        error_log("[process-ticket-queue.php] Fatal error processing job $jobFile: " . $e->getMessage());
        // Try to remove job file on error
        @unlink($jobFile);
    }
}

if (defined('RUNNING_INLINE')) { return; } else { exit(0); }
