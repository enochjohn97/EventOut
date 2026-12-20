<?php

/**
 * Update User Profile API
 */

header('Content-Type: application/json');
require_once '../../config/database.php';
require_once __DIR__ . '/../../includes/helpers/nigerian-phone.php';
require_once '../../includes/middleware/auth.php';

// The shared mobile homepage accepts all existing account roles. Resolve
// the real role first, then update only that account's own role-specific row.
$user_id = checkAuth(['user', 'client', 'admin']);
$user_auth_id = getAuthId();
$accountRole = strtolower((string)($_SESSION['role'] ?? $_SESSION['user_role'] ?? 'user'));

if ($accountRole === 'client') {
    // The established client endpoint already owns client validation, KYC,
    // file handling and persistence. Adapt the shared mobile JSON payload to
    // its existing POST contract without changing that endpoint's behavior.
    $clientJson = json_decode(file_get_contents('php://input'), true);
    if (is_array($clientJson)) {
        $_POST = array_merge($_POST, $clientJson);
    }
    require __DIR__ . '/../clients/update-profile.php';
    exit;
}

if ($accountRole === 'admin') {
    $adminJson = json_decode(file_get_contents('php://input'), true);
    $adminInput = array_merge($_POST, is_array($adminJson) ? $adminJson : []);
    try {
        $stmt = $pdo->prepare("SELECT adm.id, adm.name, adm.profile_pic, adm.metadata, a.email FROM admins adm JOIN auth_accounts a ON a.id = adm.admin_auth_id WHERE adm.admin_auth_id = ? LIMIT 1");
        $stmt->execute([$user_auth_id]);
        $admin = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$admin) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'Admin profile not found']);
            exit;
        }

        $name = trim((string)($adminInput['name'] ?? $admin['name']));
        if ($name === '' || !preg_match("/^[A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}][A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}' .-]*$/u", $name)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Please enter a valid name.']);
            exit;
        }

        $email = trim((string)($adminInput['email'] ?? ''));
        if ($email !== '') {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Invalid email address']);
                exit;
            }
            $dupe = $pdo->prepare('SELECT id FROM auth_accounts WHERE email = ? AND id <> ? AND deleted_at IS NULL LIMIT 1');
            $dupe->execute([$email, $user_auth_id]);
            if ($dupe->fetchColumn()) {
                http_response_code(409);
                echo json_encode(['success' => false, 'message' => 'That email is already linked to another account.']);
                exit;
            }
        }

        $meta = json_decode($admin['metadata'] ?? '{}', true);
        if (!is_array($meta)) $meta = [];
        foreach (['phone', 'address', 'city', 'state', 'country', 'dob', 'gender'] as $field) {
            if (array_key_exists($field, $adminInput)) $meta[$field] = trim((string)$adminInput[$field]);
        }
        if (!empty($meta['phone'])) {
            $normalizedAdminPhone = normalizeNigerianProfilePhone((string) $meta['phone']);
            if ($normalizedAdminPhone === null) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => 'Phone must be 11 digits or 13 digits with the +234 country code.']);
                exit;
            }
            $meta['phone'] = $normalizedAdminPhone;
        }
        foreach (['city', 'state', 'country'] as $field) {
            if (!empty($meta[$field]) && !preg_match("/^[A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}][A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}' .,\-]*$/u", $meta[$field])) {
                http_response_code(422);
                echo json_encode(['success' => false, 'message' => ucfirst($field) . ' must contain letters only.']);
                exit;
            }
        }
        if (!empty($meta['gender']) && !in_array(strtolower($meta['gender']), ['male', 'female', 'other'], true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Please select a valid gender.']);
            exit;
        }

        $pdo->beginTransaction();
        $pdo->prepare('UPDATE admins SET name = ?, metadata = ?, updated_at = NOW() WHERE admin_auth_id = ?')
            ->execute([$name, json_encode($meta), $user_auth_id]);
        if ($email !== '') $pdo->prepare('UPDATE auth_accounts SET email = ? WHERE id = ?')->execute([$email, $user_auth_id]);
        $pdo->commit();

        $_SESSION['last_activity'] = time();
        $_SESSION['admin_name'] = $name;
        echo json_encode(['success' => true, 'message' => 'Profile updated successfully', 'user' => [
            'id' => (int)$user_auth_id, 'profile_id' => (int)$admin['id'], 'role' => 'admin',
            'name' => $name, 'email' => $email !== '' ? $email : (string)$admin['email'],
            'phone' => $meta['phone'] ?? '', 'address' => $meta['address'] ?? '',
            'city' => $meta['city'] ?? '', 'state' => $meta['state'] ?? '', 'country' => $meta['country'] ?? '',
            'dob' => $meta['dob'] ?? '', 'gender' => $meta['gender'] ?? '',
            'profile_pic' => $admin['profile_pic'] ?? null, 'profile_image' => $admin['profile_pic'] ?? null
        ]]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('[Shared admin profile update] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'message' => 'Could not update your profile. Please try again.']);
    }
    exit;
}

if (!$user_auth_id) {
    $stmt = $pdo->prepare("SELECT user_auth_id FROM users WHERE id = ?");
    $stmt->execute([$user_id]);
    $user_auth_id = $stmt->fetchColumn();
}

if (!$user_auth_id) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'User profile not found']);
    exit;
}

