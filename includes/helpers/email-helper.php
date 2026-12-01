<?php

// ─── Email Configuration ────────────────────────────────────────────────────
require_once __DIR__ . '/../../config/email.php';
require_once __DIR__ . '/short-url-helper.php';

// ─── PHPMailer fallback loader (graceful — no fatal if absent) ────────────────
$GLOBALS['EventOut_AUTOLOADER_ERROR'] = null;
if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
    $autoloadPath = __DIR__ . '/../../vendor/autoload.php';
    if (file_exists($autoloadPath)) {
        try { @include_once $autoloadPath; } catch (\Throwable $e) {
            $GLOBALS['EventOut_AUTOLOADER_ERROR'] = $e->getMessage();
            error_log('[EmailHelper] Composer autoloader failed: ' . $e->getMessage());
        }
    }
    if (!class_exists('PHPMailer\\PHPMailer\\PHPMailer')) {
        foreach (['Exception.php','PHPMailer.php','SMTP.php'] as $_f) {
            $_p = __DIR__ . '/../../vendor/phpmailer/phpmailer/src/' . $_f;
            if (file_exists($_p)) @include_once $_p;
        }
    }
}

// ─── Safe compat helper ───────────────────────────────────────────────────────
if (!function_exists('safe_file_get_contents')) {
    function safe_file_get_contents(string $filename): string|false {
        return file_exists($filename) ? file_get_contents($filename) : false;
    }
}


// ─── MAIN CLASS ───────────────────────────────────────────────────────────────
class EmailHelper
{
    // ── Public API ────────────────────────────────────────────────────────────

    /**
     * Core send method — direct send via SMTP.
     */
    // CID used to embed the brand logo (logo-mark.png) in every outgoing email.
    // Gmail/Outlook do NOT render data: URI images, so the logo must ship as a
    // real embedded (CID) attachment to display reliably.
    const BRAND_LOGO_CID = 'eventout_logo';

    // Full lockup (mark joined to the calligraphy wordmark) as one image. Used
    // for the email header so the brand renders identically everywhere — email
    // clients strip @font-face, so calligraphy CANNOT be done with live text.
    const BRAND_LOCKUP_CID = 'eventout_lockup';

    // Coral lockup used consistently across email backgrounds and templates.
    const BRAND_LOCKUP_LIGHT_CID = 'eventout_lockup_red';

    public static function sendEmail(
        string $to,
        string $subject,
        string $body,
        array  $attachments = [],
        string $altBody     = '',
        array  $embeddedImages = []
    ): array {
        // ── Auto-embed the brand logo whenever the body references it via cid: ──
        if (str_contains((string) $body, 'cid:' . self::BRAND_LOGO_CID)) {
            $logoPath = self::brandLogoPath();
            $logoAttached = false;
            foreach ($embeddedImages as $_img) {
                if (($_img['cid'] ?? '') === self::BRAND_LOGO_CID) {
                    $logoAttached = true;
                    break;
                }
            }
            if ($logoPath !== '' && !$logoAttached) {
                $embeddedImages[] = ['path' => $logoPath, 'cid' => self::BRAND_LOGO_CID, 'name' => 'logo-mark.png'];
            }
        }

        // ── Auto-embed the full lockup whenever the body references it ────────
        if (str_contains((string) $body, 'cid:' . self::BRAND_LOCKUP_CID)) {
            $lockupPath = self::brandLockupPath();
            $lockupAttached = false;
            foreach ($embeddedImages as $_img) {
                if (($_img['cid'] ?? '') === self::BRAND_LOCKUP_CID) {
                    $lockupAttached = true;
                    break;
                }
            }
            if ($lockupPath !== '' && !$lockupAttached) {
                $embeddedImages[] = ['path' => $lockupPath, 'cid' => self::BRAND_LOCKUP_CID, 'name' => 'logo-wordmark-white.png'];
            }
        }
        if (str_contains((string) $body, 'cid:' . self::BRAND_LOCKUP_LIGHT_CID)) {
            $lightPath = self::brandLockupPath(false);
            $lightAttached = false;
            foreach ($embeddedImages as $_img) {
                if (($_img['cid'] ?? '') === self::BRAND_LOCKUP_LIGHT_CID) {
                    $lightAttached = true;
                    break;
                }
            }
            if ($lightPath !== '' && !$lightAttached) {
                $embeddedImages[] = ['path' => $lightPath, 'cid' => self::BRAND_LOCKUP_LIGHT_CID, 'name' => 'logo-wordmark.png'];
            }
        }

        // ── SMTP send via PHPMailer ──────
        if (empty(SMTP_HOST) || empty(SMTP_USER) || empty(SMTP_PASS)) {
            error_log('[EmailHelper] SMTP credentials not configured.');
            return ['success' => false, 'message' => 'SMTP credentials not configured.'];
        }

        if (!class_exists('PHPMailer\PHPMailer\PHPMailer') || !method_exists('PHPMailer\PHPMailer\PHPMailer', 'isSMTP')) {
            $msg = 'Email service unavailable (PHPMailer load failed). Falling back to native mail().';
            error_log('[EmailHelper] ' . $msg);
            
            // Fallback to native mail()
            $headers  = "MIME-Version: 1.0\r\n";
            $headers .= "Content-type: text/html; charset=utf-8\r\n";
            $headers .= "From: " . EMAIL_FROM_NAME . " <" . EMAIL_FROM . ">\r\n";
            $replyTo = $_ENV['MAIL_REPLY_TO'] ?? EMAIL_FROM;
            $headers .= "Reply-To: " . $replyTo . "\r\n";
            
            // Note: Attachments and embedded images are not supported in this simple fallback
            // Native mail() has no embedded-image support — swap the cid for a
            // data URI so the logo still renders in this degraded path.
            if (str_contains($body, 'cid:' . self::BRAND_LOGO_CID)) {
                $body = str_replace('cid:' . self::BRAND_LOGO_CID, self::brandMarkDataUri(), $body);
            }
            if (str_contains($body, 'cid:' . self::BRAND_LOCKUP_CID)) {
                $body = str_replace('cid:' . self::BRAND_LOCKUP_CID, self::brandLockupDataUri(), $body);
            }
            if (str_contains($body, 'cid:' . self::BRAND_LOCKUP_LIGHT_CID)) {
                $body = str_replace('cid:' . self::BRAND_LOCKUP_LIGHT_CID, self::brandLockupDataUri(false), $body);
            }
            $sent = @mail($to, $subject, $body, $headers);
            if ($sent) {
                return ['success' => true, 'message' => 'Email sent successfully via native mail()'];
            }
            return ['success' => false, 'message' => 'Email delivery failed via native mail()'];
        }

        // Retry transient SMTP disconnects with a fresh PHPMailer instance.
        // Each attempt rebuilds recipients/attachments so PHPMailer cleanup
        // after a failed send cannot silently drop the next attempt's payload.
        $lastError = 'Unknown SMTP delivery error';
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            try {
                $mail->isSMTP();
                $mail->Host = SMTP_HOST;
                $mail->SMTPAuth = true;
                $mail->Username = SMTP_USER;
                $mail->Password = SMTP_PASS;
                $mail->SMTPSecure = SMTP_SECURE;
                $mail->Port = (int) SMTP_PORT;
                $mail->SMTPAutoTLS = true;
                $mail->Timeout = 20;
                $mail->Timelimit = 30;
                $mail->SMTPDebug = 0;
                $mail->Debugoutput = null;
                $mail->CharSet = 'UTF-8';
                $mail->SMTPKeepAlive = false;

                $fromName = trim((string) EMAIL_FROM_NAME) !== '' ? EMAIL_FROM_NAME : 'EventOut';
                $replyTo = trim((string) ($_ENV['MAIL_REPLY_TO'] ?? ''));
                if ($replyTo === '' || !filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
                    $replyTo = EMAIL_FROM;
                }
                $mail->setFrom(EMAIL_FROM, $fromName);
                $mail->addReplyTo($replyTo, $fromName);
                $mail->addAddress($to);

                foreach ($attachments as $filePath) {
                    $filePath = trim((string) $filePath);
                    if ($filePath !== '' && file_exists($filePath) && filesize($filePath) > 0) {
                        $mail->addAttachment($filePath);
                    }
                }

                foreach ($embeddedImages as $img) {
                    $path = $img['path'] ?? '';
                    if ($path !== '' && file_exists($path)) {
                        $mail->addEmbeddedImage($path, $img['cid'] ?? '', $img['name'] ?? '');
                    }
                }

                $mail->isHTML(true);
                $mail->Subject = $subject;
                $mail->Body = $body;
                if ($altBody !== '') {
                    $mail->AltBody = $altBody;
                } else {
                    $cleanBody = preg_replace('/<(style|head|script)\b[^>]*>.*?<\/\1>/is', '', $body);
                    $mail->AltBody = trim(html_entity_decode(strip_tags($cleanBody), ENT_QUOTES, 'UTF-8'));
                }

                if (@$mail->send()) {
                    error_log("[EmailHelper] Sent (SMTP attempt {$attempt}/3) to {$to} | {$subject}");
                    return ['success' => true, 'message' => 'Email sent successfully'];
                }
                $lastError = (string) $mail->ErrorInfo;
            } catch (\Throwable $ex) {
                $lastError = $ex->getMessage();
            }

            if ($attempt < 3) {
                error_log("[EmailHelper] SMTP attempt {$attempt}/3 failed for {$to}; retrying: {$lastError}");
                usleep(500000 * $attempt);
            }
        }

