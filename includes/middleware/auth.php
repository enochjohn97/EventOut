<?php

/**
 * Legacy Auth Middleware Wrapper
 * Refactored to use the new MVC-based authentication system.
 * Use App\Core\Router and middleware instead for new code.
 */

require_once __DIR__ . '/../../server/config.php';
// database.php is loaded lazily by functions that need DB access to avoid opening connections on every include
// require_once __DIR__ . '/../../config/database.php';

/**
 * Polyfill for getallheaders() - required for InfinityFree and some shared hosting
 * Returns all HTTP headers as an associative array
 */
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

/**
 * Get Bearer Token from Authorization header (Robust - works on shared hosting)
 */
function getBearerToken()
{
    // Explicit credentials sent with THIS request are always authoritative.
    // Mobile apps send Authorization and X-Access-Token. Read these before
    // any token cached in a PHP session, which may belong to an older login.
    if (!empty($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/^Bearer\s+(\S+)$/i', trim($_SERVER['HTTP_AUTHORIZATION']), $m)) {
        return $m[1];
    }
    if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && preg_match('/^Bearer\s+(\S+)$/i', trim($_SERVER['REDIRECT_HTTP_AUTHORIZATION']), $m)) {
        return $m[1];
    }
    foreach (['HTTP_X_ACCESS_TOKEN', 'HTTP_ACCESS_TOKEN', 'HTTP_X_EVENTRA_TOKEN'] as $serverKey) {
        if (!empty($_SERVER[$serverKey])) return trim((string)$_SERVER[$serverKey]);
    }

    // Some SAPIs expose request headers only through getallheaders().
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach (['Authorization', 'authorization'] as $key) {
            $value = $headers[$key] ?? null;
            if ($value && preg_match('/^Bearer\s+(\S+)$/i', trim($value), $m)) return $m[1];
        }
        foreach (['X-Access-Token', 'x-access-token', 'Access-Token', 'access-token', 'X-Eventra-Token'] as $key) {
            if (!empty($headers[$key])) return trim((string)$headers[$key]);
        }
    }

    // Only use a PHP-session token when the current request supplied no
    // explicit credential. This preserves browser sessions without allowing
    // stale cached values to shadow fresh mobile credentials.
    if (!empty($_SESSION['api_token'])) return (string)$_SESSION['api_token'];
    if (!empty($_SESSION['auth_token'])) return (string)$_SESSION['auth_token'];

    return null;
}

/**
 * Validate Bearer token and return auth_id
 */
