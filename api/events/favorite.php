<?php

/**
 * Toggle Favorite API
 */

header('Content-Type: application/json');
require_once '../../config/database.php';
require_once '../../includes/middleware/auth.php';

// Resolve any authenticated mobile role. Favorites are stored against an
// attendee users.id, so client/admin accounts without that profile receive a
// harmless non-favorite result rather than a misleading session 403.
checkAuthOptional();
$auth_id = $_SESSION['auth_id'] ?? null;
if (!$auth_id) {
    $token = getBearerToken();
    if ($token) $auth_id = validateBearerToken();
}
if (!$auth_id) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Please sign in to manage favorites.']);
    exit;
}

$stmt = $pdo->prepare('SELECT id FROM users WHERE user_auth_id = ? AND deleted_at IS NULL LIMIT 1');
$stmt->execute([$auth_id]);
$user_id = $stmt->fetchColumn();
if (!$user_id) {
    echo json_encode([
        'success' => true,
        'message' => 'Favorites are available to attendee profiles.',
        'is_favorite' => false,
    ]);
    exit;
}

$data = json_decode(file_get_contents("php://input"), true);

// `clear_all` is the bulk action behind the mobile Favorites tab's "Clear all".
if (!isset($data['event_id']) && empty($data['clear_all'])) {
    echo json_encode(['success' => false, 'message' => 'Event ID is required']);
    exit;
}

try {
    // Bulk clear every favorite for this user in one request.
    if (!empty($data['clear_all'])) {
        $stmt = $pdo->prepare("DELETE FROM favorites WHERE user_id = ?");
        $stmt->execute([$user_id]);
        echo json_encode([
            'success' => true,
            'message' => 'All favorites removed',
            'cleared' => $stmt->rowCount(),
            'is_favorite' => false,
        ]);
        exit;
    }

    $event_id = $data['event_id'] ?? null;
    if (!$event_id) {
        echo json_encode(['success' => false, 'message' => 'Event ID is required']);
        exit;
    }

    // Check if already favorited
    $stmt = $pdo->prepare("SELECT id FROM favorites WHERE user_id = ? AND event_id = ?");
    $stmt->execute([$user_id, $event_id]);
    $favorite = $stmt->fetch();

    if ($favorite) {
        // Remove from favorites
        $stmt = $pdo->prepare("DELETE FROM favorites WHERE user_id = ? AND event_id = ?");
        $stmt->execute([$user_id, $event_id]);
        $is_favorite = false;
        $message = "Removed from favorites";
    } else {
        // Add to favorites
        $stmt = $pdo->prepare("INSERT INTO favorites (user_id, event_id) VALUES (?, ?)");
        $stmt->execute([$user_id, $event_id]);
        $is_favorite = true;
        $message = "Added to favorites";
    }

    echo json_encode([
        'success' => true,
        'message' => $message,
        'is_favorite' => $is_favorite
    ]);
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'Database error. Please try again or contact support if it persists.']);
}
