<?php

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header("Cross-Origin-Opener-Policy: same-origin-allow-popups");

// Enforce JSON outputs under all circumstances (even on fatal database errors)
set_exception_handler(function ($e) {
    error_log("[Apple Auth Fatal Error] " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
    exit;
});
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers/entity-resolver.php';
require_once __DIR__ . '/../../includes/helpers/apple-auth-helper.php';
require_once __DIR__ . '/../../includes/helpers/auth-token-helper.php';
require_once __DIR__ . '/../utils/id-generator.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
    exit;
}

$data = json_decode(file_get_contents('php://input'), true);
if (!is_array($data)) {
    $data = $_POST;
}

$identityToken = trim((string) (
    $data['identity_token']
    ?? $data['identityToken']
    ?? $data['credential']
    ?? $data['id_token']
    ?? $data['idToken']
    ?? ''
));

if ($identityToken === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Apple identity token is required.']);
    exit;
}

try {
    $allowedAudiences = getAllowedAppleClientIds();
    $payload = verifyAppleIdentityToken($identityToken, $allowedAudiences);
} catch (RuntimeException $e) {
    error_log('[Apple Auth] Token verification failed: ' . $e->getMessage());
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    exit;
} catch (Throwable $e) {
    error_log('[Apple Auth] Token verification error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Could not verify your Apple sign-in right now. Please try again.']);
    exit;
}

$appleSub = trim((string) ($payload['sub'] ?? ''));
$tokenAud = trim((string) ($payload['aud'] ?? ''));

// Apple returns email in the identity token (including @privaterelay.appleid.com
// when the user selects Hide My Email). Accept relay addresses without restriction.
$tokenEmail = trim((string) ($payload['email'] ?? ''));
$clientEmail = trim((string) ($data['email'] ?? ''));
$email = $tokenEmail !== '' ? $tokenEmail : $clientEmail;

// Apple only sends givenName/familyName on the VERY FIRST authorization.
// Capture and persist it immediately; subsequent logins omit it.
$suppliedName = trim((string) ($data['name'] ?? $data['full_name'] ?? ''));
if ($suppliedName === '') {
    $given = trim((string) ($data['given_name'] ?? $data['givenName'] ?? ''));
    $family = trim((string) ($data['family_name'] ?? $data['familyName'] ?? ''));
    $suppliedName = trim($given . ' ' . $family);
}
if ($suppliedName === '' && isset($data['user']['name']) && is_array($data['user']['name'])) {
    $given = trim((string) ($data['user']['name']['firstName'] ?? ''));
    $family = trim((string) ($data['user']['name']['lastName'] ?? ''));
    $suppliedName = trim($given . ' ' . $family);
}

$authorizationCode = trim((string) (
    $data['authorization_code']
    ?? $data['authorizationCode']
    ?? $data['code']
    ?? ''
));

// Portal Intent Resolution (attendee portal only; organizer login uses email/password)
$headers = function_exists('getallheaders') ? getallheaders() : [];
$portal = $_SERVER['HTTP_X_EVENTRA_PORTAL'] ?? $headers['X-Eventra-Portal'] ?? $headers['x-eventra-portal'] ?? 'user';
$intent = isset($auth_intent) ? $auth_intent : ($data['intent'] ?? $portal);
if (!in_array($intent, ['client', 'user', 'admin'], true)) {
    $intent = 'user';
}
if ($intent === 'admin') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Admin accounts are restricted to local authentication.']);
    exit;
}
if ($intent === 'client') {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Organizer accounts use email and password login.']);
    exit;
}

// Best-effort exchange of authorization_code for refresh_token so we can revoke
// it on Apple's /auth/revoke endpoint when the user deletes their account.
$appleTokens = null;
if ($authorizationCode !== '') {
    $appleTokens = exchangeAppleAuthorizationCode($authorizationCode, $tokenAud !== '' ? $tokenAud : null);
}

