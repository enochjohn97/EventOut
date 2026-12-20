<?php

header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Cache-Control: post-check=0, pre-check=0', false);
header('Pragma: no-cache');
error_reporting(0); // Suppress warnings for clean JSON output
ini_set('display_errors', 0);
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers/entity-resolver.php';
require_once __DIR__ . '/../../includes/helpers/client-onboarding.php';

// Polyfill for getallheaders() - required for InfinityFree and some shared hosting
if (!function_exists('getallheaders')) {
    function getallheaders()
    {
        $headers = [];
        
        // Check for Apache's mod_php or CGI
        if (function_exists('apache_request_headers')) {
            return apache_request_headers();
        }
        
        // Manual header collection from $_SERVER (works for CGI, FastCGI, etc.)
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) === 'HTTP_') {
                // Convert HTTP_X_FORWARDED_FOR to X-Forwarded-For
                $header = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));
                $headers[$header] = $value;
            } elseif (in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'])) {
                // These don't have HTTP_ prefix but are still headers
                $header = str_replace('_', '-', ucwords(strtolower($name)));
                $headers[$header] = $value;
            }
        }
        
        return $headers;
    }
}

// 1. Resolve Portal Intent from Headers for Correct Session Targeting
$headers = getallheaders();
$portal = $_GET['portal'] ?? $_SERVER['HTTP_X_EVENTRA_PORTAL'] ?? $headers['X-Eventra-Portal'] ?? $headers['x-eventra-portal'] ?? null;

// Fallback: detect from Referer for reliability on client-side redirects
if (!$portal) {
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    if (strpos($referer, '/admin/') !== false) {
        $portal = 'admin';
    } elseif (strpos($referer, '/client/') !== false) {
        $portal = 'client';
    } elseif (!empty($_COOKIE['EVENTRA_ADMIN_SESS'])) {
        $portal = 'admin';
    } elseif (!empty($_COOKIE['EVENTRA_CLIENT_SESS'])) {
        $portal = 'client';
    } elseif (!empty($_COOKIE['EVENTRA_USER_SESS'])) {
        $portal = 'user';
    }
}

// 2. Set Role-Specific Session Name BEFORE starting session
$expectedSessionName = 'EVENTRA_USER_SESS';
if ($portal === 'admin') {
    $expectedSessionName = 'EVENTRA_ADMIN_SESS';
} elseif ($portal === 'client') {
    $expectedSessionName = 'EVENTRA_CLIENT_SESS';
}

if (session_name() !== $expectedSessionName) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_name($expectedSessionName);
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// --- Resolve session state ---
$sessionRole = $_SESSION['user_role'] ?? $_SESSION['role'] ?? null;
$token       = $_SESSION['auth_token'] ?? null;
// $authId is auth_accounts.id — used to verify the token in the DB
$authId      = $_SESSION['auth_id'] ?? null;
// $user_id is the role-specific profile ID (admins.id, clients.id, users.id)
$user_id     = null;

if ($sessionRole === 'admin') {
    $user_id = $_SESSION['admin_id'] ?? null;
} elseif ($sessionRole === 'client') {
    $user_id = $_SESSION['client_id'] ?? null;
} else {
    $user_id = $_SESSION['user_id'] ?? null;
}

// Mobile Bearer credentials are authoritative. Never let an older browser
// session cookie override the token that the app explicitly sent.
$authHeader = $headers['Authorization']
    ?? $headers['authorization']
    ?? $_SERVER['HTTP_AUTHORIZATION']
    ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
    ?? '';
$bearerToken = null;
if (preg_match('/Bearer\s+(\S+)/i', $authHeader, $matches)) {
    $bearerToken = $matches[1];
} elseif (!empty($headers['X-Access-Token'])) {
    $bearerToken = $headers['X-Access-Token'];
} elseif (!empty($headers['x-access-token'])) {
    $bearerToken = $headers['x-access-token'];
} elseif (!empty($_SERVER['HTTP_X_ACCESS_TOKEN'])) {
    $bearerToken = $_SERVER['HTTP_X_ACCESS_TOKEN'];
} elseif (!empty($_SERVER['HTTP_ACCESS_TOKEN'])) {
    $bearerToken = $_SERVER['HTTP_ACCESS_TOKEN'];
} elseif (!empty($_SERVER['HTTP_X_EVENTRA_TOKEN'])) {
    $bearerToken = $_SERVER['HTTP_X_EVENTRA_TOKEN'];
}
$token = $bearerToken ?: ($_GET['token'] ?? $_SESSION['auth_token'] ?? null);

// Portal is only an expected-role restriction, never proof of identity.
$expectedRole = in_array($portal, ['admin', 'client'], true)
    ? $portal
    : null; // Shared user homepage accepts every valid role.

