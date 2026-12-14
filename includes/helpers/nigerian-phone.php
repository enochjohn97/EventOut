<?php
if (!function_exists('normalizeNigerianProfilePhone')) {
    /** Accept 11 local digits or 13 digits with 234; store local 11-digit form. */
    function normalizeNigerianProfilePhone(string $phone): ?string
    {
        $digits = preg_replace('/\\D+/', '', trim($phone));
        if ($digits === '') return '';
        if (preg_match('/^0[789][01]\\d{8}$/', $digits)) return $digits;
        if (preg_match('/^234[789][01]\\d{8}$/', $digits)) return '0' . substr($digits, 3);
        return null;
    }
}