        error_log("[EmailHelper] SMTP delivery failed after 3 attempts for {$to}: {$lastError}");
        return ['success' => false, 'message' => 'Email delivery failed after 3 attempts: ' . $lastError];
    }

    // ── Legacy simple ticket sender ───────────────────────────────────────────

    public static function sendTicketEmail(
        string $to,
        string $userName,
        string $eventName,
        string $barcode,
        string $pdfPath = ''
    ): array {
        $cleanEvent = trim($eventName);
        $subject = "Your Ticket for {$cleanEvent} - EventOut";
        $safeUser = htmlspecialchars($userName, ENT_QUOTES, 'UTF-8');
        $safeEvent = htmlspecialchars($cleanEvent, ENT_QUOTES, 'UTF-8');
        $safeBarcode = htmlspecialchars($barcode, ENT_QUOTES, 'UTF-8');
        $year = date('Y');
        $brandHeader = self::brandHeaderLightHtml('22px');

        $body = <<<HTML
        <span style="display:none !important; visibility:hidden; mso-hide:all; font-size:1px; color:#ffffff; max-height:0px; max-width:0px; opacity:0; overflow:hidden;">Your ticket confirmation for {$safeEvent}.</span>
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:20px;border:1px solid #eee;">
            {$brandHeader}
            <h2 style="color:#2ecc71;">Ticket Confirmation</h2>
            <p>Hi <strong>{$safeUser}</strong>,</p>
            <p>Thank you for your purchase! Your ticket for <strong>{$safeEvent}</strong> is ready.</p>
            <div style="background:#f9f9f9;padding:20px;text-align:center;border-radius:10px;margin:20px 0;">
                <p style="margin-bottom:5px;color:#666;">Ticket ID</p>
                <div style="font-size:24px;font-weight:bold;letter-spacing:5px;color:#2ecc71;">{$safeBarcode}</div>
            </div>
            <p>Please present the QR code at the venue entrance.</p>
            <hr style="border:0;border-top:1px solid #eee;margin:20px 0;">
            <p style="font-size:12px;color:#999;text-align:center;">&copy; {$year} EventOut. All rights reserved.</p>
        </div>
        HTML;

        return self::sendEmail($to, $subject, $body, []);
    }

    // ── Private helpers ────────────────────────────────────────────────────────

    private static function esc(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function normalisePath(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /**
     * EventOut brand mark (coral E-monogram) as an inline data-URI so it
     * renders in email clients and PDF engines without external requests.
     * Prefers the PNG asset — Gmail, Outlook and most PDF engines do NOT
     * render SVG images, which made the logo invisible in emails/tickets.
     * Falls back to the SVG, then to a pure-HTML/CSS E-monogram if no asset
     * is readable (never breaks ticket delivery).
     */
    private static function brandMarkDataUri(): string
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $logoPath = self::brandLogoPath();
        if ($logoPath !== '') {
            $cached = 'data:image/png;base64,' . base64_encode((string) file_get_contents($logoPath));
            return $cached;
        }
        $svgPath = self::normalisePath(__DIR__ . '/../../public/assets/brand/logo-mark-only.svg');
        if (file_exists($svgPath) && filesize($svgPath) > 0) {
            $cached = 'data:image/svg+xml;base64,' . base64_encode((string) file_get_contents($svgPath));
            return $cached;
        }
        $cached = '';
        return $cached;
    }

    /**
     * Brand header row for ticket emails/PDFs: E-mark + "EventOut" wordmark
     * text on one line. $fontSize in px (email) or pt (PDF context).
     */
    /** Absolute path to the brand logo PNG, or '' when unavailable. */
    private static function brandLogoPath(): string
    {
        foreach ([
            __DIR__ . '/../../mobile/assets/images/logo.png',
            __DIR__ . '/../../public/assets/brand/logo-mark.png',
        ] as $candidate) {
            $path = self::normalisePath($candidate);
            if (file_exists($path) && filesize($path) > 0) {
                return $path;
            }
        }
        return '';
    }

    /**
     * Absolute path to the calligraphy lockup PNG, or ''. $white=true is the
     * white-wordmark variant for dark backgrounds; false is the coral one for
     * light backgrounds.
     */
    private static function brandLockupPath(bool $white = true): string
    {
        // Primary: the full wordmark PNG (mark + text baked in).
        $file = $white ? 'logo-wordmark-white.png' : 'logo-wordmark.png';
        $path = self::normalisePath(__DIR__ . '/../../public/assets/brand/' . $file);
        if (file_exists($path) && filesize($path) > 0) {
            return $path;
        }
        // Fallback: the available logo mark PNG (mark only).
        $fallback = self::normalisePath(__DIR__ . '/../../public/assets/brand/logo-mark.png');
        return (file_exists($fallback) && filesize($fallback) > 0) ? $fallback : '';
    }

    /** Inline data-URI of the lockup (PDF/HTML renderers that cannot do cid:). */
    private static function brandLockupDataUri(bool $white = true): string
    {
        static $cached = [];
        $k = $white ? 'w' : 'r';
        if (array_key_exists($k, $cached)) {
            return $cached[$k];
        }
        $path = self::brandLockupPath($white);
        $cached[$k] = $path === ''
            ? ''
            : 'data:image/png;base64,' . base64_encode((string) file_get_contents($path));
        return $cached[$k];
    }

    /** Lockup source: cid: for emails, data-URI for PDF/HTML. '' if missing. */
    private static function brandLockupSrc(bool $useCid = true, bool $white = true): string
    {
        if (self::brandLockupPath($white) === '') {
            return '';
        }
        if (!$useCid) {
            return self::brandLockupDataUri($white);
        }
        return 'cid:' . ($white ? self::BRAND_LOCKUP_CID : self::BRAND_LOCKUP_LIGHT_CID);
    }

    /**
     * Logo image source: a cid: reference (embedded by sendEmail) for emails,
     * or the inline data-URI for PDF/HTML renderers that cannot resolve cid:.
     * Returns '' when the logo asset is missing (header degrades to text only).
     */
    private static function brandLogoSrc(bool $useCid = true): string
    {
        if (self::brandLogoPath() === '') {
            return '';
        }
        return $useCid ? 'cid:' . self::BRAND_LOGO_CID : self::brandMarkDataUri();
    }

    private static function brandLockupHtml(string $fontSize, bool $useCid, bool $center): string
    {
        $mark = self::brandLogoSrc($useCid);
        if ($mark === '') {
            return '';
        }
        preg_match('/[0-9.]+/', $fontSize, $fontMatch);
        $fontValue = (float) ($fontMatch[0] ?? 20);
        if (str_contains(strtolower($fontSize), 'pt')) {
            $fontValue *= 4 / 3;
        }
        $markWidth = (int) max(20, min(30, round($fontValue * 1.12)));
        $markHeight = (int) round($markWidth * 1024 / 995);
        $align = $center ? 'center' : 'left';
        $margin = $center ? '0 auto 24px auto' : '0 0 14px 0';
        $safeMark = self::esc($mark);

        return '<div style="margin:' . $margin . ';text-align:' . $align . ';">'
            . '<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="' . $align . '" style="border-collapse:collapse;">'
            . '<tr><td valign="middle" style="padding:0 1px 0 0;line-height:0;">'
            . '<img src="' . $safeMark . '" width="' . $markWidth . '" height="' . $markHeight . '" alt="" style="display:block;width:' . $markWidth . 'px;height:' . $markHeight . 'px;border:0;outline:none;text-decoration:none;" />'
            . '</td><td valign="middle" style="padding:0;">'
            . '<span style="display:inline-block;color:#F64B54;font-family:\'Plus Jakarta Sans\',Arial,sans-serif;font-size:' . $fontSize . ';font-weight:700;line-height:1;letter-spacing:-0.5px;">ventOut</span>'
            . '</td></tr></table></div>';
    }

    private static function brandHeaderHtml(string $fontSize = '15px', bool $useCid = true): string
    {
        return self::brandLockupHtml($fontSize, $useCid, false);
    }

    /** Splash-style coral mark and wordmark for light-background emails. */
    private static function brandHeaderLightHtml(string $fontSize = '22px', bool $useCid = true): string
    {
        return self::brandLockupHtml($fontSize, $useCid, true);
    }

    /**
     * Public brand header for ad-hoc email templates (client approval/decline,
     * support acknowledgment, broadcast notifications) that build their own
     * HTML bodies but must still carry the EventOut logo. Light-background
     * variant: the coral splash-screen mark and wordmark.
     */
    public static function brandEmailHeaderHtml(string $fontSize = '20px'): string
    {
        return self::brandHeaderLightHtml($fontSize);
    }

    /**
     * Resolve an image path/URL to an inline base64 data-URI.
     * Returns empty string if the image cannot be read.
     * Cap the image at 500 KB after encoding to keep email under size limits.
     */
    private static function imageToDataUri(string $path, int $maxBytes = 500000): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        // Already a data-URI
        if (str_starts_with($path, 'data:image/')) {
            return $path;
        }

        // Remote URL
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            $ctx = stream_context_create(['http' => ['timeout' => 3]]);
            $data = @file_get_contents($path, false, $ctx);
            if ($data !== false && $data !== '') {
                if (strlen($data) > $maxBytes) {
                    error_log("[EmailHelper] imageToDataUri: remote image too large (" . strlen($data) . " bytes), skipping.");
                    return '';
                }
                $mime = self::guessMime($path);
                return 'data:' . $mime . ';base64,' . base64_encode($data);
            }
            return '';
        }

        // Local path
        $localPath = self::normalisePath($path);

        // 🔥 FIX: Resolve relative and web-relative paths properly
        $projectRoot = rtrim(self::normalisePath(__DIR__ . '/../../'), '/');
        $pathsToCheck = [];

        // If path isn't a true absolute path with drive letter, resolve relative to project root / public
        if (!preg_match('/^[a-zA-Z]:/', $localPath)) {
            $cleanedPath = ltrim($localPath, '/\\');
            $pathsToCheck[] = $projectRoot . '/' . $cleanedPath;
            $pathsToCheck[] = $projectRoot . '/public/' . $cleanedPath;
        } else {
            $pathsToCheck[] = $localPath;
        }

        $foundPath = null;
        foreach ($pathsToCheck as $candidate) {
            if (file_exists($candidate) && filesize($candidate) > 0) {
                $foundPath = $candidate;
                break;
            }
        }

        if ($foundPath === null) {
            // Fallback: try fetching via APP_URL (handles missing local files on dev/deploy)
            $appUrl = rtrim(defined('APP_URL') ? APP_URL : ($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/');
            if ($appUrl !== '') {
                $webPath = $cleanedPath ?? ltrim(str_replace($projectRoot, '', $localPath), '/\\');
                $remoteUrl = $appUrl . '/' . ltrim($webPath, '/');

                $ctx = stream_context_create(['http' => ['timeout' => 5]]);
                $data = @file_get_contents($remoteUrl, false, $ctx);
                if ($data !== false && $data !== '') {
                    if (strlen($data) > $maxBytes) {
                        error_log("[EmailHelper] imageToDataUri: remote fallback image too large (" . strlen($data) . " bytes), skipping.");
                        return '';
                    }
                    $mime = self::guessMime($remoteUrl);
                    return 'data:' . $mime . ';base64,' . base64_encode($data);
                }
            }
            error_log("[EmailHelper] imageToDataUri: file not found in checked paths for: {$path}");
            return '';
        }

        $data = @file_get_contents($foundPath);
        if ($data === false || $data === '') {
            return '';
        }

        if (strlen($data) > $maxBytes) {
            // Try to resize/compress using GD if available
            $resized = self::resizeImageData($data, $foundPath, 800, 400);
            if ($resized !== '') {
                $data = $resized;
            } else {
                error_log("[EmailHelper] imageToDataUri: local image too large (" . strlen($data) . " bytes), skipping.");
                return '';
            }
        }

        $mime = self::guessMime($foundPath);
        return 'data:' . $mime . ';base64,' . base64_encode($data);
    }

    /**
     * Resize image using GD to fit within maxW x maxH, returns raw PNG bytes or ''.
     */
    private static function resizeImageData(string $rawData, string $path, int $maxW, int $maxH): string
    {
        if (!function_exists('imagecreatefromstring')) {
            return '';
        }
        try {
            $src = @imagecreatefromstring($rawData);
            if (!$src) {
                return '';
            }
            $origW = imagesx($src);
            $origH = imagesy($src);

            $ratio = min($maxW / $origW, $maxH / $origH, 1.0);
            $newW = (int) round($origW * $ratio);
            $newH = (int) round($origH * $ratio);

            $dst = imagecreatetruecolor($newW, $newH);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
            imagedestroy($src);

            ob_start();
            imagejpeg($dst, null, 85);
            $out = ob_get_clean();
            imagedestroy($dst);

            return $out !== false ? $out : '';
        } catch (\Throwable $e) {
            error_log('[EmailHelper] resizeImageData failed: ' . $e->getMessage());
            return '';
        }
    }

    private static function guessMime(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            default => 'image/png',
        };
    }

    /**
     * Convert an SVG file to a PNG data-URI via base64 embed when possible.
     * PDF renderers (Dompdf) handle SVG <img> poorly; PNG is preferred.
     */
    private static function svgToPngDataUri(string $svgPath): string
    {
        // Dompdf >= 2.x renders inline SVG; embed as data URI directly.
        $data = @file_get_contents($svgPath);
        if ($data === false || $data === '') {
            return '';
        }
        return 'data:image/svg+xml;base64,' . base64_encode($data);
    }

    /**
     * Convert a local path to an absolute URL for use in emails.
     */
    private static function pathToUrl(string $path): string
    {
        $path = trim($path);
        if ($path === '' || str_starts_with($path, 'http')) {
            return $path;
        }

        $path = self::normalisePath($path);
        $projectRoot = rtrim(self::normalisePath(__DIR__ . '/../../'), '/');

        // Remove project root prefix if present
        if (strpos($path, $projectRoot) === 0) {
            $path = substr($path, strlen($projectRoot));
        }

        $appUrl = rtrim(defined('APP_URL') ? APP_URL : ($_ENV['APP_URL'] ?? ''), '/');
        return $appUrl . '/' . ltrim($path, '/');
    }

    /**
     * Build the public ticket validation URL (same payload as payment.html QRCode.js).
     */
    private static function buildVerificationUrl(array $ticketData): string
    {
        $barcode = trim((string) ($ticketData['barcode'] ?? $ticketData['ticket_id'] ?? $ticketData['custom_id'] ?? ''));
        // Base URL is resolved at runtime (works on any laptop / any domain);
        // no hardcoded production host.
        $appUrl = function_exists('getAppBaseUrl') ? getAppBaseUrl() : rtrim(($_ENV['APP_URL'] ?? getenv('APP_URL') ?: ''), '/');

        return $appUrl . '/api/tickets/validate-ticket.php?barcode=' . urlencode($barcode);
    }


    /**
     * Get the static QR asset path (public/assets/imgs/qr.png)
     */
    private static function getEmailQrAssetPath(): string
    {
        return rtrim(self::normalisePath(__DIR__ . '/../../'), '/') . '/public/assets/imgs/qr.png';
    }

    private static function buildStyledQrHtml(string $qrSrc, int $size = 160, bool $forPdf = false): string
    {
        if ($qrSrc === '') {
            return '';
        }

        $safeQrSrc = htmlspecialchars($qrSrc, ENT_QUOTES, 'UTF-8');

        if ($forPdf) {
            return "<img src=\"{$safeQrSrc}\" alt=\"QR Code\" width=\"{$size}\" height=\"{$size}\""
                . " style=\"width:{$size}px;height:{$size}px;display:block;pointer-events:none;user-select:none;\" draggable=\"false\">";
        }

        // Wrapping the image in an anchor tag prevents Gmail from showing the image download/save overlay on hover.
        return "<a href=\"#\" style=\"text-decoration:none;cursor:default;display:block;\"><img src=\"{$safeQrSrc}\" alt=\"QR Code\" width=\"{$size}\" height=\"{$size}\" style=\"width:{$size}px;height:{$size}px;display:block;pointer-events:none;user-select:none;border:none;outline:none;\" draggable=\"false\"></a>";
    }

    /**
     * Resolve a stored QR path to an absolute filesystem path.
     */ 
    private static function resolveLocalQrPath(string $qrPath): string
    {
        $localPath = trim($qrPath);
        if ($localPath === '' || str_starts_with($localPath, 'http://') || str_starts_with($localPath, 'https://')) {
            return $localPath;
        }

        $projectRoot = rtrim(self::normalisePath(__DIR__ . '/../../'), '/');
        $localPath = self::normalisePath($localPath);

        if (!preg_match('/^[A-Za-z]:/', $localPath)) {
            $cleaned = ltrim($localPath, '/\\');
            // Try standard project root first
            $try1 = $projectRoot . '/' . $cleaned;
            if (file_exists($try1)) {
                $localPath = $try1;
            } else {
                // Try prepending public/
                $try2 = $projectRoot . '/public/' . $cleaned;
                if (file_exists($try2)) {
                    $localPath = $try2;
                } else {
                    // Fallback to try1
                    $localPath = $try1;
                }
            }
        }
        return str_replace('/', DIRECTORY_SEPARATOR, $localPath);
    }

    /**
     * Generate QR code as a base64 data-URI or absolute URL for email clients.
     * PRIORITY: Use public/assets/imgs/qr.png if it exists.
     */
    private static function generateQrDataUri(array $ticketData, string $staticPath = '', bool $forceRemote = false): string
    {
        // 1. Priority: Use existing base64 data if available
        if (!$forceRemote && !empty($ticketData['qr_base64'])) {
            $b64 = $ticketData['qr_base64'];
            if (!str_starts_with($b64, 'data:')) {
                $b64 = 'data:image/png;base64,' . $b64;
            }
            return $b64;
        }

        // 2. Priority: Use the actual ticket's QR code file
        $qrPath = trim((string) ($ticketData['qr_path'] ?? $ticketData['qr_code_path'] ?? $staticPath ?? ''));
        if ($qrPath !== '') {
            $localPath = self::resolveLocalQrPath($qrPath);
            if (file_exists($localPath) && filesize($localPath) > 0) {
                $mime = self::guessMime($localPath);
                $data = @file_get_contents($localPath);
                if ($data !== false && $data !== '') {
                    return 'data:' . $mime . ';base64,' . base64_encode($data);
                }
            }
        }

        // 3. Priority: Generate QR code dynamically via chillerlan/php-qrcode if available
        $verificationUrl = self::buildVerificationUrl($ticketData);
        if (class_exists('chillerlan\QRCode\QRCode')) {
            // GD PNG first, SVG fallback for hosts without GD
            $attempts = [
                ['output' => \chillerlan\QRCode\Output\QROutputInterface::GDIMAGE_PNG, 'mime' => 'image/png'],
                ['output' => \chillerlan\QRCode\Output\QROutputInterface::MARKUP_SVG, 'mime' => 'image/svg+xml'],
            ];
            foreach ($attempts as $attempt) {
                try {
                    $options = new \chillerlan\QRCode\QROptions([
                        'outputType' => $attempt['output'],
                        'eccLevel' => \chillerlan\QRCode\Common\EccLevel::H,
                        'imageBase64' => true,
                        'scale' => 6,
                        'imageTransparent' => false,
                    ]);
                    $qr = new \chillerlan\QRCode\QRCode($options);
                    $rendered = $qr->render($verificationUrl);
                    if (is_string($rendered) && $rendered !== '') {
                        return $rendered;
                    }
                } catch (\Throwable $e) {
                    error_log('[EmailHelper] chillerlan/php-qrcode attempt failed: ' . $e->getMessage());
                }
            }
        }

        $fallbackUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&format=png&data=' . urlencode($verificationUrl);
        $remote = @file_get_contents($fallbackUrl);
        if ($remote) {
            return 'data:image/png;base64,' . base64_encode($remote);
        }

        // 4. Priority: Fallback to the static placeholder QR file
        $staticQrPath = self::getEmailQrAssetPath();
        if (file_exists($staticQrPath) && filesize($staticQrPath) > 0) {
            $data = @file_get_contents($staticQrPath);
            if ($data !== false && $data !== '') {
                $mime = self::guessMime($staticQrPath);
                return 'data:' . $mime . ';base64,' . base64_encode($data);
            }
        }

        return '';
    }

    private static function detailRow(string $label, string $value, bool $priceStyle = false, bool $forPdf = false): string
    {
        if ($forPdf) {
            $valueStyle = $priceStyle
                ? 'font-family:Arial,sans-serif;font-size:13pt;font-weight:800;color:#ffffff;line-height:1.2;display:block;'
                : 'font-family:Arial,sans-serif;font-size:11pt;font-weight:600;color:#ffffff;line-height:1.2;display:block;';
            $labelStyle = 'display:block;font-family:Arial,sans-serif;font-size:7pt;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#ffffff;margin-bottom:2pt;';
            $marginStyle = 'margin-bottom:10pt;word-break:break-word;';
        } else {
            $valueStyle = $priceStyle
                ? 'font-family:Arial,sans-serif;font-size:17px;font-weight:800;color:#ffffff;line-height:1.2;display:block;'
                : 'font-family:Arial,sans-serif;font-size:15px;font-weight:600;color:#ffffff;line-height:1.2;display:block;';
            $labelStyle = 'display:block;font-family:Arial,sans-serif;font-size:9px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#ffffff;margin-bottom:3px;';
            $marginStyle = 'margin-bottom:14px;word-break:break-word;';
        }

        return '<div style="' . $marginStyle . '">'
            . '<span style="' . $labelStyle . '">'
            . self::esc($label)
            . '</span>'
            . '<span style="' . $valueStyle . '">' . $value . '</span>'
            . '</div>';
    }

    // ── buildTicketHtml ────────────────────────────────────────────────────────
    /**
     * Build a fully self-contained ticket HTML.
     *
     * $forPdf = true  → simplified inline-style layout (legacy PDF renderers; unused)
     * $forPdf = false → rich layout for email (keeps total size < ~90 KB)
     */
    public static function buildTicketHtml(
        array $ticketData,
        bool $forPdf = false
    ): string {
        /* ── Sanitise text fields ─────────────────────────── */
        $barcode = self::esc($ticketData['barcode'] ?? $ticketData['ticket_id'] ?? $ticketData['custom_id'] ?? '');
        $ticketIdRaw = trim((string) ($ticketData['ticket_id'] ?? $ticketData['custom_id'] ?? $ticketData['barcode'] ?? ''));
        if ($ticketIdRaw === '') {
            $ticketIdRaw = $barcode !== '' ? $barcode : 'N/A';
        }
        $ticketId = self::esc($ticketIdRaw);
        
        $eventTitle = self::esc($ticketData['event_name'] ?? '');
        $eventName = self::esc(trim((string) ($ticketData['event_name'] ?? 'Event')));
        // Use buyer_name if available from checkout info, otherwise user_name
        $userName = self::esc($ticketData['buyer_name'] ?? $ticketData['user_name'] ?? 'Attendee');
        $venue = self::esc($ticketData['address'] ?? '—');
        $organizer = self::esc($ticketData['organizer'] ?? '');
        $ticketType = self::esc($ticketData['ticket_type'] ?? '');
        $year = date('Y');

        $tickDispRaw = $ticketData['ticket_type_display'] ?? ($ticketData['ticket_type'] ?? '');
        if (isset($ticketData['amount']) && (float) $ticketData['amount'] <= 0) {
            $tickDispRaw = 'Free';
        }
        $tickDisp = self::esc($tickDispRaw);

        /* ── Date & time ─────────────────────────────────── */
        $eventDate = !empty($ticketData['event_date'])
            ? self::esc(date('D, d M Y', strtotime((string) $ticketData['event_date'])))
            : 'TBC';
        $eventTime = !empty($ticketData['event_time'])
            ? self::esc(date('g:i A', strtotime((string) $ticketData['event_time'])))
            : 'TBC';

        /* ── Price ───────────────────────────────────────── */
        $amountDisplay = '';
        if (isset($ticketData['amount'])) {
            $amountFloat = (float) $ticketData['amount'];
            $amountDisplay = $amountFloat > 0
                ? '&#8358;' . number_format($amountFloat, 2)
                : 'Free';
        }

        /* ── QR code data-URI ────────────────────── */
        $qrHtml = '';
        $staticQrPath = self::normalisePath(
            $ticketData['qr_path'] ?? $ticketData['qr_code_path'] ?? ''
        );

        if (!$forPdf) {
            $verificationUrl = self::buildVerificationUrl($ticketData);
            $qrSrc = 'https://api.qrserver.com/v1/create-qr-code/?size=160x160&format=png&data=' . urlencode($verificationUrl);
        } else {
            // 🔥 FIX: Use self::generateQrDataUri (which now always returns base64 or empty)
            $qrSrc = self::generateQrDataUri($ticketData, $staticQrPath, false);

            // 🛡️ Additional fallback for PDF edge cases
            if ($qrSrc === '') {
                $emailQr = self::getEmailQrAssetPath();
                if (file_exists($emailQr) && filesize($emailQr) > 0) {
                    $data = @file_get_contents($emailQr);
                    if ($data !== false && $data !== '') {
                        $qrSrc = 'data:image/png;base64,' . base64_encode($data);
                    }
                }
            }
        }

        $qrSize = $forPdf ? 120 : 160;
        if ($qrSrc !== '') {
            $qrHtml = self::buildStyledQrHtml($qrSrc, $qrSize, $forPdf);
        }

        if ($qrHtml === '') {
            $qrHtml = '<div style="width:160px;height:160px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:1rem;text-align:center;line-height:160px;font-size:9px;color:#94a3b8;font-weight:700;">QR ERROR</div>';
        }

        /* ── Event banner image ──────────────────────────── */
        $imgRaw = trim((string) ($ticketData['event_image'] ?? ''));
        $imgBase64 = ''; // Initialize

        if (!$forPdf && !empty($ticketData['event_image_cid'])) {
            $imgBase64 = 'cid:' . $ticketData['event_image_cid'];
        } else {
            if ($forPdf) {
                // Try resolving to local absolute path first for Dompdf performance & stability
                $resolvedLocal = self::resolveLocalPath($imgRaw);
                if ($resolvedLocal !== '') {
                    $imgBase64 = $resolvedLocal;
                } else {
                    $imgBase64 = self::imageToDataUri($imgRaw, 500000);
                }
            } else {
                $imgBase64 = self::imageToDataUri($imgRaw, 500000);
            }
        }

        if ($imgBase64 !== '') {
            $safeImgSrc = htmlspecialchars($imgBase64, ENT_QUOTES, 'UTF-8');
            $eventImgHtml = "<div style=\"position:relative;width:100%;height:180px;\">"
                . "<img src=\"{$safeImgSrc}\" alt=\"Event\" "
                . "style=\"width:100%;height:100%;object-fit:cover;display:block;border-top-left-radius:16px;border-top-right-radius:16px;pointer-events:none;user-select:none;\">"
                . "<div style=\"position:absolute;inset:0;z-index:5;background:transparent;\"></div>"
                . "</div>";
        } else {
            $eventImgHtml = '<div style="width:100%;height:180px;background:#0f3460;text-align:center;line-height:180px;border-top-left-radius:16px;border-top-right-radius:16px;">'
                . '<span style="font-size:11px;letter-spacing:3px;color:rgba(212,175,55,0.6);text-transform:uppercase;">EVENT</span>'
                . '</div>';
        }

        /* ── Ticket-type badge ───────────────────────────── */
        $badgeBg = '#d4af37';
        $badgeFg = '#111111';
        if ($tickDisp !== '') {
            $lower = strtolower($tickDispRaw);
            if (str_contains($lower, 'vip')) {
                $badgeBg = '#c0392b';
                $badgeFg = '#ffffff';
            }
            if (str_contains($lower, 'premium')) {
                $badgeBg = '#9b59b6';
                $badgeFg = '#ffffff';
            }
            if (str_contains($lower, 'free')) {
                $badgeBg = '#27ae60';
                $badgeFg = '#ffffff';
            }
        }
        $badgeHtml = $tickDisp !== ''
            ? '<div style="margin-bottom:4px;text-align:right;">'
            . "<span style=\"display:inline-block;background:{$badgeBg};color:{$badgeFg};"
            . 'font-family:Arial,sans-serif;font-size:9px;font-weight:800;letter-spacing:2px;'
            . 'text-transform:uppercase;padding:4px 14px;border-radius:20px;">'
            . $tickDisp . '</span></div>'
            : '';

        /* ── Detail columns ──────────────────────────────── */
        $colA = self::detailRow('Date', $eventDate, false, $forPdf);
        $colA .= self::detailRow('Time', $eventTime, false, $forPdf);

        $locations = $ticketData['locations'] ?? null;
        if (is_string($locations)) {
            $locations = json_decode($locations, true);
        }

        $selectedLocs = $ticketData['selected_locs'] ?? null;
        if (is_string($selectedLocs)) {
            $selectedLocs = json_decode($selectedLocs, true);
        }

        if (is_array($locations) && count($locations) > 0) {
            // Filter locations if selectedLocs is present
            if (is_array($selectedLocs) && count($selectedLocs) > 0) {
                $filtered = [];
                foreach ($selectedLocs as $idx) {
                    if (isset($locations[$idx])) {
                        $filtered[] = $locations[$idx];
                    }
                }
                if (!empty($filtered)) {
                    $locations = $filtered;
                }
            }
            $labelStyle = $forPdf
                ? 'display:block;font-family:Arial,sans-serif;font-size:7pt;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#ffffff;margin-bottom:4pt;'
                : 'display:block;font-family:Arial,sans-serif;font-size:9px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#ffffff;margin-bottom:6px;';
            $colA .= '<div style="margin-bottom:' . ($forPdf ? '10pt' : '14px') . ';word-break:break-word;">'
                . '<span style="' . $labelStyle . '">Venue &amp; Location</span>';
            foreach ($locations as $loc) {
                $s = self::esc($loc['state'] ?? '');
                $a = self::esc($loc['address'] ?? '');

                // Typography for Location blocks
                if ($forPdf) {
                    $stateStyle = 'font-family:Arial,sans-serif;font-size:12pt;font-weight:700;color:#ffffff;line-height:1.3;display:block;';
                    $addrStyle = 'font-family:Arial,sans-serif;font-size:10pt;font-weight:400;color:#ffffff;line-height:1.4;display:block;';
                    $itemMargin = 'margin-bottom:9pt;';
                    $aDisplay = $a;
                } else {
                    $stateStyle = 'font-family:Arial,sans-serif;font-size:16px;font-weight:700;color:#ffffff;line-height:1.3;display:block;';
                    $addrStyle = 'font-family:Arial,sans-serif;font-size:13px;font-weight:400;color:#ffffff !important;line-height:1.4;display:block;';
                    $itemMargin = 'margin-bottom:12px;';
                    $aDisplay = '<a href="https://maps.google.com/?q=' . urlencode(strip_tags($a)) . '" target="_blank" style="color:#ffffff !important;text-decoration:none !important;font-weight:400;"><span style="color:#ffffff !important;text-decoration:none !important;">' . $a . '</span></a>';
                }

                $colA .= '<div style="' . $itemMargin . '">'
                    . '<span style="' . $stateStyle . '">' . $s . '</span>'
                    . '<span style="' . $addrStyle . '">' . $aDisplay . '</span>'
                    . '</div>';
            }
            $colA .= '</div>';
        } else {
            $st = $ticketData['state'] ?? '';
            $ad = $ticketData['address'] ?? ($ticketData['location'] ?? '—');
            if (!empty($st) && strtolower($st) !== 'all states') {
                $labelStyle = $forPdf
                    ? 'display:block;font-family:Arial,sans-serif;font-size:7pt;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#ffffff;margin-bottom:4pt;'
                    : 'display:block;font-family:Arial,sans-serif;font-size:9px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#ffffff;margin-bottom:6px;';
                $stateStyle = $forPdf
                    ? 'font-family:Arial,sans-serif;font-size:12pt;font-weight:700;color:#ffffff;display:block;'
                    : 'font-family:Arial,sans-serif;font-size:16px;font-weight:700;color:#ffffff;display:block;';
                $addrStyle = $forPdf
                    ? 'font-family:Arial,sans-serif;font-size:10pt;font-weight:400;color:#ffffff;display:block;'
                    : 'font-family:Arial,sans-serif;font-size:13px;font-weight:400;color:#ffffff !important;display:block;';
                $adDisplay = $forPdf 
                    ? self::esc($ad) 
                    : '<a href="https://maps.google.com/?q=' . urlencode(strip_tags($ad)) . '" target="_blank" style="color:#ffffff !important;text-decoration:none !important;font-weight:400;"><span style="color:#ffffff !important;text-decoration:none !important;">' . self::esc($ad) . '</span></a>';
                $colA .= '<div style="' . ($forPdf ? 'margin-bottom:10pt;' : 'margin-bottom:14px;') . ';word-break:break-word;">'
                    . '<span style="' . $labelStyle . '">Venue &amp; Location</span>'
                    . '<div style="' . ($forPdf ? 'margin-bottom:9pt;' : 'margin-bottom:12px;') . ';">'
                    . '<span style="' . $stateStyle . '">' . self::esc($st) . '</span>'
                    . '<span style="' . $addrStyle . '">' . $adDisplay . '</span>'
                    . '</div></div>';
            } else {
                $adDisplay = $forPdf
                    ? self::esc($ad)
                    : '<a href="https://maps.google.com/?q=' . urlencode(strip_tags($ad)) . '" target="_blank" style="color:#ffffff !important;text-decoration:none !important;font-weight:400;"><span style="color:#ffffff !important;text-decoration:none !important;">' . self::esc($ad) . '</span></a>';
                $colA .= self::detailRow('Venue', $adDisplay, false, $forPdf);
                if (!empty($st)) {
                    $colA .= self::detailRow('Location', self::esc($st), false, $forPdf);
                }
            }
        }

        $colB = '';
        if ($tickDisp !== '' || $ticketType !== '') {
            $colB .= self::detailRow('Ticket Type', $tickDisp ?: $ticketType, false, $forPdf);
        }
        if ($amountDisplay !== '') {
            $colB .= self::detailRow('Amount Paid', $amountDisplay, true, $forPdf);
        }
        // Quantity bought
        $qtyBought = isset($ticketData['quantity']) ? (int) $ticketData['quantity'] : 1;
        $colB .= self::detailRow('Qty', (string) $qtyBought, false, $forPdf);
        if ($organizer !== '') {
            $colB .= self::detailRow('Organizer', $organizer, false, $forPdf);
        }


        /* ─────────────────────────────────────────────────────────────────
         *  TWO RENDERING PATHS
         *  (A) EMAIL  — table-based layout, all images inlined, < ~90 KB total
         *  (B) PDF    — flat single-column inline-style layout, DomPDF-safe
         * ───────────────────────────────────────────────────────────────── */

        if ($forPdf) {
            return self::buildPdfHtml(
                $eventTitle,
                $userName,
                $barcode,
                $ticketId,
                $eventDate,
                $eventTime,
                $badgeHtml,
                $colA,
                $colB,
                $imgBase64,
                $qrHtml,
                $year
            );
        }

        /* ── EMAIL HTML ─────────────────────────────────────────────────── */
        $bgImageStyle = 'background-color: #0f172a;';
        $bgAttr = '';
        if ($imgBase64 !== '') {
            $safeImgSrc = htmlspecialchars($imgBase64, ENT_QUOTES, 'UTF-8');
            // Remove linear gradient from background-image, use fallback color + background-image
            $bgImageStyle = "background-color: #0f172a; background-image: url('{$safeImgSrc}'); background-repeat: no-repeat; background-size: cover; background-position: center;";
            $bgAttr = " background=\"{$safeImgSrc}\"";
        }

        // Build download URL dynamically so it works across environments.
        // Short opaque link: hides the real handler path from recipients.
        // Falls back to the long URL whenever the shortener is unavailable.
        $appBaseUrl = rtrim($_ENV['APP_URL'] ?? getenv('APP_URL') ?: '', '/');
        $downloadUrl = buildShortUrl(
            $appBaseUrl . '/api/tickets/download-ticket.php?code=' . $barcode,
            'ticket',
            'ticket:' . $barcode
        ) ?? ($appBaseUrl . '/api/tickets/download-ticket.php?code=' . $barcode);

        $brandHeader = self::brandHeaderHtml('17px');

        $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<style>
  a, a:link, a:visited, a:hover, a:active {
    color: #ffffff !important;
    text-decoration: none !important;
  }
  a[x-apple-data-detectors] {
    color: #ffffff !important;
    text-decoration: none !important;
    font-size: inherit !important;
    font-family: inherit !important;
    font-weight: inherit !important;
    line-height: inherit !important;
  }
  u + #body a {
    color: #ffffff !important;
    text-decoration: none !important;
  }
  #MessageViewBody a {
    color: #ffffff !important;
    text-decoration: none !important;
  }
