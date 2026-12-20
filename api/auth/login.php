<?php
// Enable error logging without breaking JSON output
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../../logs/php-errors.log');
error_reporting(E_ALL);

// Parse intent FIRST to set correct session name before ANY session initialization
$data = json_decode(file_get_contents("php://input"), true);
$intent = $auth_intent ?? (isset($data['intent']) ? $data['intent'] : 'client');

// Force normalization to remove trailing spaces or handle 'clients' -> 'client'
$intent = strtolower(trim($intent));
$intent = rtrim($intent, 's'); // e.g., 'clients' becomes 'client'

// Set session name BEFORE database.php which might access sessions
if (!in_array($intent, ['admin', 'client', 'user'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Invalid authentication path: ' . htmlspecialchars($intent)]);
    exit;
}

// Pre-initialize session with correct name to prevent auto-detection issues

// Set session name BEFORE database.php which might access sessions.
// Only when no session is active yet — renaming an active session is a no-op
// that previously logged a PHP warning on every login attempt.
$sessionName = 'EVENTRA_USER_SESS';
if ($intent === 'admin') {
    $sessionName = 'EVENTRA_ADMIN_SESS';
} elseif ($intent === 'client') {
    $sessionName = 'EVENTRA_CLIENT_SESS';
}
if (session_status() !== PHP_SESSION_ACTIVE && session_name() !== $sessionName) {
    session_name($sessionName);
}

// NOW send the JSON header
header('Content-Type: application/json');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers/auth-token-helper.php';
require_once __DIR__ . '/../../includes/helpers/client-onboarding.php';
require_once __DIR__ . '/../../server/config.php';
require_once __DIR__ . '/../../includes/helpers/entity-resolver.php';

// ── Rate limiting (brute-force protection) ─────────────────────────────────
// Keyed by client IP + identity so one IP cannot hammer many accounts and one
// account cannot be hammered from many IPs unnoticed. Fail-open on DB issues.
try {
    require_once __DIR__ . '/../../includes/middleware/rate-limit.php';
    $identityKey = strtolower((string) ($data['email'] ?? $data['username'] ?? 'anon'));
    $rl = RateLimiter::check(RateLimiter::getClientIP() . '|' . substr(md5($identityKey), 0, 16), 'login:' . $intent, 10, 900);
    if (!$rl['allowed']) {
        header('Retry-After: ' . (int) max(1, $rl['retry_after']));
        echo json_encode(['success' => false, 'message' => 'Too many login attempts. Please try again in ' . (int) ceil(max(1, $rl['retry_after']) / 60) . ' minute(s).']);
        exit;
    }
} catch (Throwable $rlEx) {
    error_log('[login.php] Rate limiter skipped: ' . $rlEx->getMessage());
}

$identity = $data['email'] ?? $data['username'] ?? null;
$password = $data['password'] ?? null;

if (!$identity || !$password) {
    $fieldLabel = ($intent === 'admin') ? 'Username' : 'Username/Email';
    echo json_encode(['success' => false, 'message' => "$fieldLabel and password are required."]);
    exit;
}

$remember_me = isset($data['remember_me']) && $data['remember_me'] === true;

try {
    // 1. Resolve Entity (Centralized Backend Decision)
    // For admin logins, usernames are stored lowercase — retry the lookup with
    // a lowercased identity so 'Admin' still matches 'admin' (emails stay
    // case-insensitive at the DB level for clients/users).
    // Resolve the account by identity first; portal intent must not hide an existing account with another valid role.
    $user = resolveEntity($identity);
    if (!$user && $intent === 'admin') {
        $user = resolveEntity(strtolower($identity));
    }

    if (!$user) {
        logSecurityEvent(null, $identity, 'login_failure', 'password', "Identity not found.");
        $fieldLabel = ($intent === 'admin') ? 'username' : 'email';
        echo json_encode(['success' => false, 'message' => "Invalid $fieldLabel or password."]);
        exit;
    }

    // 2. Validate Role Compatibility & Provider Policy
    $userRole = strtolower($user['role'] ?? '');
    $effectiveIntent = strtolower($intent);

    // Enforce role-specific portal entry
    // Shared user/mobile entry accepts any genuine role; the resolved DB role controls access.
    if (!in_array($userRole, ['admin', 'client', 'user'], true) || ($effectiveIntent !== 'user' && $userRole !== $effectiveIntent)) {
        logSecurityEvent($user['id'], $identity, 'login_failure', 'password', "Role mismatch: User is $userRole but tried as $effectiveIntent");
        echo json_encode(['success' => false, 'message' => 'This account cannot use this sign-in option. Please use the correct sign-in details.']);
        exit;
    }

    // Enforce Admin Local-Only Policy
    if ($userRole === 'admin' && $user['auth_provider'] !== 'local') {
        logSecurityEvent($user['id'], $identity, 'login_failure', 'password', "Admin account attempted login with non-local state.");
        echo json_encode(['success' => false, 'message' => "Admin accounts must use local authentication."]);
        exit;
    }

    // Account Status Check
    if (isset($user['is_active']) && $user['is_active'] == 0) {
        logSecurityEvent($user['id'], $identity, 'login_failure', 'password', "Account is inactive.");
        echo json_encode(['success' => false, 'message' => "Your account is inactive. Please contact support."]);
        exit;
    }

    // Check account lock BEFORE password verification (timing attack prevention)
    if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
        echo json_encode(['success' => false, 'message' => 'Account is temporarily locked. Please try again later.']);
        exit;
    }

    // Password check. For ADMIN accounts the comparison is case-insensitive
    // (business decision 2026-09-23: the admin password is lowercase, so typed
    // variants must still verify). bcrypt is case-sensitive, so we verify the
    // password as typed first, then fall back to its lowercase form.
    // Clients/users remain strictly case-sensitive.
    $passwordMatches = password_verify($password, $user['password']);
    if (!$passwordMatches && $userRole === 'admin') {
        $passwordMatches = password_verify(strtolower($password), $user['password']);
    }

    if ($passwordMatches) {
        // --- 3. Enforce Auth Policy ---
        $policy = getAuthPolicy($userRole, 'password', $user);
        if (!$policy['allowed']) {
            logSecurityEvent($user['id'], $identity, 'login_failure', 'password', "Policy Violation: " . $policy['message']);
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => $policy['message']]);
            exit;
        }

        // --- CLIENT LOGIN OTP FLOW ---
        if ($userRole === 'client') {
            $otp = sprintf("%06d", random_int(0, 999999));
            $otp_hash = hash_hmac('sha256', $otp, 'eventout-login-otp-' . $user['id']);
            $otp_expires_at = date('Y-m-d H:i:s', strtotime('+10 minutes'));

            $pdo = getPDO();
            $pdo->prepare("UPDATE clients SET email = ? WHERE client_auth_id = ?")->execute([$user['email'], $user['id']]);
            $pdo->prepare("DELETE FROM auth_tokens WHERE auth_id = ? AND type = 'otp'")->execute([$user['id']]);
            $stmt = $pdo->prepare("INSERT INTO auth_tokens (auth_id, token, expires_at, type) VALUES (?, ?, ?, 'otp')");
            $stmt->execute([$user['id'], $otp_hash, $otp_expires_at]);

            require_once __DIR__ . '/../../includes/helpers/email-helper.php';
            require_once __DIR__ . '/../../includes/helpers/response-helper.php';

            $userEmail = $user['email'];
            $userName = $user['name'] ?? 'Client';

            finishResponseThen(json_encode([
                'success' => true,
                'otp_required' => true,
                'next_step' => 'otp_verification',
                'message' => 'A verification code has been sent to your email.',
                'user_email' => $userEmail,
                'auth_id' => $user['id']
            ]), function () use ($userEmail, $userName, $otp) {
                EmailHelper::sendVerificationOTP($userEmail, $userName, $otp, 'complete your sign in', 10);
            });
            exit;
        }

        // Reset failed attempts on success
        $pdo->prepare("UPDATE auth_accounts SET failed_attempts = 0, last_login_at = NOW(), is_online = 1 WHERE id = ?")->execute([$user['id']]);

        // Update role-specific status when user logs in
        // 30-day access-token lifetime for admin, client and user accounts.
        $expires_in = '+30 days';
        $expires_at = date('Y-m-d H:i:s', strtotime($expires_in));

        // Generate a new access token
        $token = bin2hex(random_bytes(32));

        // Preserve other active devices; keep at most five recent 30-day sessions.
        $stmt = $pdo->prepare("INSERT INTO auth_tokens (auth_id, token, expires_at, type) VALUES (?, ?, ?, 'access')");
        $stmt->execute([$user['id'], $token, $expires_at]);
        pruneRecentAccessTokens($pdo, (int) $user['id'], 5);

        // 4. Set Entity-Scoped Session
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

        // Ensure session is initialized
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        // Regenerate session ID for security, but preserve critical data
        if (session_status() === PHP_SESSION_ACTIVE) {
            // Save old CSRF token before regenerating
            $oldCsrfToken = $_SESSION['csrf_token'] ?? null;

            // Regenerate session ID with delete_old_session = true
            session_regenerate_id(true);

            // Restore CSRF token if it existed
            if ($oldCsrfToken) {
                $_SESSION['csrf_token'] = $oldCsrfToken;
            }
        }

        // Strict Role-Specific Session Keys + Universal auth_id
        $_SESSION['auth_id'] = $user['id']; // Global auth account ID
        $profileId = null;
        if ($userRole === 'admin') {
            $stmt = $pdo->prepare("SELECT id FROM admins WHERE admin_auth_id = ?");
            $stmt->execute([$user['id']]);
            $adminId = $stmt->fetchColumn();
            if ($adminId) {
                $_SESSION['admin_id'] = $adminId;
                $profileId = (int)$adminId;
            } else {
                $stmt = $pdo->prepare("INSERT INTO admins (admin_auth_id, name) VALUES (?, ?)");
                $stmt->execute([$user['id'], $user['name'] ?? 'Admin']);
                $_SESSION['admin_id'] = $pdo->lastInsertId();
                $profileId = (int)$_SESSION['admin_id'];
            }
        } elseif ($userRole === 'client') {
            $stmt = $pdo->prepare("SELECT id FROM clients WHERE client_auth_id = ?");
            $stmt->execute([$user['id']]);
            $clientId = $stmt->fetchColumn();
            if ($clientId) {
                $_SESSION['client_id'] = $clientId;
                $profileId = (int)$clientId;
            } else {
                $stmt = $pdo->prepare("INSERT INTO clients (client_auth_id, name, business_name, email) VALUES (?, ?, ?, ?)");
                $stmt->execute([$user['id'], $user['name'] ?? 'Client', $user['business_name'] ?? '', $user['email'] ?? null]);
                $_SESSION['client_id'] = $pdo->lastInsertId();
                $profileId = (int)$_SESSION['client_id'];
            }
        } elseif ($userRole === 'user') {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE user_auth_id = ?");
            $stmt->execute([$user['id']]);
            $userId = $stmt->fetchColumn();
            if ($userId) {
                $_SESSION['user_id'] = $userId;
                $profileId = (int)$userId;
            } else {
                $stmt = $pdo->prepare("INSERT INTO users (user_auth_id, name) VALUES (?, ?)");
                $stmt->execute([$user['id'], $user['name'] ?? 'User']);
                $_SESSION['user_id'] = $pdo->lastInsertId();
                $profileId = (int)$_SESSION['user_id'];
            }
        }

        $_SESSION['user_role'] = $userRole;
        $_SESSION['role'] = $userRole; // Normalize for legacy API support
        $_SESSION['auth_token'] = $token;
        $_SESSION['last_activity'] = time();

        // CRITICAL: Write session to disk before sending response
        session_write_close();

        // Log success
        logSecurityEvent($user['id'], $identity, 'login_success', 'password', "Logged in as $userRole (Role ID: " . ($_SESSION[$userRole . '_id'] ?? 'N/A') . ") via portal $effectiveIntent");

        // Notify admin of login activity
        require_once __DIR__ . '/../utils/notification-helper.php';
        $admin_id = getAdminUserId();
        if ($admin_id) {
            if ($userRole === 'client') {
                createClientLoginNotification($admin_id, $user['id'], $user['name'] ?? 'Client', $identity);
            } elseif ($userRole === 'user') {
                createUserLoginNotification($admin_id, $user['id'], $user['name'] ?? 'User', $identity);
            } elseif ($userRole === 'admin') {
                createAdminLoginNotification($user['id']);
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

        // Fetch fresh user profile directly from database for clean hydration
        $freshProfile = [];
        if ($userRole === 'user') {
            $stmtProfile = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $stmtProfile->execute([$profileId]);
            $freshProfile = $stmtProfile->fetch(PDO::FETCH_ASSOC) ?: [];
        } elseif ($userRole === 'client') {
            $stmtProfile = $pdo->prepare("SELECT * FROM clients WHERE id = ?");
            $stmtProfile->execute([$profileId]);
            $freshProfile = $stmtProfile->fetch(PDO::FETCH_ASSOC) ?: [];
        } elseif ($userRole === 'admin') {
            $stmtProfile = $pdo->prepare("SELECT * FROM admins WHERE id = ?");
            $stmtProfile->execute([$profileId]);
            $freshProfile = $stmtProfile->fetch(PDO::FETCH_ASSOC) ?: [];
        }
        $clientOnboarding = null;
        if ($userRole === 'client' && $profileId) {
            $clientOnboarding = getClientOnboardingStatus($pdo, (int) $profileId);
        }

        echo json_encode([
            'success' => true,
            'next_step' => 'complete',
            'message' => ($clientOnboarding && !$clientOnboarding['can_create_events']) ? $clientOnboarding['notice'] : 'Login successful',
            'onboarding' => $clientOnboarding,
            'role' => $userRole,
            'redirect' => $redirect,
            'user' => [
                'id' => $user['id'],
                'profile_id' => $profileId,
                'name' => $freshProfile['name'] ?? $user['name'],
                'email' => $user['email'],
                'phone' => $freshProfile['phone'] ?? $user['phone'] ?? null,
                'dob' => $freshProfile['dob'] ?? $user['dob'] ?? null,
                'gender' => $freshProfile['gender'] ?? $user['gender'] ?? null,
                'address' => $freshProfile['address'] ?? $user['address'] ?? null,
                'city' => $freshProfile['city'] ?? $user['city'] ?? null,
                'state' => $freshProfile['state'] ?? $user['state'] ?? null,
                'country' => $freshProfile['country'] ?? $user['country'] ?? null,
                'role' => $userRole,
                'verification_status' => $freshProfile['verification_status'] ?? null,
                'admin_status' => $freshProfile['admin_status'] ?? null,
                'onboarding' => $clientOnboarding,
                'custom_id' => $freshProfile['custom_id'] ?? $user['custom_id'] ?? null,
                'bvn' => $freshProfile['bvn'] ?? $user['bvn'] ?? null,
                'bvn_verified' => (int)(json_decode($freshProfile['metadata'] ?? '{}', true)['bvn_verified'] ?? 0),
                'profile_pic' => (function ($pic) {
                    if (!$pic) {
                        return null;
                    }
                    if (preg_match('/^(https?:\/\/|data:)/i', $pic)) {
                        return $pic;
                    }
                    return '/' . ltrim($pic, '/');
                })($freshProfile['profile_pic'] ?? $user['profile_pic'] ?? null),
                'profile_image' => (function ($pic) {
                    if (!$pic) {
                        return null;
                    }
                    if (preg_match('/^(https?:\/\/|data:)/i', $pic)) {
                        return $pic;
                    }
                    return '/' . ltrim($pic, '/');
                })($freshProfile['profile_pic'] ?? $user['profile_pic'] ?? null),
                'token' => $token
            ]
        ]);
        exit;
    } else {
        // Increment failed attempts
        $pdo->prepare("UPDATE auth_accounts SET failed_attempts = failed_attempts + 1 WHERE id = ?")->execute([$user['id']]);

        // Lock account if failures exceed threshold
        if (($user['failed_attempts'] ?? 0) >= 5) {
            $lockTime = date('Y-m-d H:i:s', strtotime('+15 minutes'));
            $pdo->prepare("UPDATE auth_accounts SET locked_until = ? WHERE id = ?")->execute([$lockTime, $user['id']]);
        }

        logSecurityEvent($user['id'], $identity, 'login_failure', 'password', "Invalid password.");
        $fieldLabel = ($intent === 'admin') ? 'username' : 'email';
        echo json_encode(['success' => false, 'message' => "Invalid $fieldLabel or password."]);
    }
} catch (Throwable $e) {
    error_log("[" . date('Y-m-d H:i:s') . "] AUTH ERROR in " . __FILE__ . ":" . __LINE__ . " - " . $e->getMessage() . "\nStack trace:\n" . $e->getTraceAsString());
    echo json_encode(['success' => false, 'message' => 'Database error occurred']);
}