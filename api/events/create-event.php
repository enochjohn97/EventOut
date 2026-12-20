<?php

/**
 * Create Event API
 * Handles event creation with all fields including scheduling, priority, tags, and links
 */

header('Content-Type: application/json');
require_once '../../config/database.php';
require_once '../../config/env-loader.php';
require_once '../utils/notification-helper.php';

require_once '../../includes/middleware/auth.php';
require_once '../../includes/helpers/client-onboarding.php';
require_once '../../includes/helpers/email-helper.php'; // Included to ensure autoloader guard is active globally
require_once '../utils/notification-helper.php';

// Force error reporting to be caught by Throwable if needed, but in production we rely on try-catch
set_error_handler(function($errno, $errstr, $errfile, $errline) {
    if (!(error_reporting() & $errno)) return;
    throw new ErrorException($errstr, 0, $errno, $errfile, $errline);
});

/**
 * Max event image size (bytes) — mirrors the client-side 10MB limit.
 */
define('EVENT_IMAGE_MAX_BYTES', 10 * 1024 * 1024);

/**
 * Detect a file's MIME type without relying on mime_content_type() —
 * that function is missing when the fileinfo extension is not enabled
 * (e.g. the PHP 8.4 CLI dev server here), which logged
 * "Call to undefined function mime_content_type()" on every event image
 * upload. finfo is tried first, then the extension map as a fallback.
 */
function detectUploadMimeType(string $path, string $extension): string
{
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = finfo_file($finfo, $path);
            finfo_close($finfo);
            if ($mime) return $mime;
        }
    }
    $map = [
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
        'pdf' => 'application/pdf', 'mp4' => 'video/mp4', 'mov' => 'video/quicktime',
        'txt' => 'text/plain', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'zip' => 'application/zip',
    ];
    return $map[strtolower($extension)] ?? 'application/octet-stream';
}

/**
 * Compress event image for storage
 */
function compressEventImage($filePath, $extension) {
    if (!extension_loaded('gd')) {
        return $filePath;
    }

    try {
        $maxWidth = 1200;
        $quality = 80;
        
        $image = null;
        switch ($extension) {
            case 'jpg':
            case 'jpeg':
                $image = imagecreatefromjpeg($filePath);
                break;
            case 'png':
                $image = imagecreatefrompng($filePath);
                break;
            case 'webp':
                $image = imagecreatefromwebp($filePath);
                break;
        }

        if (!$image) return $filePath;

        $width = imagesx($image);
        $height = imagesy($image);

        if ($width > $maxWidth) {
            $ratio = $maxWidth / $width;
            $newWidth = $maxWidth;
            $newHeight = (int)($height * $ratio);

            $resized = imagecreatetruecolor($newWidth, $newHeight);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
            $image = $resized;
        }

        $tempPath = $filePath . '.tmp';
        switch ($extension) {
            case 'jpg':
            case 'jpeg':
                imagejpeg($image, $tempPath, $quality);
                break;
            case 'png':
                imagepng($image, $tempPath, 6);
                break;
            case 'webp':
                imagewebp($image, $tempPath, $quality);
                break;
        }

        if (filesize($tempPath) < filesize($filePath)) {
            unlink($filePath);
            rename($tempPath, $filePath);
        } else {
            unlink($tempPath);
        }

        chmod($filePath, 0644);
        return $filePath;
    } catch (Exception $e) {
        return $filePath;
    }
}

// Check authentication and role
$client_id = checkAuth('client');

