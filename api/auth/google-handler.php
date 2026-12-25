<?php

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header("Cross-Origin-Opener-Policy: same-origin-allow-popups");

// Enforce JSON outputs under all circumstances (even on fatal database errors)
set_exception_handler(function($e) {
    error_log("[Google Auth Fatal Error] " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Server error. Please try again.']);
    exit;
});
set_error_handler(function($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
});

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers/auth-token-helper.php';
require_once __DIR__ . '/../../includes/helpers/client-onboarding.php';
require_once __DIR__ . '/../../includes/helpers/entity-resolver.php';
require_once __DIR__ . '/../utils/id-generator.php';

$data = json_decode(file_get_contents("php://input"), true);


// Verify Google JWT credential using Google tokeninfo endpoint
$googleConfig = require __DIR__ . '/../../config/google.php';

/**
 * Browser OAuth fallback for the mobile apps.
 *
 * Native Google Sign-In on Android only mints an ID token for a package +
 * SHA-1 that is registered as an Android OAuth client, so every APK/AAB
 * signing key would need its own registration. This code flow authenticates
 * against the live domain instead (eventout.com.ng), so a build works without
 * per-key console entries.
 *
 *  GET ?oauth=1&mobile=1  → redirect to Google
 *  GET ?code=...&state=... → exchange the code, then reuse the shared token
 *                            verification below and hand the session back to
 *                            the app through eventout://auth?token=...
 */
// Use the exact redirect URI registered for the web OAuth client. For local
// development, keep using the current local host instead of the production URI.
$oauthRedirectUri = trim((string) ($_ENV['GOOGLE_REDIRECT_URI'] ?? ''));
if ($oauthRedirectUri === '' || isLocalHost()) {
    $oauthOrigin = rtrim((string) ($_ENV['APP_URL'] ?? ''), '/');
    if ($oauthOrigin === '') {
        $oauthOrigin = rtrim((string) ($googleConfig['origin'] ?? ''), '/');
    }
    if ($oauthOrigin === '') {
        $oauthOrigin = 'https://eventout.com.ng';
    }
    $oauthRedirectUri = $oauthOrigin . '/api/auth/google-handler.php';
}
$oauthMobile = false;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $requestedIntent = ($_GET['intent'] ?? '') === 'client' ? 'client' : 'user';

    if (!empty($_GET['code'])) {
        $state = (string) ($_GET['state'] ?? '');
        $oauthMobile = strpos($state, 'mobile:') === 0;
        if ($oauthMobile) {
            $requestedIntent = substr($state, 7) === 'client' ? 'client' : 'user';
        }

        // App-initiated flow: return the outcome through the app's deep link instead
        // of rendering JSON in the browser. Buffered so every exit path (including the
        // global exception handler) is converted into one redirect.
        if ($oauthMobile) {
            ob_start();
            register_shutdown_function(static function (): void {
                $body = (string) ob_get_clean();
                $json = json_decode($body, true);
                $query = [];
                if (is_array($json) && ($json['success'] ?? false) === true && !empty($json['token'])) {
                    $query['token'] = (string) $json['token'];
                } else {
                    $query['error'] = is_array($json)
                        ? (string) ($json['message'] ?? 'Google sign-in failed.')
                        : 'Google sign-in failed.';
                }
                header('Location: eventout://auth?' . http_build_query($query));
                http_response_code(302);
            });
        }

        $ch = curl_init('https://oauth2.googleapis.com/token');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'code' => $_GET['code'],
                'client_id' => $googleConfig['client_id'] ?? '',
                'client_secret' => $googleConfig['client_secret'] ?? '',
                'redirect_uri' => $oauthRedirectUri,
                'grant_type' => 'authorization_code',
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
        ]);
        $tokenBody = curl_exec($ch);
        $tokenJson = is_string($tokenBody) ? json_decode($tokenBody, true) : null;
        $idToken = is_array($tokenJson) ? (string) ($tokenJson['id_token'] ?? '') : '';

        if ($idToken === '') {
            error_log('[Google Auth] OAuth code exchange failed: ' . substr((string) $tokenBody, 0, 300));
            echo json_encode([
                'success' => false,
                'message' => 'Google sign-in could not be completed. Please try again.',
            ]);
            exit;
        }

        // Hand off to the verified-token path below (same audience/email checks).
        $data = ['credential' => $idToken, 'intent' => $requestedIntent];
    } else {
        $oauthMobile = ($_GET['mobile'] ?? '') === '1';
        $authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
            'client_id' => $googleConfig['client_id'] ?? '',
            'redirect_uri' => $oauthRedirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => ($oauthMobile ? 'mobile:' : 'web:') . $requestedIntent,
            'prompt' => 'select_account',
        ]);
        header('Location: ' . $authUrl);
        exit;
    }
}

