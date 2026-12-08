<?php
declare(strict_types=1);

/**
 * LOCAL SAMPLE PROGRAM CREATOR
 * ------------------------------------------------------------------
 * Run this file from the command line:
 *
 *   C:\xampp\php\php.exe database\create_sample_programs.php
 *
 * This creates a small set of fictional sample programs so the
 * program dropdown is usable during development. Existing program
 * codes are left unchanged.
 *
 * These are demo records only. Edit or deactivate them from the admin
 * Program page before using the system for real data.
 * ------------------------------------------------------------------
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$configFile = __DIR__ . '/../config/database.php';

if (!is_file($configFile)) {
    fwrite(STDERR, "Missing config/database.php. Copy config/database.example.php first.\n");
    exit(1);
}

$samplePrograms = [
    [
        'code'        => 'BSIT',
        'name'        => 'BS Information Technology',
        'description' => 'Sample program record for local development.',
    ],
    [
        'code'        => 'BSCS',
        'name'        => 'BS Computer Science',
        'description' => 'Sample program record for local development.',
    ],
    [
        'code'        => 'BSIS',
        'name'        => 'BS Information Systems',
        'description' => 'Sample program record for local development.',
    ],
    [
        'code'        => 'BSBA',
        'name'        => 'BS Business Administration',
        'description' => 'Sample program record for local development.',
    ],
    [
        'code'        => 'BSED',
        'name'        => 'Bachelor of Secondary Education',
        'description' => 'Sample program record for local development.',
    ],
];

require $configFile;

try {
    $pdo = getDatabaseConnection();
    $pdo->beginTransaction();

    $find = $pdo->prepare('SELECT id FROM programs WHERE code = :code LIMIT 1');
    $insert = $pdo->prepare(
        'INSERT INTO programs (code, name, description, is_active)
         VALUES (:code, :name, :description, 1)'
    );

    foreach ($samplePrograms as $program) {
        $find->execute(['code' => $program['code']]);

        if ($find->fetchColumn() !== false) {
            echo "SKIPPED: {$program['code']} already exists\n";
            continue;
        }

        $insert->execute([
            'code'        => $program['code'],
            'name'        => $program['name'],
            'description' => $program['description'],
        ]);

        echo "CREATED: {$program['code']} - {$program['name']}\n";
    }

    $pdo->commit();

    echo "\nSample programs are ready.\n";
    echo "Review them under Admin > Programs & Sections.\n";
} catch (Throwable $exception) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log('Sample program creation failed: ' . $exception->getMessage());
    fwrite(STDERR, "Sample program creation failed. Check that MySQL is running and the schema is imported.\n");
    exit(1);
}
