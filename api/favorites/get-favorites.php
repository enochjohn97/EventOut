<?php

/**
 * List User Favorites API
 * Returns all favorited events for the authenticated user.
 */

header('Content-Type: application/json');
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/middleware/auth.php';

// Resolve any authenticated mobile role first. Admin/client accounts can
// browse the public app, but only an attendee profile owns favorite rows.
checkAuthOptional();
$auth_id = $_SESSION['auth_id'] ?? null;
if (!$auth_id) {
    $token = getBearerToken();
    if ($token) $auth_id = validateBearerToken();
}

if (!$auth_id) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in to view favorites.']);
    exit;
}

$stmt = $pdo->prepare('SELECT id FROM users WHERE user_auth_id = ? AND deleted_at IS NULL LIMIT 1');
$stmt->execute([$auth_id]);
$user_id = $stmt->fetchColumn();
if (!$user_id) {
    // A valid client/admin login is not an expired session. Such accounts do
    // not have attendee favorites unless an attendee profile exists.
    echo json_encode(['success' => true, 'events' => [], 'total' => 0, 'page' => 1, 'limit' => (int)($_GET['limit'] ?? 20)]);
    exit;
}

$page = max(1, (int)($_GET['page'] ?? 1));
$limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
$offset = ($page - 1) * $limit;

try {
    $countStmt = $pdo->prepare('
        SELECT COUNT(*) FROM favorites f
        JOIN events e ON f.event_id = e.id
        WHERE f.user_id = ? AND e.deleted_at IS NULL AND e.status = \'published\'
          AND (e.event_date IS NULL OR e.event_date >= CURDATE())
    ');
    $countStmt->execute([$user_id]);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT e.*,
            c.business_name AS organizer_name,
            c.profile_pic AS client_profile_pic,
            c.verification_status,
            (c.verification_status = 'verified') AS is_verified,
            1 AS is_favorite
        FROM favorites f
        JOIN events e ON f.event_id = e.id
        LEFT JOIN clients c ON e.client_id = c.id
        WHERE f.user_id = ?
          AND e.deleted_at IS NULL
          AND e.status = 'published'
          AND (e.event_date IS NULL OR e.event_date >= CURDATE())
        ORDER BY f.created_at DESC
        LIMIT ? OFFSET ?
    ");
    $stmt->bindValue(1, $user_id, PDO::PARAM_INT);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->bindValue(3, $offset, PDO::PARAM_INT);
    $stmt->execute();
    $events = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $baseUrl = rtrim($_ENV['APP_URL'] ?? '', '/');
    if ($baseUrl === '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $baseUrl = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    $events = array_map(static function ($ev) use ($baseUrl) {
        if (!empty($ev['metadata'])) {
            $meta = json_decode($ev['metadata'], true);
            if (is_array($meta)) {
                $ev = array_merge($ev, $meta);
            }
        }
        unset($ev['is_boosted'], $ev['priority']);
        if (!empty($ev['image_path'])) {
            $img = str_replace('\\', '/', $ev['image_path']);
            if (preg_match('#(/public/.+)$#i', $img, $m)) {
                $ev['image_path'] = $m[1];
            } elseif (preg_match('#(public/assets/.+)$#i', $img, $m)) {
                $ev['image_path'] = '/' . $m[1];
            }
            $ev['absolute_image_url'] = $baseUrl . $ev['image_path'];
        }
        return $ev;
    }, $events);

    echo json_encode([
        'success' => true,
        'events' => $events,
        'total' => $total,
        'page' => $page,
        'limit' => $limit,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => formatDbErrorMessage($e)]);
}