function validateBearerToken($requiredRole = null)
{
    $token = getBearerToken();
    if (!$token) {
        return null;
    }

    try {
        // Lazy-load PDO only when needed
        if (!function_exists('getPDO')) {
            require_once __DIR__ . '/../../config/database.php';
        }
        $pdo = getPDO();

        $stmt = $pdo->prepare("
            SELECT at.auth_id, aa.role, aa.is_active, aa.deleted_at
            FROM auth_tokens at
            JOIN auth_accounts aa ON at.auth_id = aa.id
            WHERE at.token = ? 
                AND at.type = 'access' 
                AND at.expires_at > NOW() 
                AND COALESCE(at.revoked, 0) = 0
            LIMIT 1
        ");
        $stmt->execute([$token]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$result) {
            return null;
        }

        if ($result['deleted_at'] || !$result['is_active']) {
            return null;
        }

        if ($requiredRole) {
            if (is_array($requiredRole)) {
                if (!in_array($result['role'], $requiredRole)) {
                    return null;
                }
            } elseif ($result['role'] !== $requiredRole) {
                return null;
            }
        }

        // Sliding 30-day mobile/web access-token lifetime. Extend only the
        // exact token that was just validated, and only while it remains active.
        // This prevents an active app session from expiring after a fixed 30 days.
        $pdo->prepare("UPDATE auth_tokens SET expires_at = DATE_ADD(NOW(), INTERVAL 30 DAY) WHERE token = ? AND auth_id = ? AND type = 'access' AND COALESCE(revoked, 0) = 0")
            ->execute([getBearerToken(), $result['auth_id']]);

        $pdo->prepare("UPDATE auth_accounts SET last_seen = NOW() WHERE id = ?")
            ->execute([$result['auth_id']]);

        return $result['auth_id'];
    } catch (PDOException $e) {
        // Treat DB failures as service unavailable for API endpoints
        error_log("Auth DB error: " . $e->getMessage());
        if (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/api/') !== false) {
            if (!headers_sent()) header('Content-Type: application/json');
            http_response_code(503);
            echo json_encode(['success' => false, 'message' => 'Service temporarily unavailable.']);
            exit;
        }
        return null;
    } catch (Exception $e) {
        return null;
    }
}

function checkAuth($requiredRole = null)
{
    // Ensure session is started
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../../server/config.php';
    }

    // 1. Prefer an explicitly supplied mobile/API Bearer token over any
    // browser session cookie. A stale cookie must never override the account
    // whose token the mobile app sent, even when both accounts share a role.
    $hasBearerCredential = (getBearerToken() !== null && getBearerToken() !== '');
    $role = $hasBearerCredential ? null : ($_SESSION['role'] ?? null);
    $userId = null;

    if (!$hasBearerCredential && $role) {
        // Strict Role Verification Hardening
        if ($requiredRole && (is_array($requiredRole) ? !in_array($role, $requiredRole) : $role !== $requiredRole)) {
            $userId = null;
            $role = null;
        } else {
            $userId = $_SESSION[$role . '_id'] ?? null;
        }
    }

    // 2. Fallback to Bearer token authentication only if session is missing
    if (!$userId) {
        $auth_id = validateBearerToken($requiredRole);
        if ($auth_id) {
            try {
                if (!function_exists('getPDO')) {
                    require_once __DIR__ . '/../../config/database.php';
                }
                $pdo = getPDO();

                // Set session variables for Bearer token auth
                $stmt = $pdo->prepare("SELECT id, role, is_active, deleted_at FROM auth_accounts WHERE id = ?");
                $stmt->execute([$auth_id]);
                $user = $stmt->fetch(PDO::FETCH_ASSOC);

                if (!$user) {
                    error_log("[checkAuth] Auth ID $auth_id not found in auth_accounts.");
                    return null;
                }

                // `$requiredRole` is often an array (e.g. ['user','admin','client']).
                // Comparing a string role against that array made every such
                // endpoint reject a valid Bearer token, so compare membership.
                $roleAllowed = !$requiredRole
                    || (is_array($requiredRole)
                        ? in_array($user['role'], $requiredRole, true)
                        : $user['role'] === $requiredRole);
                if (!$roleAllowed) {
                    error_log("[checkAuth] Role mismatch for $auth_id: expected " . (is_array($requiredRole) ? implode('|', $requiredRole) : $requiredRole) . ", got " . $user['role']);
                    return null;
                }
                
                if (!$user['is_active'] || $user['deleted_at']) {
                    error_log("[checkAuth] User $auth_id is inactive or deleted.");
                    return null;
                }
                    
                    $role = $user['role'];
                    
                    // Set auth_id and role in session
                    $_SESSION['auth_id'] = $auth_id;
                    $_SESSION['user_role'] = $role;
                    $_SESSION['role'] = $role;
                    
                    // Get the profile-specific ID
                    $profileId = null;
                    if ($role === 'admin') {
                        $stmt = $pdo->prepare("SELECT id FROM admins WHERE admin_auth_id = ? LIMIT 1");
                        $stmt->execute([$auth_id]);
                        $profileId = $stmt->fetchColumn();
                        if ($profileId) $_SESSION['admin_id'] = $profileId;
                    } elseif ($role === 'client') {
                        $stmt = $pdo->prepare("SELECT id FROM clients WHERE client_auth_id = ? LIMIT 1");
                        $stmt->execute([$auth_id]);
                        $profileId = $stmt->fetchColumn();
                        if ($profileId) $_SESSION['client_id'] = $profileId;
                    } else { // user
                        $stmt = $pdo->prepare("SELECT id FROM users WHERE user_auth_id = ? LIMIT 1");
                        $stmt->execute([$auth_id]);
                        $profileId = $stmt->fetchColumn();
                        if ($profileId) $_SESSION['user_id'] = $profileId;
                    }
                    
                    $userId = $profileId ?? $auth_id;
                } catch (PDOException $e) {
                error_log("Auth DB error: " . $e->getMessage());
                if (isset($_SERVER['REQUEST_URI']) && strpos($_SERVER['REQUEST_URI'], '/api/') !== false) {
                    if (!headers_sent()) header('Content-Type: application/json');
                    http_response_code(503);
                    echo json_encode(['success' => false, 'message' => 'Service temporarily unavailable.']);
                    exit;
                }
                return null;
            }
        }
    }

    $hasAuthorizedRole = true;
    if ($requiredRole) {
        if (is_array($requiredRole)) {
            $hasAuthorizedRole = in_array($role, $requiredRole);
        } else {
            $hasAuthorizedRole = ($role === $requiredRole);
        }
    }

    if (!$userId || !$hasAuthorizedRole) {
        // Check if it's an API request first to avoid redirect loops on AJAX calls
        if (strpos($_SERVER['REQUEST_URI'], '/api/') !== false || (isset($_SERVER['HTTP_ACCEPT']) && strpos($_SERVER['HTTP_ACCEPT'], 'application/json') !== false)) {
            // Missing/expired authentication is 401; reserve 403 for a
            // signed-in account that lacks the endpoint's required role.
            http_response_code(!$userId ? 401 : 403);
            header('Content-Type: application/json');
            $reason = !$userId
                ? 'Your session has expired. Please sign in again.'
                : 'You do not have permission to access this. Please use the correct account.';
            echo json_encode([
                'success' => false,
                'message' => $reason
            ]);
            exit;
        }

        $loginPath = ($requiredRole === 'client') ? '/client/login' : (($requiredRole === 'admin') ? '/admin/login' : '/user/login');
        header("Location: " . SITE_URL . $loginPath);
        exit;
    }

    return $userId;
}

