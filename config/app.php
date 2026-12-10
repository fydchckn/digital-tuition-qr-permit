<?php
declare(strict_types=1);

/**
 * SHARED APPLICATION CONFIGURATION
 * ------------------------------------------------------------------
 * This file contains settings and small helpers used by every page.
 * It does not contain database credentials.
 * ------------------------------------------------------------------
 */

const APP_NAME       = 'Digital Tuition Payment and QR Exam Permit System';
const APP_SHORT_NAME = 'ACLC Digital Tuition & QR Exam Permit';
const APP_TIMEZONE   = 'UTC';

/**
 * Institutional branding (ACLC College of Mandaue City).
 * The official logo lives at assets/images/aclc-logo.jpg.
 */
const APP_COLLEGE_NAME    = 'ACLC College of Mandaue City';
const APP_COLLEGE_SHORT   = 'ACLC College';
const APP_COLLEGE_CAMPUS  = 'Mandaue City';
const APP_LOGO_PATH       = 'assets/images/aclc-logo.jpg';

date_default_timezone_set(APP_TIMEZONE);

/**
 * Work out the URL path of the project.
 *
 * XAMPP example:
 *   Project folder : C:\xampp\htdocs\digital-tuition-qr-permit
 *   Document root  : C:\xampp\htdocs
 *   Result         : /digital-tuition-qr-permit
 *
 * PHP built-in server example:
 *   Result         : (empty string)
 */
function appBasePath(): string
{
    static $basePath = null;

    if ($basePath !== null) {
        return $basePath;
    }

    $projectRoot  = realpath(dirname(__DIR__));
    $documentRoot = isset($_SERVER['DOCUMENT_ROOT'])
        ? realpath((string) $_SERVER['DOCUMENT_ROOT'])
        : false;

    if ($projectRoot === false || $documentRoot === false) {
        $basePath = '';
        return $basePath;
    }

    $projectRoot  = str_replace('\\', '/', $projectRoot);
    $documentRoot = rtrim(str_replace('\\', '/', $documentRoot), '/');

    if ($projectRoot === $documentRoot) {
        $basePath = '';
    } elseif (str_starts_with($projectRoot, $documentRoot . '/')) {
        $basePath = substr($projectRoot, strlen($documentRoot));
    } else {
        $basePath = '';
    }

    return $basePath;
}

/**
 * Build a URL path that works from any folder in the project.
 */
function appUrl(string $path = ''): string
{
    $base = rtrim(appBasePath(), '/');
    $path = ltrim($path, '/');

    if ($path === '') {
        return $base === '' ? '/' : $base . '/';
    }

    return $base . '/' . $path;
}

/**
 * URL of the official institutional logo.
 */
function appLogoUrl(): string
{
    return appUrl(APP_LOGO_PATH);
}

/**
 * Redirect and stop the current script.
 */
function redirect(string $path): never
{
    header('Location: ' . appUrl($path));
    exit;
}

/**
 * Safely escape text before printing it in HTML.
 */
function e(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