$jsonBody = [];
$contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $jsonBody = json_decode(file_get_contents('php://input'), true) ?? [];
}

$input = array_merge($_POST, $jsonBody);

// SECURITY: ignore any client-supplied profile_id/custom_id. A user may only
// ever update their OWN profile — the previous lookup ("WHERE id = ?input OR
// user_auth_id = ?auth") let any logged-in user overwrite another user's row
// (IDOR). The session/auth token is the single source of identity here.
$custom_id = trim((string)($input['custom_id'] ?? ''));

$stmt_existing = $pdo->prepare("
    SELECT * FROM users 
    WHERE id = ? 
       OR user_auth_id = ?
    LIMIT 1
");
$stmt_existing->execute([$user_id, $user_auth_id]);
$existing = $stmt_existing->fetch() ?: [];

if (!$existing) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'User profile not found']);
    exit;
}

$targetProfileId = (int)$existing['id'];
$user_auth_id = $existing['user_auth_id'];

$name    = isset($input['name']) && trim((string)$input['name']) !== '' ? trim((string)$input['name']) : ($existing['name'] ?? '');
$rawPhone = isset($input['phone']) ? trim((string)$input['phone']) : (string)($existing['phone'] ?? '');
$phone = normalizeNigerianProfilePhone($rawPhone);
if ($phone === null) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Phone must be 11 digits or 13 digits with the +234 country code.']);
    exit;
}

$address = isset($input['address']) ? trim((string)$input['address']) : ($existing['address'] ?? '');
$city    = isset($input['city']) ? trim((string)$input['city']) : ($existing['city'] ?? '');
$state   = isset($input['state']) ? trim((string)$input['state']) : ($existing['state'] ?? '');
$country = isset($input['country']) ? trim((string)$input['country']) : ($existing['country'] ?? '');

// Location fields must be text-only (no digits/symbols beyond spacing & basic punctuation)
$locationTextOnly = fn(string $v): bool => $v === '' || (bool)preg_match("/^[A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}][A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}' .,\-]*$/u", $v);
foreach (['city' => $city, 'state' => $state, 'country' => $country] as $locField => $locValue) {
    if (!$locationTextOnly($locValue)) {
        echo json_encode(['success' => false, 'message' => ucfirst($locField) . ' must contain letters only (no numbers or symbols).']);
        exit;
    }
}
$dob     = isset($input['dob']) ? trim((string)$input['dob']) : ($existing['dob'] ?? '');
$gender  = isset($input['gender']) ? trim((string)$input['gender']) : ($existing['gender'] ?? '');

// Full name + gender must be text-only (no digits, no symbols beyond
// letters, spaces, apostrophes, periods and hyphens).
$nameGenderTextOnly = fn(string $v): bool => $v === '' || (bool)preg_match("/^[A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}][A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}'. -]*$/u", $v);
foreach (['name' => $name, 'gender' => $gender] as $textField => $textValue) {
    if (!$nameGenderTextOnly($textValue)) {
        echo json_encode(['success' => false, 'message' => ucfirst($textField) . ' must contain letters only (no digits or symbols).']);
        exit;
    }
}