/**
 * Returns the global authentication account ID (auth_accounts.id)
 *
 * @return int|null
 */
function getAuthId()
{
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../../config/session-config.php';
    }
    return $_SESSION['auth_id'] ?? null;
}

function currentSessionRole()
{
    $role = $_SESSION['user_role'] ?? $_SESSION['role'] ?? null;
    if (!empty($role)) {
        return $role;
    }

    // Bearer-token requests start a fresh session per call on some hosts, so
    // recover a missing role from the authenticated account.
    $authId = $_SESSION['auth_id'] ?? null;
    if (!$authId) {
        return null;
    }

    try {
        if (!function_exists('getPDO')) {
            require_once __DIR__ . '/../../config/database.php';
        }
        $pdo = getPDO();
        $stmt = $pdo->prepare("SELECT role FROM auth_accounts WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$authId]);
        $role = $stmt->fetchColumn();
        if ($role) {
            $_SESSION['user_role'] = $role;
            $_SESSION['role'] = $role;
        }
        return $role ?: null;
    } catch (Throwable $e) {
        error_log('[currentSessionRole] ' . $e->getMessage());
        return null;
    }
}

function adminMiddleware()
{
    return checkAuth('admin');
}
function clientMiddleware()
{
    return checkAuth('client');
}
function userMiddleware()
{
    return checkAuth('user');
}

/**
 * Optional Auth Check
 * Returns the user ID if a session exists, or null otherwise.
 * Does not redirect or terminate the script.
 */
function checkAuthOptional()
{
    // Ensure session is started
    if (session_status() === PHP_SESSION_NONE) {
        require_once __DIR__ . '/../../server/config.php';
    }

    // An explicit Bearer credential is authoritative. If it is invalid,
    // do not silently fall back to a different browser-cookie identity.
    $hasBearerCredential = (getBearerToken() !== null && getBearerToken() !== '');
    $auth_id = $hasBearerCredential ? validateBearerToken() : null;
    if ($hasBearerCredential && !$auth_id) {
        return null;
    }
    if ($auth_id) {
        try {
            if (!function_exists('getPDO')) {
                require_once __DIR__ . '/../../config/database.php';
            }
            $pdo = getPDO();
            // Sync session if token is valid
            $stmt = $pdo->prepare("SELECT role FROM auth_accounts WHERE id = ?");
            $stmt->execute([$auth_id]);
            $role = $stmt->fetchColumn();
            
            if ($role) {
                $_SESSION['auth_id'] = $auth_id;
                $_SESSION['role'] = $role;
                $_SESSION['user_role'] = $role;
                
                // Get profile ID
                $profileTable = ($role === 'client') ? 'clients' : (($role === 'admin') ? 'admins' : 'users');
                $authCol = ($role === 'client') ? 'client_auth_id' : (($role === 'admin') ? 'admin_auth_id' : 'user_auth_id');
                
                $stmt = $pdo->prepare("SELECT id FROM $profileTable WHERE $authCol = ? LIMIT 1");
                $stmt->execute([$auth_id]);
                $profileId = $stmt->fetchColumn();
                
                if ($profileId) {
                    $_SESSION[$role . '_id'] = $profileId;
                    return $profileId;
                }
            }
            return $auth_id;
        } catch (PDOException $e) {
            // On DB failure, don't crash — return null (optional check)
            error_log("Auth optional DB error: " . $e->getMessage());
            return null;
        }
    }

    // Fall back to existing session
    $role = $_SESSION['role'] ?? null;
    $userId = $_SESSION[$role . '_id'] ?? null;

    return $userId;
}