</style>
</head>
<body id="body" style="margin:0;padding:40px 10px;background-color:#ffffff;font-family:Arial,'Helvetica Neue',Helvetica,sans-serif;">
<span style="display:none !important; visibility:hidden; mso-hide:all; font-size:1px; color:#ffffff; max-height:0px; max-width:0px; opacity:0; overflow:hidden;">Your ticket confirmation for {$eventName}.</span>
<div style="display:none;font-size:1px;color:#ffffff;line-height:1px;max-height:0px;max-width:0px;opacity:0;overflow:hidden;mso-hide:all;">
&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;&#847;&zwnj;&nbsp;&#8199;&shy;
</div>

<table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation">
<tr><td align="center">

  <!-- Desktop View: Full Ticket layout (also used on mobile) -->
  <table width="750" class="ticket-desktop" cellpadding="0" cellspacing="0" border="0" role="presentation"{$bgAttr}
         style="max-width:750px;width:750px;{$bgImageStyle}border-radius:16px;overflow:hidden;border-collapse:collapse;border:none;color:#ffffff;box-shadow:0 10px 25px rgba(0,0,0,0.15);">
  <tr>
    <td style="background-color: rgba(15, 23, 42, 0.88);">
      <table width="100%" cellpadding="0" cellspacing="0" border="0" role="presentation">
      <tr>
        <!-- Main Body Section (Left ~73% -> 550px) -->
        <td width="550" valign="top" style="padding:28px 32px;width:550px;background-color:transparent;">
      <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
        <tr>
          <td valign="top">
            {$brandHeader}
            <div style="font-family:Arial,sans-serif;font-size:26px;line-height:1.2;color:#ffffff;font-weight:800;text-transform:uppercase;margin-top:6px;margin-bottom:6px;letter-spacing:-0.5px;">{$eventTitle}</div>
          </td>
        </tr>
        <tr><td height="12" style="font-size:0;line-height:0;">&nbsp;</td></tr>
        <tr>
          <td style="padding-top:10px;">
            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
              <tr>
                <td width="50%" valign="top" style="padding-right:16px;">{$colA}</td>
                <td width="50%" valign="top" style="padding-left:16px;">{$colB}</td>
              </tr>
            </table>
          </td>
        </tr>
        <tr><td height="20" style="font-size:0;line-height:0;">&nbsp;</td></tr>
        <tr>
          <td style="padding-top:16px;border-top:1px solid rgba(255,255,255,0.15);">
            <table width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:collapse;">
              <tr>
                <td valign="bottom" width="60%">
                  <div style="font-family:Arial,sans-serif;font-size:9px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:rgba(255,255,255,0.7);margin-bottom:3px;">Ticket Holder</div>
                  <div style="font-family:Arial,sans-serif;font-size:16px;font-weight:800;color:#ffffff;">{$userName}</div>
                </td>
                <td valign="bottom" width="40%" align="right">
                  {$badgeHtml}
                  <div style="font-family:Arial,sans-serif;font-size:9px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:rgba(255,255,255,0.7);margin-bottom:3px;">Ticket ID</div>
                  <div style="font-family:'Courier New',Courier,monospace;font-size:12px;font-weight:700;color:#ffffff;line-height:1.2;min-height:15px;">{$ticketId}</div>
                </td>
              </tr>
            </table>
          </td>
        </tr>
      </table>
    </td>
    
    <!-- Perforated Divider (Dotted line between Body and Stub) -->
    <td width="2" style="width:2px;border-left:2px dashed rgba(255,255,255,0.35);font-size:0;line-height:0;background-color:transparent;">&nbsp;</td>
    
    <!-- Stub Section (Right ~27% -> 198px) -->
    <td width="198" valign="middle" align="center" style="padding:24px 16px;width:198px;background-color:rgba(15,23,42,0.4);">
      <div style="margin-bottom:12px;text-align:center;">
        <span style="display:inline-block;font-family:Arial,sans-serif;font-size:12px;font-weight:900;letter-spacing:4px;color:#ffffff;text-transform:uppercase;">SCAN QRCODE</span>
      </div>
      <div style="display:inline-block;padding:8px;background:#ffffff;border-radius:10px;margin-bottom:10px;text-align:center;min-width:160px;min-height:160px;">
        {$qrHtml}
      </div>
      <div style="font-family:'Courier New',Courier,monospace;font-size:10px;font-weight:700;color:#ffffff;letter-spacing:1px;word-break:break-all;padding:0 5px;text-align:center;line-height:1.2;min-height:12px;">
        {$ticketId}
      </div>
    </td>
  </tr>
  </table>

    </td>
  </tr>
  </table>