if (!isset($data['credential']) || empty($data['credential'])) {
    if (!empty($data['id_token'])) {
        $data['credential'] = $data['id_token'];
    } elseif (!empty($data['idToken'])) {
        $data['credential'] = $data['idToken'];
    }
}

if (!isset($data['credential']) || empty($data['credential'])) {
    echo json_encode(['success' => false, 'message' => 'Google credential is required.']);
    exit;
}

$jwt = $data['credential'];
$url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($jwt);

/**
 * Ask Google to verify the ID token, retrying once on a transport failure.
 *
 * The single attempt this replaces turned ANY transient hiccup (DNS blip,
 * TLS reset, a local PHP without a CA bundle) into the blanket "Invalid Google
 * token." message — indistinguishable from a genuinely bad token, and the
 * reason mobile sign-in looked broken while the web app worked.
 *
 * Security is unchanged: the credential is accepted only when Google itself
 * answers HTTP 200 for it.
 *
 * @return array{0: ?string, 1: int, 2: string} [body, httpCode, curlError]
 */
$fetchTokenInfo = static function (string $url): array {
    $lastError = '';
    $lastCode = 0;

    for ($attempt = 0; $attempt < 2; $attempt++) {
        if ($attempt > 0) {
            usleep(400000); // 0.4s — let a flaky link settle before retrying
        }

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 10);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 6);

        // Local dev servers routinely have no CA bundle configured (Windows
        // PHP ships without curl.cainfo), which makes every outbound HTTPS call
        // fail verification. Relax it for LOCAL requests only, and only when
        // no CA bundle is configured — live hosts keep full verification.
        if (($_ENV['APP_ENV'] ?? '') === 'local' && !ini_get('curl.cainfo')) {
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, false);
        }

        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $lastError = (string) curl_error($ch);
        // curl_close($ch); is deprecated in PHP 8.4+ and no longer needed.

        if (is_string($body) && $body !== '' && $code === 200) {
            return [$body, $code, ''];
        }

        $lastCode = $code;
        // A real answer from Google (4xx) will not change on a retry.
        if ($code >= 400 && $code < 500) {
            break;
        }
    }

    return [null, $lastCode, $lastError];
};

[$response, $httpCode, $curlError] = $fetchTokenInfo($url);

if ($httpCode !== 200 || !$response) {
    error_log(sprintf(
        'Google token verification failed (http=%d, curl=%s)',
        $httpCode,
        $curlError !== '' ? $curlError : 'none'
    ));

    // "Could not reach Google" and "Google rejected the token" are different
    // problems with different fixes — say which one it is.
    $message = ($httpCode === 0 || $httpCode >= 500)
        ? 'Could not verify your Google sign-in right now. Check the server\'s internet connection and try again.'
        : 'Invalid Google token.';

    echo json_encode(['success' => false, 'message' => $message]);
    exit;
}

$payload = json_decode($response, true);
$webClientId = getGoogleClientId();
$androidClientId = $_ENV['GOOGLE_ANDROID_CLIENT_ID'] ?? '76953809917-eetkrdqtda43el15vir4dpghhml53dnr.apps.googleusercontent.com';
$iosClientId = $_ENV['GOOGLE_IOS_CLIENT_ID'] ?? '76953809917-eguefgb6sgetu8a7g5grjh966il7slq6.apps.googleusercontent.com';
$mobileServerClientId = $_ENV['GOOGLE_MOBILE_SERVER_CLIENT_ID'] ?? '368451222794-n5nu7mog8cd4pvl983ck9pqitfhita3e.apps.googleusercontent.com';
$mobileIosClientId = $_ENV['GOOGLE_MOBILE_IOS_CLIENT_ID'] ?? '368451222794-ut3ouir2423coruhklo5d1b4qct0j1us.apps.googleusercontent.com';

$allowedClients = array_unique(array_filter([
    $webClientId,
    $androidClientId,
    $iosClientId,
    $mobileServerClientId,
    $mobileIosClientId,
]));

if (empty($allowedClients) || !isset($payload['aud']) || !in_array($payload['aud'], $allowedClients)) {
    echo json_encode(['success' => false, 'message' => 'Token audience mismatch.']);
    exit;
}

if (!isset($payload['sub']) || empty($payload['sub']) || !isset($payload['email'])) {
    echo json_encode(['success' => false, 'message' => 'Google information is missing from token.']);
    exit;
}