try {
    // 1. Key the user record by Apple's stable `sub` identifier first
    // (subsequent Apple logins may omit name/email, or email may be Hide My Email).
    $stmt = $pdo->prepare("
        SELECT id, email, role, auth_provider, provider_id, metadata
        FROM auth_accounts
        WHERE deleted_at IS NULL
          AND is_active = 1
          AND (
              provider_id = ?
              OR JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.apple_sub')) = ?
          )
        LIMIT 1
    ");
    $stmt->execute([$appleSub, $appleSub]);
    $matchedAccount = $stmt->fetch(PDO::FETCH_ASSOC);

    $user = null;
    if ($matchedAccount) {
        $user = resolveEntity($matchedAccount['id'], $intent);
    } elseif ($email !== '') {
        // Fallback: match existing account by verified email (e.g. user previously
        // signed up via Google with the same email).
        $user = resolveEntity($email, $intent);
    }

    if ($user) {
        $userRole = strtolower($user['role']);
        $resolvedEmail = $user['email'] ?? $email;

        if ($userRole === 'admin') {
            logSecurityEvent($user['id'], $resolvedEmail, 'login_failure', 'apple', 'Admin blocked from Apple login.');
            echo json_encode(['success' => false, 'message' => 'Admin accounts are restricted to local authentication.']);
            exit;
        }

        if ($userRole !== strtolower($intent)) {
            logSecurityEvent($user['id'], $resolvedEmail, 'login_failure', 'apple', "Role mismatch: User is $userRole but tried via $intent portal");
            echo json_encode(['success' => false, 'message' => 'Access denied. Use the appropriate portal for your ' . ucfirst($userRole) . ' account.']);
            exit;
        }

        $policy = getAuthPolicy($userRole, 'apple', $user);
        if (!$policy['allowed']) {
            logSecurityEvent($user['id'], $resolvedEmail, 'login_failure', 'apple', 'Policy Violation: ' . $policy['message']);
            echo json_encode(['success' => false, 'message' => $policy['message']]);
            exit;
        }

        // Merge Apple metadata (apple_sub, client_id, and latest refresh/access token for /auth/revoke)
        $meta = [];
        if (!empty($user['metadata']) && is_string($user['metadata'])) {
            $decodedMeta = json_decode($user['metadata'], true);
            if (is_array($decodedMeta)) {
                $meta = $decodedMeta;
            }
        }
        $meta['apple_sub'] = $appleSub;
        if ($tokenAud !== '') {
            $meta['apple_client_id'] = $tokenAud;
        }
        if (is_array($appleTokens)) {
            if (!empty($appleTokens['refresh_token'])) {
                $meta['apple_refresh_token'] = $appleTokens['refresh_token'];
            }
            if (!empty($appleTokens['access_token'])) {
                $meta['apple_access_token'] = $appleTokens['access_token'];
            }
        }

        if (empty($user['provider_id']) && ($user['auth_provider'] ?? '') === 'apple') {
            $pdo->prepare("UPDATE auth_accounts SET provider_id = ?, metadata = ? WHERE id = ?")
                ->execute([$appleSub, json_encode($meta), $user['id']]);
        } else {
            $pdo->prepare("UPDATE auth_accounts SET metadata = ? WHERE id = ?")
                ->execute([json_encode($meta), $user['id']]);
        }

        // Only fill user's name if currently empty and Apple supplied one; never
        // overwrite an already-saved name with a generic fallback on repeat logins.
        $pdo->beginTransaction();
        $existingStmt = $pdo->prepare("SELECT custom_id, name, profile_pic FROM users WHERE user_auth_id = ? LIMIT 1");
        $existingStmt->execute([$user['id']]);
        $existingProfile = $existingStmt->fetch(PDO::FETCH_ASSOC);

        $fallbackEmail = $resolvedEmail ?: ($appleSub . '@privaterelay.appleid.com');
        $profilePic = $existingProfile['profile_pic'] ?? ('https://www.gravatar.com/avatar/' . md5(strtolower(trim($fallbackEmail))) . '?d=identicon');

        if ($existingProfile) {
            if ($suppliedName !== '' && (empty($existingProfile['name']) || $existingProfile['name'] === 'EventOut User' || $existingProfile['name'] === 'User')) {
                $pdo->prepare("UPDATE users SET name = ? WHERE user_auth_id = ?")
                    ->execute([$suppliedName, $user['id']]);
            }
        } else {
            $customId = generateUserId($pdo);
            $nameToSave = $suppliedName !== '' ? $suppliedName : 'EventOut User';
            $pdo->prepare("INSERT INTO users (user_auth_id, custom_id, name, profile_pic) VALUES (?, ?, ?, ?)")
                ->execute([$user['id'], $customId, $nameToSave, $profilePic]);
        }
        $pdo->commit();

        $user = resolveEntity($user['id'], $intent);
        $email = $user['email'] ?? $resolvedEmail;
    } else {
        // First-time Sign in with Apple registration
        if ($email === '') {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Apple account email is required on first sign-in.']);
            exit;
        }

        $registrability = canRegisterAs($email, $intent);
        if (!$registrability['success']) {
            logSecurityEvent(null, $email, 'login_failure', 'apple', 'Registration blocked: ' . $registrability['message']);
            echo json_encode(['success' => false, 'message' => $registrability['message']]);
            exit;
        }

        $meta = ['apple_sub' => $appleSub];
        if ($tokenAud !== '') {
            $meta['apple_client_id'] = $tokenAud;
        }
        if (is_array($appleTokens)) {
            if (!empty($appleTokens['refresh_token'])) {
                $meta['apple_refresh_token'] = $appleTokens['refresh_token'];
            }
            if (!empty($appleTokens['access_token'])) {
                $meta['apple_access_token'] = $appleTokens['access_token'];
            }
        }

        $nameToSave = $suppliedName !== '' ? $suppliedName : 'EventOut User';
        $profilePic = 'https://www.gravatar.com/avatar/' . md5(strtolower(trim($email))) . '?d=identicon';

        $pdo->beginTransaction();
        $usernamePrefix = preg_replace('/[^A-Za-z0-9_]/', '', explode('@', $email)[0]) ?: 'apple';
        $username = substr($usernamePrefix, 0, 40) . '_' . substr(bin2hex(random_bytes(3)), 0, 6);

        $stmt = $pdo->prepare("
            INSERT INTO auth_accounts (email, role, auth_provider, provider_id, username, is_active, email_verified_at, metadata)
            VALUES (?, ?, 'apple', ?, ?, 1, NOW(), ?)
        ");
        $stmt->execute([$email, $intent, $appleSub, $username, json_encode($meta)]);
        $auth_id = $pdo->lastInsertId();

        $customId = generateUserId($pdo);
        $stmt = $pdo->prepare("INSERT INTO users (user_auth_id, custom_id, name, profile_pic) VALUES (?, ?, ?, ?)");
        $stmt->execute([$auth_id, $customId, $nameToSave, $profilePic]);
        $pdo->commit();

        $user = resolveEntity($auth_id, $intent);
    }

    if (isset($user['profile_pic']) && $user['profile_pic']) {
        if (!preg_match('/^(https?:\/\/|data:)/i', $user['profile_pic'])) {
            $user['profile_pic'] = '/' . ltrim($user['profile_pic'], '/');
        }
    }

    $userRole = strtolower($user['role']);
    $token = bin2hex(random_bytes(32));
    // Match the mobile app's 30-day access-session policy. Keep other
    // device sessions intact; only prune expired/revoked/older sessions.
    $expires_at = date('Y-m-d H:i:s', strtotime('+30 days'));

    $stmt = $pdo->prepare("INSERT INTO auth_tokens (auth_id, token, expires_at, type) VALUES (?, ?, ?, 'access')");
    $stmt->execute([$user['id'], $token, $expires_at]);
    pruneRecentAccessTokens($pdo, (int) $user['id'], 5);

    $pdo->prepare("UPDATE auth_accounts SET last_login_at = NOW(), is_online = 1 WHERE id = ?")->execute([$user['id']]);

    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../../config/session-config.php';
    }

    $expectedSessionName = 'EVENTRA_USER_SESS';
    if (session_name() !== $expectedSessionName) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_name($expectedSessionName);
    }

    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $oldCsrfToken = $_SESSION['csrf_token'] ?? null;
        @session_regenerate_id(true);
        if ($oldCsrfToken) {
            $_SESSION['csrf_token'] = $oldCsrfToken;
        }
    }

    $_SESSION['auth_token'] = $token;
    $_SESSION['auth_id'] = $user['id'];
    $_SESSION['user_role'] = $userRole;
    $_SESSION['role'] = $userRole;

    $stmt = $pdo->prepare("SELECT id FROM users WHERE user_auth_id = ?");
    $stmt->execute([$user['id']]);
    $userId = $stmt->fetchColumn();
    if ($userId) {
        $_SESSION['user_id'] = $userId;
    } else {
        $stmt = $pdo->prepare("INSERT INTO users (user_auth_id, name, profile_pic) VALUES (?, ?, ?)");
        $stmt->execute([$user['id'], $user['name'] ?? 'EventOut User', $user['profile_pic'] ?? '']);
        $_SESSION['user_id'] = $pdo->lastInsertId();
    }

    $_SESSION['last_activity'] = time();
    session_write_close();

    logSecurityEvent($user['id'], $email, 'login_success', 'apple', "Logged in as $userRole via portal $intent");

    require_once __DIR__ . '/../utils/notification-helper.php';
    $admin_id = getAdminUserId();
    if ($admin_id) {
        createUserLoginNotification($admin_id, $user['id'], $user['name'] ?? 'User', $email);
    }

    echo json_encode([
        'success' => true,
        'message' => 'Signed in with Apple',
        'token' => $token,
        'redirect' => '/index.html',
        'user' => [
            'id' => $user['id'],
            'name' => $user['name'],
            'email' => $user['email'],
            'phone' => $user['phone'] ?? null,
            'role' => $userRole,
            'custom_id' => $user['custom_id'] ?? null,
            'bvn' => $user['bvn'] ?? null,
            'profile_pic' => (function ($pic) {
                if (!$pic) {
                    return null;
                }
                if (preg_match('/^(https?:\/\/|data:)/i', $pic)) {
                    return $pic;
                }
                return '/' . ltrim($pic, '/');
            })($user['profile_pic'] ?? null),
            'profile_image' => (function ($pic) {
                if (!$pic) {
                    return null;
                }
                if (preg_match('/^(https?:\/\/|data:)/i', $pic)) {
                    return $pic;
                }
                return '/' . ltrim($pic, '/');
            })($user['profile_pic'] ?? null),
            'token' => $token,
        ],
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("[Apple Auth Error] " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Auth failed due to server error. Please try again.']);
}
