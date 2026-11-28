<?php
/**
 * Backward-compatible Google OAuth callback endpoint.
 *
 * GOOGLE_REDIRECT_URI is registered in Google Cloud as
 * /api/auth/google-signin.php. Keep this URL stable for the already-published
 * mobile app and delegate the complete callback/token validation flow to the
 * canonical Google auth handler.
 */
require_once __DIR__ . '/google-handler.php';