// Verify if email is verified by Google (Handle both boolean and string "true")
$is_verified = isset($payload['email_verified']) && 
               ($payload['email_verified'] === true || $payload['email_verified'] === "true" || $payload['email_verified'] == 1);

if (!$is_verified) {
    error_log("Google Auth Failed: Email not verified for " . ($payload['email'] ?? 'unknown'));
    echo json_encode([
        'success' => false,
        'message' => 'Your Google account email is not verified. Please verify your Google account email before signing in.'
    ]);
    exit;
}

$google_id = $payload['sub'];
$email = $payload['email'];
$name = $payload['name'] ?? 'Google User';
$profile_pic = $payload['picture'] ?? null;

if (empty($profile_pic) && !empty($email)) {
    $profile_pic = 'https://www.gravatar.com/avatar/' . md5(strtolower(trim($email))) . '?d=identicon';
}

// Portal Intent Resolution (consistent with check-session.php)
$headers = function_exists('getallheaders') ? getallheaders() : [];
$portal = $_SERVER['HTTP_X_EVENTRA_PORTAL'] ?? $headers['X-Eventra-Portal'] ?? $headers['x-eventra-portal'] ?? 'user';

// Support for dedicated login endpoint overrides
if (isset($auth_intent)) {
    $intent = $auth_intent;
} else {
    $intent = $data['intent'] ?? $portal;
}

if (!in_array($intent, ['client', 'user', 'admin'])) {
    $intent = 'user';
}

