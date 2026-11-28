<?php
/** Shared client onboarding requirements for profile/KYC review and event access. */
function getClientOnboardingStatus(PDO $pdo, int $clientId): array
{
    $stmt = $pdo->prepare("SELECT id, name, business_name, phone, dob, gender, address, city, state, country, kyc_nin_file, kyc_voter_card_file, kyc_driver_license_file, kyc_bvn, verification_status, admin_status, metadata FROM clients WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$clientId]);
    $client = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$client) return ['profile_complete'=>false,'kyc_complete'=>false,'admin_status'=>'pending','verification_status'=>'pending','can_create_events'=>false,'missing_profile_fields'=>[],'missing_kyc_items'=>[],'notice'=>'Your client profile could not be found. Please contact support.','next_step'=>'contact_support'];
    $profileLabels = ['name'=>'Full name','business_name'=>'Business name','phone'=>'Phone number','dob'=>'Date of birth','gender'=>'Gender','address'=>'Address','city'=>'City','state'=>'State','country'=>'Country'];
    $missingProfile = [];
    foreach ($profileLabels as $field=>$label) if (trim((string)($client[$field] ?? '')) === '') $missingProfile[] = $label;
    $meta = json_decode((string)($client['metadata'] ?? '{}'), true);
    if (!is_array($meta)) $meta = [];
    $missingKyc = [];
    if (empty($meta['bvn_verified']) || trim((string)($client['kyc_bvn'] ?? '')) === '') $missingKyc[] = 'BVN verification';
    if (empty($meta['nin_verified'])) $missingKyc[] = 'NIN verification';
    if (empty($client['kyc_nin_file']) && empty($client['kyc_voter_card_file']) && empty($client['kyc_driver_license_file'])) $missingKyc[] = 'Government-issued identity document upload';
    $profileComplete = !$missingProfile;
    $kycComplete = !$missingKyc;
    $adminStatus = (string)($client['admin_status'] ?? 'pending');
    $verificationStatus = (string)($client['verification_status'] ?? 'pending');
    $approved = $adminStatus === 'approved' && $verificationStatus === 'verified';
    if ($approved) { $notice = 'Your client account is approved. You can create events.'; $nextStep = 'create_events'; }
    elseif ($adminStatus === 'rejected' || $verificationStatus === 'rejected') { $notice = 'Your client account was not approved. Review the admin feedback, complete outstanding profile/KYC details, and request a review.'; $nextStep = 'complete_profile_and_kyc'; }
    elseif (!$profileComplete || !$kycComplete) { $notice = 'Before you can create events, complete your client profile and KYC verification. Your account will then be reviewed and approved by an EventOut admin.'; $nextStep = 'complete_profile_and_kyc'; }
    else { $notice = 'Your profile and KYC are complete and awaiting admin review. You can create events after an EventOut admin approves your account.'; $nextStep = 'await_admin_approval'; }
    return ['profile_complete'=>$profileComplete,'kyc_complete'=>$kycComplete,'admin_status'=>$adminStatus,'verification_status'=>$verificationStatus,'can_create_events'=>$approved,'missing_profile_fields'=>$missingProfile,'missing_kyc_items'=>$missingKyc,'notice'=>$notice,'next_step'=>$nextStep];
}
function requireApprovedClientForEvents(PDO $pdo, int $clientId): array
{
    $status = getClientOnboardingStatus($pdo, $clientId);
    if (!$status['can_create_events']) {
        http_response_code(403);
        echo json_encode(['success'=>false,'code'=>'CLIENT_ONBOARDING_REQUIRED','message'=>$status['notice'],'onboarding'=>$status]);
        exit;
    }
    return $status;
}
