<?php
declare(strict_types=1);

/**
 * EXAMPLE DATABASE CONFIGURATION
 * ------------------------------------------------------------------
 * 1. Copy this file and rename the copy to: database.php
 * 2. Replace the placeholder values below with your local MySQL details.
 * 3. Never commit database.php to GitHub.
 *
 * Default XAMPP values are usually:
 *   DB_HOST = 127.0.0.1
 *   DB_PORT = 3306
 *   DB_NAME = digital_tuition_qr_permit
 *   DB_USER = root
 *   DB_PASS = (empty password)
 * ------------------------------------------------------------------
 */

const DB_HOST = '127.0.0.1';
const DB_PORT = '3306';
const DB_NAME = 'digital_tuition_qr_permit';
const DB_USER = 'your_mysql_username';
const DB_PASS = 'your_mysql_password';
const DB_CHARSET = 'utf8mb4';

// All timestamps in this project are handled in UTC.
const DB_TIMEZONE = '+00:00';

/**
 * Return one reusable PDO connection for the whole request.
 *
 * The connection uses:
 * - exceptions for errors
 * - associative arrays for fetched rows
 * - real prepared statements (not emulated)
 * - UTC as the database session time zone
 *
 * @throws RuntimeException when the connection cannot be established.
 */
function getDatabaseConnection(): PDO
{
    static $connection = null;

    if ($connection instanceof PDO) {
        return $connection;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=%s',
        DB_HOST,
        DB_PORT,
        DB_NAME,
        DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_STRINGIFY_FETCHES  => false,
    ];

    try {
        $connection = new PDO($dsn, DB_USER, DB_PASS, $options);

        // Keep PHP and MySQL timestamps aligned to UTC.
        $connection->exec('SET time_zone = ' . $connection->quote(DB_TIMEZONE));

        return $connection;
    } catch (PDOException $exception) {
        // Log the technical message for the developer, but never show
        // credentials or raw PDO errors on the page.
        error_log('Database connection failed: ' . $exception->getMessage());

        throw new RuntimeException(
            'Unable to connect to the database. Please check your local configuration.',
            0,
            $exception
        );
    }
}