</td></tr>
</table>

</body>
</html>
HTML;

        // Minify HTML to reduce size and prevent Gmail clipping
        $html = preg_replace('/<!--(.|\s)*?-->/', '', $html); // Remove comments
        $html = preg_replace('/\s+/', ' ', $html); // Collapse whitespace
        $html = str_replace("> <", "><", $html); // Remove whitespace between tags
        return trim($html);
    }

    private static function buildPdfHtml(
        string $eventTitle,
        string $userName,
        string $barcode,
        string $ticketId,
        string $eventDate,
        string $eventTime,
        string $badgeHtml,
        string $colA,
        string $colB,
        string $bgImage,
        string $qrHtml,
        string $year
    ): string {
        // ── Email-safe: always convert bgImage to a data: URI so it renders ────
        // in every client (local paths and remote URLs both get embedded).
        $bgDataUri = '';
        if ($bgImage !== '') {
            if (str_starts_with($bgImage, 'data:image/')) {
                $bgDataUri = $bgImage; // already a data URI
            } elseif (file_exists($bgImage) && filesize($bgImage) > 0) {
                // Local absolute path — embed directly
                $raw = @file_get_contents($bgImage);
                if ($raw !== false && $raw !== '') {
                    $ext = strtolower(pathinfo($bgImage, PATHINFO_EXTENSION));
                    $mimeMap = ['jpg' => 'image/jpeg','jpeg' => 'image/jpeg','png' => 'image/png','gif' => 'image/gif','webp' => 'image/webp'];
                    $mime = $mimeMap[$ext] ?? 'image/jpeg';
                    $bgDataUri = 'data:' . $mime . ';base64,' . base64_encode($raw);
                }
            } else {
                // Try via imageToDataUri (handles remote URLs, relative paths, etc.)
                $bgDataUri = self::imageToDataUri($bgImage, 2000000);
            }
        }

        // Build background style — only use data URI; avoid bare file paths
        $bgImgStyle = $bgDataUri !== ''
            ? "background-image:url('{$bgDataUri}');background-size:cover;background-position:center center;background-repeat:no-repeat;"
            : '';

        // Solid-colour layers for the two sections (some clients drop rgba() alpha)
        // We use a semi-opaque PNG overlay trick via a 1×1 data URI OR just solid dark colors
        $bodyBg    = '#0b1324'; // ~rgba(11,19,36,1)  — main body section
        $stubBg    = '#1e2b3e'; // ~rgba(30,41,59,1)  — stub / QR section

        $brandHeader = self::brandHeaderHtml('14pt', false); // PDF: data-URI (no mail cid:)


        return <<<PDF
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<title>Ticket</title>
<style>
  @page { margin: 0mm; size: 211.7mm 105.8mm; }
  * { box-sizing: border-box !important; }
  html, body {
    margin: 0 !important;
    padding: 0 !important;
    width: 800px !important;
    background: #0f172a !important;
    font-family: Arial, Helvetica, sans-serif;
    color: #ffffff;
    -webkit-print-color-adjust: exact !important;
    print-color-adjust: exact !important;
  }
  a, a:link, a:visited, a:hover, a[href] {
    color: #ffffff !important;
    text-decoration: none !important;
  }
  table { border-collapse: collapse !important; }
</style>
</head>
<body>
<!--
  Outermost wrapper: 800×400 ticket, background-image set here.
  position:relative so the overlay <td> cells can sit on top.
-->
<table width="800" cellpadding="0" cellspacing="0" border="0"
       style="width:800px !important;height:400px !important;border-collapse:collapse !important;margin:0;padding:0;{$bgImgStyle}background-color:#0f172a;">
  <tr>
    <!-- ░░ MAIN BODY (left 600 px) ░░ -->
    <td width="600" valign="top"
        style="width:600px !important;padding:26px 28px !important;background-color:{$bodyBg} !important;-webkit-print-color-adjust:exact !important;">

      <table width="544" cellpadding="0" cellspacing="0" border="0"
             style="width:544px;border-collapse:collapse;">

        <!-- Brand mark + Event title -->
        <tr>
          <td valign="top" style="padding-bottom:9px;">
            {$brandHeader}
            <div style="font-family:Arial,Helvetica,sans-serif;font-size:24px;font-weight:900;
                        text-transform:uppercase;line-height:1.2;color:#ffffff;letter-spacing:-0.5px;
                        margin-top:5px;">{$eventTitle}</div>
          </td>
        </tr>

        <!-- Detail columns -->
        <tr>
          <td valign="top" style="padding-bottom:10px;">
            <table width="544" cellpadding="0" cellspacing="0" border="0"
                   style="width:544px;border-collapse:collapse;">
              <tr>
                <td width="272" valign="top" style="width:272px;padding-right:12px;">{$colA}</td>
                <td width="272" valign="top" style="width:272px;padding-left:12px;">{$colB}</td>
              </tr>
            </table>
          </td>
        </tr>

        <!-- Footer: Holder + Ticket ID -->
        <tr>
          <td style="border-top:1px solid #3a4a60;padding-top:10px;">
            <table width="544" cellpadding="0" cellspacing="0" border="0"
                   style="width:544px;border-collapse:collapse;">
              <tr>
                <td width="326" valign="bottom" style="width:326px;">
                  <div style="font-family:Arial,Helvetica,sans-serif;font-size:9px;font-weight:700;
                              letter-spacing:2px;text-transform:uppercase;color:#94a3b8;
                              margin-bottom:2px;">Ticket Holder</div>
                  <div style="font-family:Arial,Helvetica,sans-serif;font-size:16px;font-weight:800;
                              color:#ffffff;">{$userName}</div>
                </td>
                <td width="218" valign="bottom" align="right" style="width:218px;">
                  {$badgeHtml}
                  <div style="font-family:Arial,Helvetica,sans-serif;font-size:9px;font-weight:700;
                              letter-spacing:2px;text-transform:uppercase;color:#94a3b8;
                              margin-bottom:2px;">Ticket ID</div>
                  <div style="font-family:'Courier New',Courier,monospace;font-size:11px;font-weight:700;
                              color:#ffffff;line-height:1.2;">{$ticketId}</div>
                </td>
              </tr>
            </table>
          </td>
        </tr>

      </table>
    </td>

    <!-- ░░ PERFORATED DIVIDER (2 px) ░░ -->
    <td width="2" style="width:2px !important;font-size:0;line-height:0;
                         border-left:2px dashed #4a5568;background-color:transparent !important;">&nbsp;</td>

    <!-- ░░ QR STUB (right 198 px) ░░ -->
    <td width="198" valign="middle" align="center"
        style="width:198px !important;padding:20px 12px !important;background-color:{$stubBg} !important;
               -webkit-print-color-adjust:exact !important;">

      <!-- SCAN QRCODE label -->
      <div style="margin-bottom:10px;text-align:center;">
        <span style="font-family:Arial,Helvetica,sans-serif;font-size:10px;font-weight:900;
                     letter-spacing:4px;color:#ffffff;text-transform:uppercase;">SCAN QRCODE</span>
      </div>

      <!-- QR white box — table layout avoids inline-block rendering bugs -->
      <table cellpadding="8" cellspacing="0" border="0" align="center"
             style="border-collapse:collapse;background:#ffffff;border-radius:8px;margin:0 auto 8px auto;">
        <tr>
          <td align="center" valign="middle" style="padding:8px;">
            {$qrHtml}
          </td>
        </tr>
      </table>

      <!-- Ticket ID below QR -->
      <div style="font-family:'Courier New',Courier,monospace;font-size:9px;font-weight:700;
                  color:#ffffff;letter-spacing:1px;word-break:break-all;padding:0 4px;
                  text-align:center;line-height:1.3;">{$ticketId}</div>
    </td>
  </tr>
</table>
</body>
</html>
PDF;
    }


    // ── OTP email ─────────────────────────────────────────────────────────────

    public static function sendVerificationOTP(
        string $to,
        string $name,
        string $otp,
        string $actionText = 'complete your sign in',
        int $expiryMinutes = 10
    ): array {
        $isPasswordReset = stripos($actionText, 'reset') !== false;
        $subjectText = $isPasswordReset ? "Reset password verification code" : "Your EventOut verification code";
        $subject = "=?UTF-8?B?" . base64_encode($subjectText) . "?=";
        $safeName = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $safeAction = htmlspecialchars($actionText, ENT_QUOTES, 'UTF-8');
        $year = date('Y');
        $brandLogo = self::brandHeaderLightHtml('22px');

        $body = <<<HTML
        <span style="display:none !important; visibility:hidden; mso-hide:all; font-size:1px; color:#ffffff; max-height:0px; max-width:0px; opacity:0; overflow:hidden;">EventOut &mdash; Your verification code is {$otp}.</span>
        <div style="font-family:Arial,sans-serif;max-width:600px;margin:auto;padding:40px 36px;
                    background:#ffffff;border-radius:16px;border:1px solid #f1f5f9;">
            <div style="text-align:center;margin-bottom:32px;">
                {$brandLogo}
                <p style="color:#64748b;margin-top:4px;font-size:14px;">Bringing your events to life</p>
            </div>
            <h2 style="color:#1e293b;font-size:20px;font-weight:700;margin-bottom:16px;">Secure Verification</h2>
            <p style="color:#475569;font-size:16px;line-height:1.6;margin-bottom:24px;">Hi <strong>{$safeName}</strong>,</p>
            <p style="color:#475569;font-size:16px;line-height:1.6;margin-bottom:32px;">
                Use the code below to {$safeAction}. It expires in {$expiryMinutes} minutes.
            </p>
            <div style="background:#f8fafc;padding:32px;text-align:center;border-radius:12px;
                        margin:32px 0;border:1px solid #e2e8f0;">
                <p style="margin:0 0 12px 0;color:#64748b;font-size:12px;
                           text-transform:uppercase;letter-spacing:2px;font-weight:700;">Verification Code</p>
                <div style="font-size:48px;font-weight:800;letter-spacing:8px;
                            color:#1e293b;font-family:'Courier New',monospace;">{$otp}</div>
            </div>
            <p style="color:#64748b;font-size:14px;line-height:1.6;margin-bottom:32px;">
                If you didn't request this, you can safely ignore it.
            </p>
            <hr style="border:0;border-top:1px solid #f1f5f9;margin:32px 0;">
            <p style="font-size:12px;color:#94a3b8;text-align:center;margin:0;">
                &copy; {$year} EventOut Inc. All rights reserved.
            </p>
        </div>
        HTML;

        return self::sendEmail($to, $subject, $body);
    }

    public static function sendPasswordResetOTP(string $to, string $name, string $otp): array
    {
        return self::sendVerificationOTP($to, $name, $otp, 'reset your password', 15);
    }

    // ── resolveLocalPath ───────────────────────────────────────────────────────

    private static function resolveLocalPath(string $path): string
    {
        $path = trim($path);
        if ($path === '' || str_starts_with($path, 'data:image/') || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return '';
        }

        $localPath = self::normalisePath($path);
        $projectRoot = rtrim(self::normalisePath(__DIR__ . '/../../'), '/');
        $pathsToCheck = [];

        // If path isn't a true absolute path with drive letter, resolve relative to project root / public
        if (!preg_match('/^[a-zA-Z]:/', $localPath)) {
            $cleanedPath = ltrim($localPath, '/\\');
            $pathsToCheck[] = $projectRoot . '/' . $cleanedPath;
            $pathsToCheck[] = $projectRoot . '/public/' . $cleanedPath;
        } else {
            $pathsToCheck[] = $localPath;
        }

        foreach ($pathsToCheck as $candidate) {
            if (file_exists($candidate) && filesize($candidate) > 0) {
                return $candidate;
            }
        }
        return '';
    }

    // ── sendTicketEmailFull ────────────────────────────────────────────────────

    /** Send a full rich ticket email without a file attachment. */
    public static function sendTicketEmailFull(
        string $to,
        array $ticketData,
        string|array $pdfPath = ''
    ): array {
        /* ── 1. DB sync ──────────────────────────────────────────── */
        $barcode = trim((string) ($ticketData['barcode'] ?? $ticketData['ticket_id'] ?? $ticketData['custom_id'] ?? ''));
        if ($barcode !== '' && empty($ticketData['ticket_id']) && empty($ticketData['custom_id'])) {
            $ticketData['ticket_id'] = $barcode;
        }

        if ($barcode !== '') {
            $dbConfigPath = __DIR__ . '/../../config/database.php';
            if (file_exists($dbConfigPath)) {
                require_once $dbConfigPath;
                $pdo = getPDO();

                if (isset($pdo) && $pdo instanceof \PDO) {
                    try {
                        $stmt = $pdo->prepare("
                            SELECT
                                t.barcode,
                                t.custom_id      AS ticket_id,
                                t.qr_code_path   AS qr_path,
                                t.status,
                                t.ticket_type,
                                t.user_id,
                                t.event_id,
                                e.event_name,
                                e.event_date,
                                e.event_time,
                                e.location,
                                e.address,
                                e.locations,
                                e.state,
                                e.image_path     AS event_image,
                                u.name           AS user_name,
                                p.amount,
                                p.id             AS order_id
                            FROM   tickets  t
                            JOIN   events   e ON e.id = t.event_id
                            JOIN   users    u ON u.id = t.user_id
                            LEFT JOIN payments p ON p.id = t.payment_id
                            WHERE  t.barcode = ?
                            LIMIT  1
                        ");
                        $stmt->execute([$barcode]);
                        $fresh = $stmt->fetch(\PDO::FETCH_ASSOC);

                        if ($fresh) {
                            // Merge: DB values fill gaps, but caller-supplied data (e.g. qr_base64) takes priority
                            $filteredFresh = array_filter($fresh, static fn($v) => $v !== null);
                            $ticketData = array_merge($filteredFresh, $ticketData);
                        }
                    } catch (\Throwable $dbEx) {
                        error_log('[EmailHelper] DB sync error: ' . $dbEx->getMessage());
                    }
                }
            }
        }

        /* ── 2. Subject ──────────────────────────────────────────── */
        $eventName = trim((string) ($ticketData['event_name'] ?? 'Event'));
        $subject = "Your Ticket for {$eventName} - EventOut";

        $embeddedImages = [];

        $eventImgRaw = $ticketData['event_image'] ?? '';
        $resolvedEventImgPath = self::resolveLocalPath($eventImgRaw);
        if ($resolvedEventImgPath !== '') {
            $uniqueEvtCid = 'event_image_' . substr(md5($eventImgRaw), 0, 8);
            $embeddedImages[] = [
                'path' => $resolvedEventImgPath,
                'cid'  => $uniqueEvtCid,
                'name' => 'event_image.png'
            ];
            $ticketData['event_image_cid'] = $uniqueEvtCid;
        }

        $emailTicketData = $ticketData;
        // Keep qr_base64 if available to ensure the unique QR code displays correctly
        $body = self::buildTicketHtml($emailTicketData, false);

        /* ── 3. Send email through SMTP without file attachments ─────────── */
        return self::sendEmail($to, $subject, $body, [], '', $embeddedImages);
    }

    /**
     * Generate a branded ticket PDF at $outputPath using the built-in
     * pure-PHP PDF writer (no external binaries — wkhtmltopdf was removed).
     * Used only for the user-initiated "Download Ticket" browser download;
     * ticket emails are attachment-free by design.
     *
     * Returns true if the PDF was written successfully.
     */
    public static function regeneratePdf(array $ticketData, string $outputPath): bool
    {
        try {
            $outputDir = dirname($outputPath);
            if (!is_dir($outputDir)) {
                @mkdir($outputDir, 0775, true);
            }
            return self::writeFallbackPdf($ticketData, $outputPath);
        } catch (\Throwable $e) {
            error_log('[EmailHelper] regeneratePdf exception: ' . $e->getMessage());
            return false;
        }
    }

    private static function writeFallbackPdf(array $ticketData, string $outputPath): bool
    {
        $lines = [
            'EventOut TICKET',
            'Event: ' . ($ticketData['event_name'] ?? 'Event'),
            'Attendee: ' . ($ticketData['buyer_name'] ?? $ticketData['user_name'] ?? 'Attendee'),
            'Date: ' . ($ticketData['event_date'] ?? 'TBC'),
            'Time: ' . ($ticketData['event_time'] ?? 'TBC'),
            'Venue: ' . ($ticketData['address'] ?? $ticketData['location'] ?? 'See event details'),
            'Ticket ID: ' . ($ticketData['barcode'] ?? $ticketData['ticket_id'] ?? 'N/A'),
        ];
        $escape = static fn(string $v): string => str_replace(['\\', '(', ')'], ['\\\\', '\(', '\)'], $v);
        $stream = "0.06 0.09 0.16 rg 0 0 675 315 re f\n";
        $stream .= "0.12 0.23 0.37 rg 0 0 165 315 re f\n";
        $stream .= "0.12 0.17 0.24 rg 497 0 178 315 re f\n";
        $stream .= "0.83 0.69 0.12 rg 21 270 62 18 re f\n1 1 1 rg\n";
        foreach ($lines as $i => $line) {
            $stream .= "BT\n/F1 11 Tf\n21 " . (235 - $i * 25) . " Td\n(" . $escape((string)$line) . ") Tj\nET\n";
        }
        $stream .= "0 0 0 rg 530 82 110 110 re f\n1 1 1 rg\nBT\n/F1 9 Tf\n530 260 Td\n(SCAN QRCODE) Tj\nET\n";

        // ── Brand block: coral rounded-square E-monogram + "EventOut." wordmark.
        // Matches the EventOut logo (design/logos E-monogram) so every generated
        // ticket PDF stays on-brand.
        $stream .= "q\n";
        $stream .= "1.00 0.35 0.37 rg\n"; // coral #ff5a5f
        $bx = 21; $by = 24; $bw = 34; $bh = 34; $r = 8;
        // Rounded-rect path via bezier corners (PDF origin bottom-left).
        $stream .= ($bx + $r) . " $by m\n";
        $stream .= ($bx + $bw - $r) . " $by l " . $bx + $bw . " $by " . $bx + $bw . " " . $by + $r . " " . $bx + $bw . " " . $by + $r . " c\n";
        $stream .= $bx + $bw . " " . $by + $bh - $r . " l " . $bx + $bw . " " . $by + $bh . " " . $bx + $bw - $r . " " . $by + $bh . " " . $bx + $bw - $r . " " . $by + $bh . " c\n";
        $stream .= ($bx + $r) . " " . $by + $bh . " l $bx " . $by + $bh . " $bx " . $by + $bh - $r . " $bx " . $by + $bh - $r . " c\n";
        $stream .= "$bx " . $by + $r . " l $bx $by " . $bx + $r . " $by " . $bx + $r . " $by c\n";
        $stream .= "h f\n";
        // White bold "E" monogram centred in the badge.
        $stream .= "1 1 1 rg BT /F2 19 Tf " . ($bx + 10) . " " . ($by + 9) . " Td (E) Tj ET\n";
        // White wordmark beside the badge.
        $stream .= "BT /F2 13 Tf " . ($bx + $bw + 8) . " " . ($by + 12) . " Td (EventOut.) Tj ET\n";
        $stream .= "Q\n";

        $objects = [
            "<< /Type /Catalog /Pages 2 0 R >>",
            "<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
            "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] /Resources << /Font << /F1 4 0 R /F2 6 0 R >> >> /Contents 5 0 R >>",
            "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
            "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream",
            "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
        ];
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [0];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $pdf .= "%" . str_repeat(" ", 512) . "\n";
        $xref = strlen($pdf);
        $pdf .= "xref\n0 7\n0000000000 65535 f \n";
        for ($i = 1; $i <= 6; $i++) $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        $pdf .= "trailer\n<< /Size 7 /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
        return file_put_contents($outputPath, $pdf, LOCK_EX) !== false && filesize($outputPath) > 0;
    }
}