try {
    // 1. Resolve actual Client name and info from clients table
    $stmt = $pdo->prepare("SELECT id, name, verification_status, paystack_connection_status FROM clients WHERE id = ?");
    $stmt->execute([$client_id]);
    $client_data = $stmt->fetch();

    if (!$client_data) {
        throw new Exception("Client profile not found for this account.");
    }

    requireApprovedClientForEvents($pdo, (int) $client_data['id']);

    $real_client_id = $client_data['id'];
    $raw_client_name = $client_data['name'] ?? 'client';
    $client_name = strtolower(str_replace(' ', '-', preg_replace('/[^A-Za-z0-9 ]/', '', $raw_client_name)));
    // ─────────────────────────────────────────────────────────────────────────

    // 2. Handle file upload. The image is REQUIRED — an event cannot be
    // created without a banner (design update 2026-09-26).
    $image_path = null;
    if (!isset($_FILES['event_image']) || $_FILES['event_image']['error'] === UPLOAD_ERR_NO_FILE) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Event Image (Banner) is required.']);
        exit;
    }
    if ($_FILES['event_image']['error'] === UPLOAD_ERR_OK) {
        if ($_FILES['event_image']['size'] > EVENT_IMAGE_MAX_BYTES) {
            $mb = number_format($_FILES['event_image']['size'] / (1024 * 1024), 1);
            http_response_code(413);
            echo json_encode(['success' => false, 'message' => "Image size passes the 10MB limit ({$mb}MB). Please choose a smaller image."]);
            exit;
        }
        $upload_dir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'event_assets' . DIRECTORY_SEPARATOR;

        if (!is_dir($upload_dir)) {
            mkdir($upload_dir, 0755, true);
        }

        $file_extension = strtolower(pathinfo($_FILES['event_image']['name'], PATHINFO_EXTENSION));
        $new_filename = uniqid('event_') . '.' . $file_extension;
        $upload_path = $upload_dir . $new_filename;

        if (move_uploaded_file($_FILES['event_image']['tmp_name'], $upload_path)) {
            // Compress image
            $upload_path = compressEventImage($upload_path, $file_extension);
            $image_path = "/public/assets/event_assets/" . basename($upload_path);

            // Register in media table under the Event Assets folder
            try {
                $file_size = filesize($upload_path);
                $mime_type = detectUploadMimeType($upload_path, $file_extension);

                // Resolve (or create) the Event Assets folder for this client
                $ea_stmt = $pdo->prepare("SELECT id FROM media_folders WHERE client_id = ? AND name = 'Event Assets' AND is_deleted = 0 LIMIT 1");
                $ea_stmt->execute([$real_client_id]);
                $ea_folder_id = $ea_stmt->fetchColumn();
                if (!$ea_folder_id) {
                    $pdo->prepare("INSERT INTO media_folders (client_id, name, is_deleted, created_at) VALUES (?, 'Event Assets', 0, NOW())")->execute([$real_client_id]);
                    $ea_folder_id = $pdo->lastInsertId();
                }

                $media_stmt = $pdo->prepare("
                    INSERT INTO media (client_id, folder_id, folder_name, file_name, file_extension, file_path, file_type, file_size, mime_type)
                    VALUES (?, ?, 'Event Assets', ?, ?, ?, 'image', ?, ?)
                ");
                $media_stmt->execute([
                    $real_client_id,
                    $ea_folder_id,
                    $_FILES['event_image']['name'],
                    $file_extension,
                    $image_path,
                    $file_size,
                    $mime_type
                ]);
            } catch (Throwable $media_err) {
                error_log("[Create Event Media Register Error] " . $media_err->getMessage());
            }
        } else {
            throw new Exception("Failed to move uploaded file. Check directory permissions.");
        }
    } elseif (isset($_FILES['event_image']) && $_FILES['event_image']['error'] !== UPLOAD_ERR_NO_FILE) {
        $upload_error = $_FILES['event_image']['error'];
        $error_msgs = [
            UPLOAD_ERR_INI_SIZE => "File is too large. Server limit is " . ini_get('upload_max_filesize') . ".",
            UPLOAD_ERR_FORM_SIZE => "File is too large (exceeds form limit).",
            UPLOAD_ERR_PARTIAL => "File was only partially uploaded.",
            UPLOAD_ERR_NO_TMP_DIR => "Missing a temporary folder.",
            UPLOAD_ERR_CANT_WRITE => "Failed to write file to disk.",
            UPLOAD_ERR_EXTENSION => "A PHP extension stopped the file upload."
        ];
        $msg = $error_msgs[$upload_error] ?? "Unknown upload error code: $upload_error";
        throw new Exception("Image upload failed: " . $msg);
    }

    // 3. Get POST data
    require_once '../utils/id-generator.php';
    $custom_id = generateEventId($pdo);

    $scheduled_publish_time = $_POST['scheduled_publish_time'] ?? null;
    $access_token = $_POST['access_token'] ?? '';
    $google_event_id = null;
    $google_event_start = $_POST['event_start'] ?? null;
    $google_event_end = $_POST['event_end'] ?? null;

    $event_name = $_POST['event_name'] ?? '';
    $description = $_POST['description'] ?? '';
    $event_type = $_POST['event_type'] ?? '';
    $event_date = $_POST['event_date'] ?? '';
    $event_time = $_POST['event_time'] ?? '';
    $phone_contact_1 = $_POST['phone_contact_1'] ?? '';
    $phone_contact_2 = !empty($_POST['phone_contact_2']) ? $_POST['phone_contact_2'] : null;
    $state = trim((string) ($_POST['state'] ?? ''));
    $address = $_POST['address'] ?? '';
    $visibility = $_POST['visibility'] ?? 'all states';

    // Multiple states are represented by locations_json; state remains the primary state.\n    $event_visibility = $_POST['event_visibility'] ?? 'public'; // public or private
    $price = !empty($_POST['price']) ? floatval($_POST['price']) : 0.00;
    $listing_type = strtolower(trim((string)($_POST['listing_type'] ?? 'ticketed'))) === 'ads_only'
        ? 'ads_only'
        : 'ticketed';
    $capacity_tier = $_POST['capacity_tier'] ?? null;
    $listing_fee_amount = max(0, (float)($_POST['listing_fee_amount'] ?? 0));

    // ── Parse per-state locations JSON ───────────────────────────────────────
    $locations_json = null;
    $raw_locations = $_POST['locations_json'] ?? null;
    if ($raw_locations) {
        $decoded = json_decode($raw_locations, true);
        if (is_array($decoded) && count($decoded) > 0) {
            // Sanitise each entry
            $clean_locations = [];
            foreach ($decoded as $loc) {
                $s = trim($loc['state'] ?? '');
                $a = trim($loc['address'] ?? '');
                $d = trim($loc['date'] ?? '');
                $t = trim($loc['time'] ?? '');
                if ($s !== '') {
                    $entry = ['state' => $s, 'address' => $a];
                    if ($d !== '') $entry['date'] = $d;
                    if ($t !== '') $entry['time'] = $t;
                    $clean_locations[] = $entry;
                }
            }
            if (!empty($clean_locations)) {
                // EVENTOUT_MULTI_STATE_CREATE_V2: validate all submitted states.
                $locationStates = array_values(array_unique(array_map(
                    static fn($item) => strtolower(trim($item['state'])),
                    $clean_locations
                )));

                $selectedStates = array_values(array_filter(array_map(
                    static fn($value) => strtolower(trim($value)),
                    explode(',', $state)
                )));

                $unmatchedStates = array_diff($selectedStates, $locationStates);

                if (!empty($unmatchedStates)) {
                    http_response_code(422);
                    echo json_encode([
                        'success' => false,
                        'message' => 'One or more selected states do not match the event locations.'
                    ]);
                    exit;
                }

                // Keep every selected location state for backward compatibility.
                $state = implode(',', array_column($clean_locations, 'state'));
                $locations_json = json_encode($clean_locations);
                // Use first entry as canonical address fallback
                if (empty($address) && !empty($clean_locations[0]['address'])) {
                    $address = $clean_locations[0]['address'];
                }
                // If customized dates/times are present, find the earliest one and set event_date / event_time
                $custom_schedules = array_filter($clean_locations, function($l) {
                    return !empty($l['date']);
                });
                if (!empty($custom_schedules)) {
                    usort($custom_schedules, function($a, $b) {
                        $ta = strtotime($a['date'] . ' ' . ($a['time'] ?? '00:00'));
                        $tb = strtotime($b['date'] . ' ' . ($b['time'] ?? '00:00'));
                        return $ta - $tb;
                    });
                    $event_date = $custom_schedules[0]['date'];
                    if (!empty($custom_schedules[0]['time'])) {
                        $event_time = $custom_schedules[0]['time'];
                    }
                }
            }
        }
    }
    // ─────────────────────────────────────────────────────────────────────────

    // EVENT_LISTING_RULES_V1
    // Server-authoritative listing types and fees.
    $listing_type = trim((string) ($_POST['listing_type'] ?? ''));
    $capacity_tier = trim((string) ($_POST['capacity_tier'] ?? ''));

    $listingFees = [
        '0-100' => 1000,
        '101-250' => 1500,
        '251-500' => 2000,
        '501-1000' => 2500,
        '1001-unlimited' => 3000
    ];

    if (!in_array($listing_type, ['ads_only', 'ticketed'], true)) {
        throw new Exception("Please select Ads Only or Ads with Events & Ticketing.");
    }

    $listing_fee_amount = 500;
    $private_fee_amount = 0;
    $is_free = false;

    $ticket_type = $_POST['ticket_type'] ?? 'regular';

    $regular_price = !empty($_POST['regular_price'])
        ? (float) $_POST['regular_price'] : 0.00;
    $vip_price = !empty($_POST['vip_price'])
        ? (float) $_POST['vip_price'] : 0.00;
    $premium_price = !empty($_POST['premium_price'])
        ? (float) $_POST['premium_price'] : 0.00;

    $regular_quantity = isset($_POST['regular_quantity']) && $_POST['regular_quantity'] !== ''
        ? (int) $_POST['regular_quantity'] : null;
    $vip_quantity = isset($_POST['vip_quantity']) && $_POST['vip_quantity'] !== ''
        ? (int) $_POST['vip_quantity'] : null;
    $premium_quantity = isset($_POST['premium_quantity']) && $_POST['premium_quantity'] !== ''
        ? (int) $_POST['premium_quantity'] : null;

    if ($listing_type === 'ads_only') {
        // Ads Only: no ticket products, ticket prices or inventory.
        $capacity_tier = null;
        $listing_fee_amount = 500;
        $price = 0.00;

        $regular_price = 0.00;
        $vip_price = 0.00;
        $premium_price = 0.00;

        $regular_quantity = null;
        $vip_quantity = null;
        $premium_quantity = null;

        $ticket_type_mode = 'none';
        $total_tickets = null;
        $ticket_count = null;
    } else {
        if (!isset($listingFees[$capacity_tier])) {
            throw new Exception("Please select a valid ticket-capacity pricing tier.");
        }

        $listing_fee_amount = $listingFees[$capacity_tier];

        $raw_mode = $_POST['ticket_type_mode'] ?? [];

        if (is_array($raw_mode)) {
            $selectedTiers = array_values(array_unique(array_filter(
                array_map('trim', $raw_mode),
                static fn($tier) => in_array($tier, ['regular', 'vip', 'premium'], true)
            )));
        } else {
            $raw_mode = trim((string) $raw_mode);

            $selectedTiers = ($raw_mode === 'all')
                ? ['regular', 'vip', 'premium']
                : array_values(array_unique(array_filter(
                    array_map('trim', explode(',', $raw_mode)),
                    static fn($tier) => in_array($tier, ['regular', 'vip', 'premium'], true)
                )));
        }

        if (!$selectedTiers) {
            throw new Exception("Select at least one paid ticket type.");
        }

        $ticket_type_mode = implode(',', $selectedTiers);

        $tierPrices = [
            'regular' => $regular_price,
            'vip' => $vip_price,
            'premium' => $premium_price
        ];

        foreach ($selectedTiers as $tier) {
            if ($tierPrices[$tier] <= 0) {
                throw new Exception(ucfirst($tier) . " ticket price must be greater than zero.");
            }
        }

        // Every selected paid ticket type must have positive inventory.
        $submittedQuantities = [
            'regular' => $regular_quantity,
            'vip' => $vip_quantity,
            'premium' => $premium_quantity
        ];

        foreach ($selectedTiers as $tier) {
            if ($submittedQuantities[$tier] === null || $submittedQuantities[$tier] <= 0) {
                throw new Exception(ucfirst($tier) . " ticket quantity must be greater than zero.");
            }
        }

        if (!in_array('regular', $selectedTiers, true)) {
            $regular_price = 0.00;
            $regular_quantity = null;
        }
        if (!in_array('vip', $selectedTiers, true)) {
            $vip_price = 0.00;
            $vip_quantity = null;
        }
        if (!in_array('premium', $selectedTiers, true)) {
            $premium_price = 0.00;
            $premium_quantity = null;
        }

        $selectedPrices = array_map(
            static fn($tier) => $tierPrices[$tier],
            $selectedTiers
        );

        $price = min($selectedPrices);

        // No new free events. Historical free events remain supported.
        $is_free = false;

        // Inventory comes only from selected ticket-tier quantities.
        // The legacy max_capacity input is deliberately ignored.
        $total_tickets =
            ($regular_quantity ?? 0) +
            ($vip_quantity ?? 0) +
            ($premium_quantity ?? 0);

        $capacityLimits = [
            '0-100' => [1, 100],
            '101-250' => [101, 250],
            '251-500' => [251, 500],
            '501-1000' => [501, 1000],
            '1001-unlimited' => [1001, PHP_INT_MAX]
        ];

        [$minimumCapacity, $maximumCapacity] = $capacityLimits[$capacity_tier];

        if ($total_tickets < $minimumCapacity || $total_tickets > $maximumCapacity) {
            throw new Exception(
                "Combined ticket quantities must fit the selected capacity tier."
            );
        }

        $ticket_count = $total_tickets;
    }

    $isPaidEvent = ($listing_type === 'ticketed');
    $paystackStatus = $client_data['paystack_connection_status'] ?? 'disconnected';

    // Payment must be completed before any new listing can go live.
    // This applies to private, public and scheduled listings.
    $is_private = ($event_visibility === 'private');
    $status = 'draft';

    if ($is_private) {
        $scheduled_publish_time = null;
    } elseif (!empty($scheduled_publish_time)) {
        try {
            $schedTz = new DateTimeZone('Africa/Lagos');
            new DateTime((string) $scheduled_publish_time, $schedTz);
        } catch (Exception $schedEx) {
            $scheduled_publish_time = null;
        }
    } else {
        $scheduled_publish_time = null;
    }

    // Nigerian State Centroid Mapping (Approximate coordinates)
    $state_centroids = [
        'Abia' => ['lat' => 5.4527, 'lng' => 7.5248], 'Adamawa' => ['lat' => 9.3265, 'lng' => 12.3984], 
        'Akwa Ibom' => ['lat' => 5.0148, 'lng' => 7.9128], 'Anambra' => ['lat' => 6.2209, 'lng' => 7.0670], 
        'Bauchi' => ['lat' => 10.3010, 'lng' => 9.8236], 'Bayelsa' => ['lat' => 4.7725, 'lng' => 6.0699], 
        'Benue' => ['lat' => 7.3369, 'lng' => 8.7404], 'Borno' => ['lat' => 11.8311, 'lng' => 13.1507], 
        'Cross River' => ['lat' => 5.8702, 'lng' => 8.5988], 'Delta' => ['lat' => 5.7040, 'lng' => 5.9339], 
        'Ebonyi' => ['lat' => 6.2649, 'lng' => 8.0137], 'Edo' => ['lat' => 6.6342, 'lng' => 5.9304], 
        'Ekiti' => ['lat' => 7.6303, 'lng' => 5.2327], 'Enugu' => ['lat' => 6.4584, 'lng' => 7.5464], 
        'FCT' => ['lat' => 9.0765, 'lng' => 7.3986], 'Gombe' => ['lat' => 10.2791, 'lng' => 11.1731], 
        'Imo' => ['lat' => 5.5720, 'lng' => 7.0588], 'Jigawa' => ['lat' => 12.1471, 'lng' => 9.3265], 
        'Kaduna' => ['lat' => 10.5105, 'lng' => 7.4165], 'Kano' => ['lat' => 12.0022, 'lng' => 8.5920], 
        'Katsina' => ['lat' => 12.9808, 'lng' => 7.6191], 'Kebbi' => ['lat' => 11.4584, 'lng' => 4.1976], 
        'Kogi' => ['lat' => 7.7337, 'lng' => 6.6906], 'Kwara' => ['lat' => 8.4799, 'lng' => 4.5418], 
        'Lagos' => ['lat' => 6.5244, 'lng' => 3.3792], 'Nasarawa' => ['lat' => 8.4904, 'lng' => 8.1904], 
        'Niger' => ['lat' => 9.9309, 'lng' => 5.5983], 'Ogun' => ['lat' => 7.1604, 'lng' => 3.3483], 
        'Ondo' => ['lat' => 7.1000, 'lng' => 4.8417], 'Osun' => ['lat' => 7.5629, 'lng' => 4.5600], 
        'Oyo' => ['lat' => 8.1196, 'lng' => 3.4196], 'Plateau' => ['lat' => 9.2182, 'lng' => 9.5179], 
        'Rivers' => ['lat' => 4.8156, 'lng' => 7.0498], 'Sokoto' => ['lat' => 13.0033, 'lng' => 5.2476], 
        'Taraba' => ['lat' => 7.8927, 'lng' => 10.7423], 'Yobe' => ['lat' => 12.2939, 'lng' => 11.4390], 
        'Zamfara' => ['lat' => 12.1222, 'lng' => 6.2236]
    ];
    // Multi-state events store comma-separated states. Resolve coordinates
    // from the first selected state instead of looking up the entire list
    // (which would always fall back to 0,0).
    $coordinate_state = trim(explode(',', (string) $state)[0] ?? '');
    $latitude = isset($state_centroids[$coordinate_state])
        ? (float) $state_centroids[$coordinate_state]['lat'] : 0.0;
    $longitude = isset($state_centroids[$coordinate_state])
        ? (float) $state_centroids[$coordinate_state]['lng'] : 0.0;

    // Date cap: event_date must be within 365 days from today
    if (!empty($event_date) && strtotime($event_date) > strtotime('+365 days')) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Event date cannot be more than 365 days from today.']);
        exit;
    }

    // Reject past event timestamps (date + time must be in the future)
    if (!empty($event_date) && !empty($event_time)) {
        $event_timestamp = strtotime($event_date . ' ' . $event_time);
        if ($event_timestamp !== false && $event_timestamp <= time()) {
            http_response_code(400);
            echo json_encode(['success' => false, 'message' => 'Event date and time must be in the future.']);
            exit;
        }
    }

    // EVENTOUT_ADS_ONLY_OPTIONAL_CREATE_V1
    // Common requirements apply to both listing types.
    $missing = [];
    if (empty($event_name))      $missing[] = 'Event Name';
    if (empty($description))     $missing[] = 'Description';
    if (empty($event_type))      $missing[] = 'Category';
    if (empty($phone_contact_1)) $missing[] = 'Primary Contact';
    if (empty($image_path))      $missing[] = 'Event Image (Banner)';

    // Ticketed events still require a complete location and schedule.
    if ($listing_type === 'ticketed') {
        if (empty($event_date)) $missing[] = 'Date';
        if (empty($event_time)) $missing[] = 'Time';
        if (empty($state))      $missing[] = 'State';
        if (empty($address))    $missing[] = 'Address';
    }

    if (!empty($missing)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'message' => 'All required fields must be filled: ' . implode(', ', $missing)
        ]);
        exit;
    }

    // Ads Only stores omitted schedule/state as SQL NULL and address as ''.
    if ($listing_type === 'ads_only') {
        $event_date = ($event_date !== '') ? $event_date : null;
        $event_time = ($event_time !== '') ? $event_time : null;
        $state = ($state !== '') ? $state : null;
        $address = trim((string) $address);
    }

    // Event name must be text-only: letters (incl. accents), spaces,
    // apostrophes, periods and hyphens — no digits or symbols.
    if (!preg_match("/^[A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}][A-Za-z\x{00C0}-\x{00D6}\x{00D8}-\x{00F6}\x{00F8}-\x{00FF}'. -]*$/u", $event_name)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'Event name must contain letters only (no digits or symbols).']);
        exit;
    }

    // Contact number format guard (server-side mirror of the client validation):
    // optional leading +, then 7–15 digits allowing spaces/hyphens as separators.
    $phone_format_ok = static function (string $phone): bool {
        return (bool) preg_match('/^\+?[0-9][0-9\s\-]{6,17}$/', trim($phone));
    };
    if (!$phone_format_ok($phone_contact_1)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Primary Contact must be a valid phone number (e.g. +2348012345678).']);
        exit;
    }
    if ($phone_contact_2 !== null && !$phone_format_ok((string) $phone_contact_2)) {
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Secondary Contact must be a valid phone number (e.g. +2348012345678).']);
        exit;
    }

    // Auto-generate tag from event name (lowercase, hyphenated) — guaranteed unique
    $tag = strtolower(str_replace(' ', '-', preg_replace('/[^A-Za-z0-9 ]/', '', $event_name)));
    $tag = substr($tag, 0, 80);
    if ($tag === '') {
        $tag = 'event';
    }
    $baseTag = $tag;
    $suffix = 1;
    $tagCheck = $pdo->prepare("SELECT id FROM events WHERE tag = ? AND deleted_at IS NULL LIMIT 1");
    while (true) {
        $tagCheck->execute([$tag]);
        if (!$tagCheck->fetch()) break;
        $tag = $baseTag . '-' . (++$suffix);
    }

    // Share links must never point at localhost: use the live platform URL
    // whenever one is configured (see resolveShareBaseUrl in config/env-loader.php).
    $base_url = function_exists('resolveShareBaseUrl') ? resolveShareBaseUrl() : ($_ENV['APP_URL'] ?? '');
    if ($base_url === '') {
        $base_url = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
    }
    $base_url = rtrim($base_url, '/');
    $dashboard_link = $base_url . '/client/events.html';
    // Short share URL — clean, hides folder structure, works locally and live
    $external_link = $base_url . '/e/' . $tag;

    if (!empty($access_token) && !empty($google_event_start) && !empty($google_event_end)) {
        $calendar_payload = [
            'summary' => $event_name,
            'description' => trim($description . "\n\nView App Dashboard: {$dashboard_link}"),
            'start' => [
                'dateTime' => $google_event_start,
                'timeZone' => 'UTC'
            ],
            'end' => [
                'dateTime' => $google_event_end,
                'timeZone' => 'UTC'
            ],
            'source' => [
                'title' => 'View App Dashboard',
                'url' => $dashboard_link
            ],
            'location' => $address
        ];

        $calendar_headers = [
            'Authorization: Bearer ' . $access_token,
            'Content-Type: application/json'
        ];

        $calendar_ch = curl_init('https://www.googleapis.com/calendar/v3/calendars/primary/events');
        curl_setopt($calendar_ch, CURLOPT_POST, true);
        curl_setopt($calendar_ch, CURLOPT_POSTFIELDS, json_encode($calendar_payload));
        curl_setopt($calendar_ch, CURLOPT_HTTPHEADER, $calendar_headers);
        curl_setopt($calendar_ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($calendar_ch, CURLOPT_TIMEOUT, 30);
        $calendar_response = curl_exec($calendar_ch);
        $calendar_http_code = curl_getinfo($calendar_ch, CURLINFO_HTTP_CODE);
        curl_close($calendar_ch);

        if ($calendar_http_code >= 200 && $calendar_http_code < 300) {
            $calendar_data = json_decode($calendar_response, true);
            if (!empty($calendar_data['id'])) {
                $google_event_id = $calendar_data['id'];
            }
        }
    }

    // Prepare metadata - store pricing fields that don't have dedicated columns
    $metadata = [
        'regular_price' => $regular_price,
        'vip_price' => $vip_price,
        'premium_price' => $premium_price,
        'regular_quantity' => $regular_quantity,
        'vip_quantity' => $vip_quantity,
        'premium_quantity' => $premium_quantity,
        'ticket_type_mode' => $ticket_type_mode,
        'listing_type' => $listing_type,
        'capacity_tier' => $capacity_tier,
        'listing_fee_amount' => $listing_fee_amount,
        'is_free' => $is_free,
        'google_calendar_event_id' => $google_event_id,
        'google_calendar_status' => $google_event_id ? 'scheduled' : 'pending'
    ];
    $metadata_json = json_encode($metadata);

    // Insert event with enriched columns (priority deprecated — admin_status drives moderation)
    $pdo->beginTransaction();
    $stmt = $pdo->prepare("
        INSERT INTO events (
            client_id,
            custom_id,
            event_name,
            description,
            event_type,
            event_date,
            event_time,
            phone_contact_1,
            phone_contact_2,
            state,
            address,
            visibility,
            tag,
            external_link,
            price,
            image_path,
            status,
            scheduled_publish_time,
            category,
            event_visibility,
            listing_type,
            capacity_tier,
            listing_fee_amount,
            private_fee_amount,
            ticket_count,
            total_tickets,
            sales_count,
            view_count,
            is_boosted,
            latitude,
            longitude,
            metadata,
            locations,
            ticket_type
        ) VALUES (
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?,
            ?
        )
    ");

    $stmt->execute([
        $real_client_id,
        $custom_id,
        $event_name,
        $description,
        $event_type,
        $event_date,
        $event_time,
        $phone_contact_1,
        $phone_contact_2,
        $state,
        $address,
        $visibility,
        $tag,
        $external_link,
        $price,
        $image_path,
        $status,
        $scheduled_publish_time,
        $event_type,       // category mirrors event_type
        $event_visibility,
        $listing_type,
        $capacity_tier,
        $listing_fee_amount,
        $private_fee_amount,
        $ticket_count,     // atomic stock
        $total_tickets,    // original capacity
        0,                 // sales_count starts at 0
        0,                 // view_count starts at 0
        0,                 // is_boosted — always false on client create
        $latitude,
        $longitude,
        $metadata_json,
        $locations_json,    // per-state address map (JSON)
        $ticket_type_mode   // ticket_type column
    ]);

    $event_id = $pdo->lastInsertId();

    // Create notifications using helper functions
    $auth_id = getAuthId();

    // Notify admin about event creation
    $admin_id = getAdminUserId();
    if ($admin_id) {
        $display_name = $client_data['name'] ?? 'Client';
        $admin_message = "New event created: '{$event_name}' by {$display_name} - Status: {$status}";
        createNotification($admin_id, $admin_message, 'event_created', $auth_id, 'admin', 'client', ['event_id' => $event_id]);
    }

    // Notify client
    if ($status === 'scheduled' && $scheduled_publish_time) {
        createEventScheduledNotification($auth_id, $event_name, $scheduled_publish_time, $event_id);
    } elseif ($status === 'published') {
        createEventPublishedNotification($auth_id, $event_name, $event_id);
    } else {
        createEventCreatedNotification($auth_id, $event_name, $event_id);
    }

    $success_response = json_encode([
        'success' => true,
        'message' => 'Event created successfully',
        'event' => [
            'id' => $event_id,
            'event_name' => $event_name,
            'tag' => $tag,
            'external_link' => $external_link,
            'status' => $status,
            'listing_type' => $listing_type,
            'listing_fee_amount' => $listing_fee_amount,
            'private_fee_amount' => $private_fee_amount,
            'payment_required' => true,
            'google_event_id' => $google_event_id
        ]
    ], JSON_INVALID_UTF8_SUBSTITUTE);
    if ($success_response === false) {
        throw new RuntimeException('Failed to encode event creation response.');
    }

    $pdo->commit();
    echo $success_response;

    // Fan-out (emails + push) only for PUBLIC published events. Private
    // events are shared by link, so nobody gets notified about them.
    // Email delivery is best-effort and must not turn a successful create into a 500.
    if ($status === 'published' && !$is_private) {
        try {
            // Confirm the organizer directly as well as notifying attendees.
            $organizerStmt = $pdo->prepare("SELECT name, email FROM clients WHERE id = ? LIMIT 1");
            $organizerStmt->execute([$client_id]);
            $organizer = $organizerStmt->fetch(PDO::FETCH_ASSOC);
            if ($organizer && !empty($organizer['email'])) {
                $safeOrganizer = htmlspecialchars((string) ($organizer['name'] ?? 'Client'), ENT_QUOTES, 'UTF-8');
                $safeEventName = htmlspecialchars((string) $event_name, ENT_QUOTES, 'UTF-8');
                $organizerBody = EmailHelper::brandEmailHeaderHtml('20px')
                    . "<div style='font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:20px;'><h2>Your event is now published</h2><p>Hi {$safeOrganizer},</p><p><strong>{$safeEventName}</strong> is now live on EventOut.</p></div>";
                $organizerResult = EmailHelper::sendEmail($organizer['email'], "Your Event Is Now Published: {$event_name}", $organizerBody);
                if (empty($organizerResult['success'])) {
                    error_log('[CreateEvent] Organizer publish email failed for event ' . $event_id . ': ' . ($organizerResult['message'] ?? 'unknown error'));
                }
            }

            // Every stored user email gets the alert — login state is irrelevant.
            $usersStmt = $pdo->prepare("SELECT u.id, u.name, a.email FROM users u JOIN auth_accounts a ON a.id = u.user_auth_id WHERE a.email IS NOT NULL AND a.email <> ''");
            $usersStmt->execute();
            $users = $usersStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($users as $user) {
                if (empty($user['email'])) {
                    continue;
                }
                try {
                    $brandHeader = EmailHelper::brandEmailHeaderHtml('20px');
                    $subject = "New Event Published: {$event_name}";
                    $body = $brandHeader . "
                        <div style='font-family: sans-serif; max-width: 600px; margin: auto; padding: 20px; border: 1px solid #eee;'>
                            <h2 style='color: #2ecc71;'>New Event Available 🎉</h2>
                            <p>Hi {$user['name']},</p>
                            <p>A new event has been published: <strong>{$event_name}</strong></p>
                            <p><a href='{$external_link}' style='display: inline-block; background: #722f37; color: white; padding: 8px 16px; border-radius: 8px; text-decoration: none; font-weight: 600;'>View Event</a></p>
                            <p>Check it out and get your tickets!</p>
                        </div>
                    ";
                    $result = EmailHelper::sendEmail($user['email'], $subject, $body);
                    error_log("[CreateEvent] Email sent to user {$user['id']}: " . ($result['success'] ? 'success' : $result['message']));
                } catch (Throwable $email_error) {
                    error_log("[CreateEvent] Failed to send published-event email to user {$user['id']}: " . $email_error->getMessage());
                }
            }
        } catch (Throwable $notification_error) {
            error_log("[CreateEvent] Published-event email notification failed: " . $notification_error->getMessage());
        }

        // Real system push (FCM/APNs) — banner on Android + iOS, tap → app
        // opens this event. Best-effort; the event is already committed above.
        try {
            pushEventPublishedToAllUsers($event_name, $event_id, $tag, $external_link);
        } catch (Throwable $push_error) {
            error_log("[CreateEvent] FCM push failed: " . $push_error->getMessage());
        }
    }

} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (strpos($e->getMessage(), 'Image upload failed') !== false || strpos($e->getMessage(), 'required fields') !== false) {
        http_response_code(400);
    } else {
        http_response_code(500);
    }
    echo json_encode(['success' => false, 'message' => 'Request failed. Please try again.']);
}