// Always derive identity and role from the actual access token.
if ($token) {
    $stmt = $pdo->prepare("
        SELECT t.auth_id, a.role, a.is_active, a.deleted_at
        FROM auth_tokens t
        INNER JOIN auth_accounts a ON a.id = t.auth_id
        WHERE t.token = ?
          AND t.type = 'access'
          AND t.expires_at > NOW()
          AND COALESCE(t.revoked, 0) = 0
        LIMIT 1
    ");
    $stmt->execute([$token]);
    $tokenRow = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$tokenRow ||
        !$tokenRow['is_active'] ||
        $tokenRow['deleted_at']
    ) {
        $authId = null;
        $user_id = null;
        $sessionRole = null;
    } else {
        $authId = (int) $tokenRow['auth_id'];
        $sessionRole = strtolower($tokenRow['role']);

        if ($expectedRole && $sessionRole !== $expectedRole) {
            $authId = null;
            $user_id = null;
            $sessionRole = null;
        } elseif ($sessionRole === 'admin') {
            $s2 = $pdo->prepare(
                "SELECT id FROM admins WHERE admin_auth_id = ? LIMIT 1"
            );
        } elseif ($sessionRole === 'client') {
            $s2 = $pdo->prepare(
                "SELECT id FROM clients WHERE client_auth_id = ? LIMIT 1"
            );
        } elseif ($sessionRole === 'user') {
            $s2 = $pdo->prepare(
                "SELECT id FROM users WHERE user_auth_id = ? LIMIT 1"
            );
        } else {
            $authId = null;
            $user_id = null;
            $sessionRole = null;
        }

        if ($authId && $sessionRole) {
            $s2->execute([$authId]);
            $user_id = $s2->fetchColumn();

            if (!$user_id) {
                $authId = null;
                $user_id = null;
                $sessionRole = null;
            }
        }
    }
}
if (!$sessionRole || !$user_id || !$authId || !$token) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

try {
    // Verify the token against the auth_accounts.id (NOT the profile id)
    $stmt = $pdo->prepare("
        SELECT a.id, a.email, a.role, a.is_active
        FROM auth_accounts a
        INNER JOIN auth_tokens t ON a.id = t.auth_id
        WHERE t.token = ?
          AND a.id = ?
          AND t.type = 'access'
          AND t.expires_at > NOW()
          AND COALESCE(t.revoked, 0) = 0
          AND a.is_active = 1
          AND a.deleted_at IS NULL
    ");
    $stmt->execute([$token, $authId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$account ||
        strtolower($account['role']) !== strtolower($sessionRole) ||
        ($expectedRole && strtolower($account['role']) !== $expectedRole)
    ) {
        echo json_encode(['success' => false, 'message' => 'Invalid session']);
        exit;
    }

    // Sliding 30-day renewal applies here too: this endpoint validates the
    // mobile client session directly and does not pass through auth middleware.
    $pdo->prepare("UPDATE auth_tokens SET expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE token = ? AND auth_id = ? AND type = 'access' AND COALESCE(revoked, 0) = 0")
        ->execute([$token, $account['id']]);
    $pdo->prepare("UPDATE auth_accounts SET last_seen = NOW() WHERE id = ?")->execute([$account['id']]);

    $user = resolveEntity($account['id'], $account['role']) ?? resolveEntity($account['email'], $account['role']);

    if (!$user || empty($user['profile_id'])) {
        http_response_code(403);
        echo json_encode([
            'success' => false,
            'message' => 'Your account profile could not be verified. Please contact support.'
        ]);
        exit;
    }

    // Persist verified session state
    if (session_status() === PHP_SESSION_ACTIVE) {
        $_SESSION['auth_id'] = $account['id'];
        $_SESSION['user_role'] = strtolower($account['role']);
        $_SESSION['role'] = strtolower($account['role']);
        $_SESSION['auth_token'] = $token;
        if (strtolower($account['role']) === 'admin') {
            $_SESSION['admin_id'] = $user['profile_id'] ?? $user_id;
        } elseif (strtolower($account['role']) === 'client') {
            $_SESSION['client_id'] = $user['profile_id'] ?? $user_id;
        } else {
            $_SESSION['user_id'] = $user['profile_id'] ?? $user_id;
        }
        $_SESSION['last_activity'] = time();
        session_write_close();
    }

    $clientOnboarding = null;
    if (strtolower($account['role']) === 'client') {
        $clientOnboarding = getClientOnboardingStatus($pdo, (int) ($user['profile_id'] ?? $user_id));
    }

    echo json_encode([
        'success' => true,
        'message' => ($clientOnboarding && !$clientOnboarding['can_create_events']) ? $clientOnboarding['notice'] : 'Session valid',
        'onboarding' => $clientOnboarding,
        'user' => [
            'id'            => $user['id'],
            'profile_id'    => $user['profile_id'] ?? $user_id,
            'name'          => $user['name'],
            'email'         => $user['email'],
            'phone'         => $user['phone'] ?? null,
            'role'          => $user['role'],
            'verification_status' => $user['verification_status'] ?? null,
            'admin_status' => $clientOnboarding['admin_status'] ?? null,
            'onboarding' => $clientOnboarding,
            'dob'           => $user['dob'] ?? null,
            'gender'        => $user['gender'] ?? null,
            'country'       => $user['country'] ?? null,
            'city'          => $user['city'] ?? null,
            'state'         => $user['state'] ?? null,
            'address'       => $user['address'] ?? null,
            'profile_pic'   => (function ($pic) {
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
            'custom_id'     => $user['custom_id'] ?? null,
            'bvn'           => $user['bvn'] ?? null,
            'bvn_verified'  => (int)(json_decode($user['metadata'] ?? '{}', true)['bvn_verified'] ?? 0),
            'token'         => $token
        ]
    ]);
} catch (PDOException $e) {
    error_log('[check-session.php] Database error: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Service temporarily unavailable']);
}