try {
    // 1. Resolve Entity by email
    $user = resolveEntity($email);

    if ($user) {
        $userRole = strtolower($user['role']);

        // Existing admins may use Google only when the verified Google email
        // matches their pre-provisioned admin account. Never create admins here.
        if ($userRole === 'admin' && !empty($user['provider_id']) && !hash_equals((string)$user['provider_id'], (string)$google_id)) {
            logSecurityEvent($user['id'], $email, 'login_failure', 'google', 'Google identity does not match the linked admin identity.');
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'This Google account is not linked to your admin account. Please use your linked account or contact support.']);
            exit;
        }

        // Validate Role Compatibility with Portal Intent
        if (strtolower($intent) !== 'user' && $userRole !== strtolower($intent)) {
            logSecurityEvent($user['id'], $email, 'login_failure', 'google', "Role mismatch: User is $userRole but tried via $intent portal");
            echo json_encode(['success' => false, 'message' => "Access denied. Use the appropriate portal for your " . ucfirst($userRole) . " account."]);
            exit;
        }

        // 3. Enforce Auth Policy
        $policy = getAuthPolicy($userRole, 'google', $user);
        if (!$policy['allowed']) {
            logSecurityEvent($user['id'], $email, 'login_failure', 'google', "Policy Violation: " . $policy['message']);
            echo json_encode(['success' => false, 'message' => $policy['message']]);
            exit;
        }

        // Update provider_id if not set or mismatched (safely update tracking)
        if (($user['auth_provider'] === 'google' || $userRole === 'admin') && empty($user['provider_id'])) {
            $stmt = $pdo->prepare("UPDATE auth_accounts SET provider_id = ? WHERE id = ? AND (provider_id IS NULL OR provider_id = '')");
            $stmt->execute([$google_id, $user['id']]);
        }

        // Sync Profile Data (UPSERT logic to handle missing profile records)
        $pdo->beginTransaction();
        if ($userRole === 'client') {
            $stmt = $pdo->prepare("
                INSERT INTO clients (client_auth_id, custom_id, business_name, email, name, profile_pic) 
                VALUES (?, ?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE client_auth_id = VALUES(client_auth_id), name = VALUES(name), profile_pic = VALUES(profile_pic)
            ");
            // Check if custom_id already exists for this client (UPSERT case)
            $existingStmt = $pdo->prepare("SELECT custom_id FROM clients WHERE client_auth_id = ?");
            $existingStmt->execute([$user['id']]);
            $existingCustomId = $existingStmt->fetchColumn();
            $customId = $existingCustomId ?: generateClientId($pdo);
            $stmt->execute([$user['id'], $customId, $name, $email, $name, $profile_pic]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO users (user_auth_id, custom_id, name, profile_pic) 
                VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE
                    user_auth_id = VALUES(user_auth_id),
                    name = IF(name IS NULL OR name = '', VALUES(name), name),
                    profile_pic = IF(profile_pic IS NULL OR profile_pic = '', VALUES(profile_pic), profile_pic)
            ");
            // Check if custom_id already exists for this user (UPSERT case)
            $existingStmt = $pdo->prepare("SELECT custom_id FROM users WHERE user_auth_id = ?");
            $existingStmt->execute([$user['id']]);
            $existingCustomId = $existingStmt->fetchColumn();
            $customId = $existingCustomId ?: generateUserId($pdo);
            $stmt->execute([$user['id'], $customId, $name, $profile_pic]);
        }
        $pdo->commit();

        // Reload user entity to reflect changes
        $user = resolveEntity($email);

        // Consistent URL formatting for the response
        if (isset($user['profile_pic']) && $user['profile_pic']) {
            if (!preg_match('/^(https?:\/\/|data:)/i', $user['profile_pic'])) {
                $user['profile_pic'] = '/' . ltrim($user['profile_pic'], '/');
            }
        }
    } else {
        // 4. Registration Flow (Google-only for Users/Clients)
        if ($intent === 'admin') {
            logSecurityEvent(null, $email, 'login_failure', 'google', "Attempted admin registration via Google.");
            echo json_encode(['success' => false, 'message' => 'Admin accounts cannot be created via Google.']);
            exit;
        }

        $registrability = canRegisterAs($email, $intent);
        if (!$registrability['success']) {
            logSecurityEvent(null, $email, 'login_failure', 'google', "Registration blocked: " . $registrability['message']);
            echo json_encode(['success' => false, 'message' => $registrability['message']]);
            exit;
        }

        $pdo->beginTransaction();

        // Create new auth_account
        $stmt = $pdo->prepare("INSERT INTO auth_accounts (email, role, auth_provider, provider_id, username, is_active, email_verified_at) VALUES (?, ?, 'google', ?, ?, 1, NOW())");
        // Using email as username for google users if name is not unique/missing
        $username = explode('@', $email)[0] . '_' . substr(bin2hex(random_bytes(2)), 0, 4);
        $stmt->execute([$email, $intent, $google_id, $username]);
        $auth_id = $pdo->lastInsertId();

        if ($intent === 'client') {
            $customId = generateClientId($pdo);
            $stmt = $pdo->prepare("INSERT INTO clients (client_auth_id, custom_id, business_name, email, name, profile_pic) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$auth_id, $customId, $name, $email, $name, $profile_pic]);
        } else {
            // Default to 'user' role
            $customId = generateUserId($pdo);
            $stmt = $pdo->prepare("INSERT INTO users (user_auth_id, custom_id, name, profile_pic) VALUES (?, ?, ?, ?)");
            $stmt->execute([$auth_id, $customId, $name, $profile_pic]);
        }

        $pdo->commit();
        $user = resolveEntity($email, $intent);
    }

    $userRole = strtolower($user['role']);
    // Set Token
    $token = bin2hex(random_bytes(32));
    $expires_at = date('Y-m-d H:i:s', strtotime('+30 days'));

    // Preserve active sessions on other devices; cap the account at five.
    $stmt = $pdo->prepare("INSERT INTO auth_tokens (auth_id, token, expires_at, type) VALUES (?, ?, ?, 'access')");
    $stmt->execute([$user['id'], $token, $expires_at]);
    pruneRecentAccessTokens($pdo, (int) $user['id'], 5);

    // Update last login
    $pdo->prepare("UPDATE auth_accounts SET last_login_at = NOW(), is_online = 1 WHERE id = ?")->execute([$user['id']]);

    // 4. Set Entity-Scoped Session using centralized config
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../../config/session-config.php';
    }

    // Since session-config.php starts a session with a name based on headers/URI,
    // we should ensure the name matches the user's role if we are on a login handler.
    $expectedSessionName = 'EVENTRA_USER_SESS';
    if ($userRole === 'admin') {
        $expectedSessionName = 'EVENTRA_ADMIN_SESS';
    } elseif ($userRole === 'client') {
        $expectedSessionName = 'EVENTRA_CLIENT_SESS';
    }

    // Ensure correct session name before operations
    if (session_name() !== $expectedSessionName) {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        session_name($expectedSessionName);
    }

    // Start session safely if not already started
    if (session_status() === PHP_SESSION_NONE) {
        @session_start();
    }

    // Regenerate session ID for security, but preserve critical data
    if (session_status() === PHP_SESSION_ACTIVE) {
        // Save old CSRF token before regenerating
        $oldCsrfToken = $_SESSION['csrf_token'] ?? null;
        
        // Regenerate session ID with delete_old_session = true
        @session_regenerate_id(true);
        
        // Restore CSRF token if it existed
        if ($oldCsrfToken) {
            $_SESSION['csrf_token'] = $oldCsrfToken;
        }
    }

    // Atomic Session Data Assignment
    $_SESSION['auth_token'] = $token; // Retain existing token assignment
    $_SESSION['auth_id'] = $user['id']; // Global auth account ID
    $_SESSION['user_role'] = $userRole;
    $_SESSION['role'] = $userRole; // Normalize for legacy support

    // Set role-specific IDs with fallback creation
    if ($userRole === 'admin') {
        $stmt = $pdo->prepare("SELECT id FROM admins WHERE admin_auth_id = ?");
        $stmt->execute([$user['id']]);
        $adminId = $stmt->fetchColumn();
        if ($adminId) {
            $_SESSION['admin_id'] = $adminId;
        } else {
            // Fallback: create admin profile if it doesn't exist
            $stmt = $pdo->prepare("INSERT INTO admins (admin_auth_id, name) VALUES (?, ?)");
            $stmt->execute([$user['id'], $user['name'] ?? 'Admin']);
            $_SESSION['admin_id'] = $pdo->lastInsertId();
        }
    } elseif ($userRole === 'client') {
        $stmt = $pdo->prepare("SELECT id FROM clients WHERE client_auth_id = ?");
        $stmt->execute([$user['id']]);
        $clientId = $stmt->fetchColumn();
        if ($clientId) {
            $_SESSION['client_id'] = $clientId;
        } else {
            // Fallback: create client profile if it doesn't exist
            $stmt = $pdo->prepare("INSERT INTO clients (client_auth_id, name, business_name, email, profile_pic) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$user['id'], $user['name'] ?? 'Client', '', $user['email'] ?? '', $user['profile_pic'] ?? '']);
            $_SESSION['client_id'] = $pdo->lastInsertId();
        }
    } elseif ($userRole === 'user') {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE user_auth_id = ?");
        $stmt->execute([$user['id']]);
        $userId = $stmt->fetchColumn();
        if ($userId) {
            $_SESSION['user_id'] = $userId;
        } else {
            // Fallback: create user profile if it doesn't exist
            $stmt = $pdo->prepare("INSERT INTO users (user_auth_id, name, profile_pic) VALUES (?, ?, ?)");
            $stmt->execute([$user['id'], $user['name'] ?? 'User', $user['profile_pic'] ?? '']);
            $_SESSION['user_id'] = $pdo->lastInsertId();
        }
    }

    $_SESSION['last_activity'] = time();

    // CRITICAL: Write session to disk before sending response
    session_write_close();

    // Log success
    logSecurityEvent($user['id'], $email, 'login_success', 'google', "Logged in as $userRole via portal $intent");

    // Notify admin of login activity
    require_once __DIR__ . '/../utils/notification-helper.php';
    $admin_id = getAdminUserId();
    if ($admin_id) {
        if ($userRole === 'client') {
            createClientLoginNotification($admin_id, $user['id'], $user['name'] ?? 'Client', $email);
        } elseif ($userRole === 'user') {
            createUserLoginNotification($admin_id, $user['id'], $user['name'] ?? 'User', $email);
        }
    }

    // Redirect according to the portal used to sign in, not the account role.
    // Admins and clients using the public users homepage must remain there.
    $redirect = '/index.html';
    if ($intent !== 'user' && $userRole === 'admin') {
        $redirect = '/admin/dashboard.html';
    } elseif ($intent !== 'user' && $userRole === 'client') {
        $redirect = '/client/dashboard.html';
    }

    $clientOnboarding = null;
    $clientProfileId = null;
    if ($userRole === 'client') {
        $clientProfileStmt = $pdo->prepare("SELECT id FROM clients WHERE client_auth_id = ? AND deleted_at IS NULL LIMIT 1");
        $clientProfileStmt->execute([$user['id']]);
        $clientProfileId = $clientProfileStmt->fetchColumn();
        if ($clientProfileId) $clientOnboarding = getClientOnboardingStatus($pdo, (int) $clientProfileId);
    }

    echo json_encode([
        'success' => true,
        'message' => ($clientOnboarding && !$clientOnboarding['can_create_events']) ? $clientOnboarding['notice'] : 'Signed in with Google',
        'onboarding' => $clientOnboarding,
        'token' => $token,
        'redirect' => $redirect,
        'user' => [
            'id' => $user['id'],
            'profile_id' => $clientProfileId,
            'verification_status' => $user['verification_status'] ?? null,
            'admin_status' => $user['admin_status'] ?? null,
            'onboarding' => $clientOnboarding,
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
            'token' => $token
        ]
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("[Google Auth Error] " . $e->getMessage() . " in " . $e->getFile() . ":" . $e->getLine());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Auth failed due to server error. Please try again.']);
}