if (isset($input['email']) && trim((string)$input['email']) !== '') {
    $email = trim((string)$input['email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'message' => 'Invalid email address']);
        exit;
    }
    $duplicate = $pdo->prepare(
        'SELECT id FROM auth_accounts WHERE email = ? AND id <> ? AND deleted_at IS NULL LIMIT 1'
    );
    $duplicate->execute([$email, $user_auth_id]);
    if ($duplicate->fetchColumn()) {
        echo json_encode(['success' => false, 'message' => 'That email is already linked to another account.']);
        exit;
    }
    $pdo->prepare('UPDATE auth_accounts SET email = ? WHERE id = ?')->execute([$email, $user_auth_id]);
}

if ($name === '') {
    echo json_encode(['success' => false, 'message' => 'Name is required']);
    exit;
}

try {
    $pdo->beginTransaction();


    $profile_pic = null;
    if (isset($_FILES['profile_pic']) && $_FILES['profile_pic']['error'] === UPLOAD_ERR_OK) {
        // Store the image ON DISK and save its URL path in the DB.
        // The previous base64-into-DB approach overflowed the varchar(255)
        // column for any real photo ("Data too long" → HTTP 500 → the UI's
        // generic "System error occurred"). Same approach as the client
        // portal (api/clients/update-profile.php).
        if ($_FILES['profile_pic']['size'] > 2 * 1024 * 1024) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Profile picture must be under 2 MB. Please choose a smaller image.']);
            exit;
        }
        $file_ext = strtolower(pathinfo($_FILES['profile_pic']['name'], PATHINFO_EXTENSION));
        $allowed_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
        if (!in_array($file_ext, $allowed_exts, true)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'Unsupported image type. Use JPG, PNG, GIF or WebP.']);
            exit;
        }
        // mime_content_type() may be undefined (no fileinfo extension) —
        // use finfo, then fall back to the extension map.
        if (function_exists('mime_content_type')) {
            $mime = mime_content_type($_FILES['profile_pic']['tmp_name']);
        } elseif (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? finfo_file($finfo, $_FILES['profile_pic']['tmp_name']) : null;
            if ($finfo) finfo_close($finfo);
        } else {
            $mime = null;
        }
        if ($mime && !preg_match('#^image/(jpeg|png|gif|webp)$#', $mime)) {
            http_response_code(422);
            echo json_encode(['success' => false, 'message' => 'That file is not a valid image.']);
            exit;
        }
        $upload_dir = __DIR__ . '/../../uploads/profiles/';
        if (!is_dir($upload_dir) && !@mkdir($upload_dir, 0775, true) && !is_dir($upload_dir)) {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Could not store the image. Please try again.']);
            exit;
        }
        // Delete the user's previous on-disk picture (legacy data-URI and
        // remote URLs are left untouched).
        if (!empty($existing['profile_pic']) && preg_match('#^/uploads/profiles/#', (string) $existing['profile_pic'])) {
            $old_file = __DIR__ . '/../../' . ltrim((string) $existing['profile_pic'], '/');
            if (file_exists($old_file)) {
                @unlink($old_file);
            }
        }
        $safe_name = 'user_' . $targetProfileId . '_' . time() . '.' . $file_ext;
        $target_path = $upload_dir . $safe_name;
        if (move_uploaded_file($_FILES['profile_pic']['tmp_name'], $target_path)) {
            $profile_pic = '/uploads/profiles/' . $safe_name;
        } else {
            http_response_code(500);
            echo json_encode(['success' => false, 'message' => 'Could not save the image. Please try again.']);
            exit;
        }
    }

    $query = "UPDATE users SET name = ?, phone = ?, address = ?, city = ?, state = ?, country = ?, dob = ?, gender = ?, updated_at = NOW()";
    $params = [
        $name,
        $phone !== '' ? $phone : null,
        $address !== '' ? $address : null,
        $city !== '' ? $city : null,
        $state !== '' ? $state : null,
        $country !== '' ? $country : null,
        $dob !== '' ? $dob : null,
        $gender !== '' ? $gender : null,
    ];

    if ($profile_pic) {
        $query .= ", profile_pic = ?";
        $params[] = $profile_pic;
    }

    $query .= " WHERE id = ?";
    $params[] = $targetProfileId;

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);

    $stmt = $pdo->prepare("
        SELECT u.*, a.email, a.username, a.role
        FROM users u
        JOIN auth_accounts a ON u.user_auth_id = a.id
        WHERE u.id = ?
    ");
    $stmt->execute([$targetProfileId]);
    $updated_user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($updated_user) {
        $profileId = (int)$updated_user['id'];
        $updated_user['profile_id'] = $profileId;
        $updated_user['id'] = (int)$user_auth_id;
        $updated_user['role'] = 'user';
        if (!empty($updated_user['profile_pic']) && !preg_match('/^(https?:\/\/|data:)/i', $updated_user['profile_pic'])) {
            $updated_user['profile_pic'] = '/' . ltrim($updated_user['profile_pic'], '/');
        }
        $updated_user['profile_image'] = $updated_user['profile_pic'];
        unset($updated_user['password']);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['last_activity'] = time();
        $_SESSION['user_name'] = $name;
        $_SESSION['user_id'] = $targetProfileId;
    }

    $pdo->commit();

    try {
        require_once '../utils/notification-helper.php';
        createNotification($user_auth_id, "Your profile has been updated successfully.", 'profile_updated', $user_auth_id);
    } catch (Throwable $e) {
        error_log("Profile updated but failed to send notification: " . $e->getMessage());
    }

    echo json_encode([
        'success' => true,
        'message' => 'Profile updated successfully',
        'user' => $updated_user
    ]);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Database error. Please try again or contact support if it persists.']);
}