// ─── 4. GLOBAL FUNCTION WRAPPERS ─────────────────────────────────────────────
if (!function_exists('sendEmail')) {
    function sendEmail(string $to, string $subject, string $body, array $attachments = [], string $altBody = ''): array
    {
        return EmailHelper::sendEmail($to, $subject, $body, $attachments, $altBody);
    }   
}

if (!function_exists('sendTicketEmail')) {
    function sendTicketEmail(string $to, string $userName, string $eventName, string $barcode, string $pdfPath = ''): array
    {
        return EmailHelper::sendTicketEmail($to, $userName, $eventName, $barcode, $pdfPath);
    }
}

if (!function_exists('sendTicketEmailFull')) {
    function sendTicketEmailFull(string $to, array $ticketData, string|array $pdfPath = ''): array
    {
        return EmailHelper::sendTicketEmailFull($to, $ticketData, $pdfPath);
    }
}

if (!function_exists('_detailCell')) {
    function _detailCell(string $label, string $value, string $class = ''): string
    {
        $classAttr = $class !== '' ? ' ' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') : '';
        $safeLabel = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
        return '<div class="detail-item' . $classAttr . '">'
            . '<span class="detail-label">' . $safeLabel . '</span>'
            . '<span class="detail-value">' . $value . '</span>'
            . '</div>';
    }
}
