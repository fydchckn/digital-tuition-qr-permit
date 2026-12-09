<?php
declare(strict_types=1);

/**
 * STUDENT CSV IMPORT HELPERS
 * ------------------------------------------------------------------
 * The importer deliberately uses a two-step flow:
 *   1. upload -> parse -> validate -> preview stored in the session
 *   2. confirm -> validate again -> insert inside a transaction
 *
 * No password is read from the CSV. Imported student accounts start
 * inactive with an unknown placeholder password. An administrator must
 * set a real password through the student edit form before the student
 * can log in.
 * ------------------------------------------------------------------
 */

const STUDENT_IMPORT_MAX_BYTES = 2097152; // 2 MB
const STUDENT_IMPORT_MAX_ROWS  = 300;

/**
 * Required CSV columns, in the recommended order.
 *
 * @return string[]
 */
function studentImportRequiredColumns(): array
{
    return ['full_name', 'username', 'email', 'student_number', 'program_code', 'year_level'];
}

/**
 * Optional CSV columns.
 *
 * @return string[]
 */
function studentImportOptionalColumns(): array
{
    return ['section', 'contact_number', 'address'];
}

/**
 * Normalize one CSV header cell.
 */
function studentImportHeader(string $value): string
{
    $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;

    return strtolower(trim($value));
}

/**
 * Read a CSV file into a header list and data rows.
 *
 * @return array{headers: string[], rows: array<int, array{line: int, data: array<string, string>}>}
 *
 * @throws RuntimeException when the file is malformed or too large.
 */
function studentImportReadCsv(string $filePath): array
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        throw new RuntimeException('The uploaded file could not be read.');
    }

    $sample = (string) file_get_contents($filePath, false, null, 0, 4096);

    if (str_contains($sample, "\0")) {
        throw new RuntimeException('The uploaded file does not look like a CSV file.');
    }

    $handle = fopen($filePath, 'rb');

    if ($handle === false) {
        throw new RuntimeException('The uploaded file could not be opened.');
    }

    $rawHeaders = fgetcsv($handle, null, ',', '"', '');
    $line = 1;

    if ($rawHeaders === false || $rawHeaders === [null]) {
        fclose($handle);
        throw new RuntimeException('The CSV file is empty.');
    }

    $headers = array_map('studentImportHeader', $rawHeaders);

    if (in_array('', $headers, true)) {
        fclose($handle);
        throw new RuntimeException('One or more CSV column names are blank.');
    }

    if (count($headers) !== count(array_unique($headers))) {
        fclose($handle);
        throw new RuntimeException('The CSV file has duplicate column names.');
    }

    $missing = array_values(array_diff(studentImportRequiredColumns(), $headers));

    if ($missing !== []) {
        fclose($handle);
        throw new RuntimeException('Missing required CSV column(s): ' . implode(', ', $missing) . '.');
    }

    $rows = [];

    while (($data = fgetcsv($handle, null, ',', '"', '')) !== false) {
        $line++;

        if ($data === [null] || (count($data) === 1 && trim((string) $data[0]) === '')) {
            continue;
        }

        if (count($rows) >= STUDENT_IMPORT_MAX_ROWS) {
            fclose($handle);
            throw new RuntimeException('The CSV file has too many rows. The limit is ' . STUDENT_IMPORT_MAX_ROWS . ' data rows.');
        }

        $row = [];

        foreach ($headers as $index => $header) {
            $row[$header] = trim((string) ($data[$index] ?? ''));
        }

        $rows[] = [
            'line' => $line,
            'data' => $row,
        ];
    }

    fclose($handle);

    if ($rows === []) {
        throw new RuntimeException('The CSV file has headers but no student data rows.');
    }

    return ['headers' => $headers, 'rows' => $rows];
}

/**
 * Load all programs keyed by uppercase program code.
 *
 * @return array<string, array<string, mixed>>
 */
function studentImportProgramMap(PDO $pdo): array
{
    $map = [];

    foreach ($pdo->query('SELECT id, code, name, is_active FROM programs ORDER BY code')->fetchAll() as $program) {
        $map[strtoupper((string) $program['code'])] = $program;
    }

    return $map;
}

/**
 * Register a CSV-unique value and report duplicates.
 *
 * @param array<string, int> $seen
 * @param string[]           $errors
 */
function studentImportRegisterUnique(array &$seen, string $value, int $line, string $label, array &$errors): void
{
    if ($value === '') {
        return;
    }

    $key = strtolower($value);

    if (isset($seen[$key])) {
        $errors[] = sprintf(
            'Duplicate %s in the CSV file (also on line %d).',
            $label,
            $seen[$key]
        );

        return;
    }

    $seen[$key] = $line;
}

/**
 * Validate one CSV row.
 *
 * @param array<string, string>     $data
 * @param array<string, array<string, mixed>> $programMap
 * @param array<string, int>        $seenStudentNumbers
 * @param array<string, int>        $seenUsernames
 * @param array<string, int>        $seenEmails
 * @return array{values: array<string, mixed>, errors: string[]}
 */
function studentImportValidateRow(
    array $data,
    int $line,
    PDO $pdo,
    array $programMap,
    array &$seenStudentNumbers,
    array &$seenUsernames,
    array &$seenEmails
): array {
    $values = [
        'full_name'      => trim((string) ($data['full_name'] ?? '')),
        'username'       => trim((string) ($data['username'] ?? '')),
        'email'          => trim((string) ($data['email'] ?? '')),
        'student_number' => trim((string) ($data['student_number'] ?? '')),
        'program_code'   => strtoupper(trim((string) ($data['program_code'] ?? ''))),
        'year_level'     => (int) trim((string) ($data['year_level'] ?? '')),
        'section'        => trim((string) ($data['section'] ?? '')),
        'contact_number' => trim((string) ($data['contact_number'] ?? '')),
        'address'        => trim((string) ($data['address'] ?? '')),
        'program_id'     => 0,
    ];

    $errors = [];

    if ($values['full_name'] === '') {
        $errors[] = 'Full name is required.';
    } elseif (strlen($values['full_name']) > 150) {
        $errors[] = 'Full name must be 150 characters or fewer.';
    }

    if ($values['username'] === '') {
        $errors[] = 'Username is required.';
    } elseif (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $values['username'])) {
        $errors[] = 'Username must use 3-50 letters, numbers, dots, underscores, or hyphens.';
    }

    if ($values['email'] === '') {
        $errors[] = 'Email is required.';
    } elseif (strlen($values['email']) > 150 || filter_var($values['email'], FILTER_VALIDATE_EMAIL) === false) {
        $errors[] = 'Email is not valid (maximum 150 characters).';
    }

    if ($values['student_number'] === '') {
        $errors[] = 'Student number is required.';
    } elseif (!preg_match('/^[A-Za-z0-9-]{3,30}$/', $values['student_number'])) {
        $errors[] = 'Student number must use 3-30 letters, numbers, or hyphens.';
    }

    if (!in_array($values['year_level'], yearLevelOptions(), true)) {
        $errors[] = 'Year level must be between 1 and 4 (1st-4th year).';
    }

    if (strlen($values['section']) > 50) {
        $errors[] = 'Section must be 50 characters or fewer.';
    }

    if (strlen($values['contact_number']) > 30) {
        $errors[] = 'Contact number must be 30 characters or fewer.';
    }

    if (strlen($values['address']) > 255) {
        $errors[] = 'Address must be 255 characters or fewer.';
    }

    // Track duplicates inside the uploaded file, even when another
    // field on the row is invalid. This prevents ambiguous imports.
    studentImportRegisterUnique($seenStudentNumbers, $values['student_number'], $line, 'student number', $errors);
    studentImportRegisterUnique($seenUsernames, $values['username'], $line, 'username', $errors);
    studentImportRegisterUnique($seenEmails, $values['email'], $line, 'email address', $errors);

    if ($values['program_code'] === '') {
        $errors[] = 'Program code is required.';
    } elseif (!isset($programMap[$values['program_code']])) {
        $errors[] = 'Program code "' . $values['program_code'] . '" does not exist.';
    } else {
        $program = $programMap[$values['program_code']];
        $values['program_id'] = (int) $program['id'];

        if ((int) $program['is_active'] !== 1) {
            $errors[] = 'Program "' . $values['program_code'] . '" is inactive.';
        }
    }

    if ($values['student_number'] !== '') {
        $statement = $pdo->prepare('SELECT id FROM student_profiles WHERE student_number = :student_number LIMIT 1');
        $statement->execute(['student_number' => $values['student_number']]);

        if ($statement->fetchColumn() !== false) {
            $errors[] = 'That student number already exists in the database.';
        }
    }

    if ($values['username'] !== '') {
        $statement = $pdo->prepare('SELECT id FROM users WHERE username = :username LIMIT 1');
        $statement->execute(['username' => $values['username']]);

        if ($statement->fetchColumn() !== false) {
            $errors[] = 'That username already exists in the database.';
        }
    }

    if ($values['email'] !== '') {
        $statement = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
        $statement->execute(['email' => $values['email']]);

        if ($statement->fetchColumn() !== false) {
            $errors[] = 'That email address already exists in the database.';
        }
    }

    return ['values' => $values, 'errors' => $errors];
}

/**
 * Validate every parsed row and build a preview structure.
 *
 * @param array<int, array{line: int, data: array<string, string>}> $rows
 * @return array{rows: array<int, array<string, mixed>>, summary: array<string, int>}
 */
function studentImportBuildPreview(PDO $pdo, array $rows): array
{
    $programMap = studentImportProgramMap($pdo);
    $seenStudentNumbers = [];
    $seenUsernames = [];
    $seenEmails = [];
    $validCount = 0;
    $previewRows = [];

    foreach ($rows as $row) {
        $validation = studentImportValidateRow(
            $row['data'],
            (int) $row['line'],
            $pdo,
            $programMap,
            $seenStudentNumbers,
            $seenUsernames,
            $seenEmails
        );

        $isValid = $validation['errors'] === [];

        if ($isValid) {
            $validCount++;
        }

        $previewRows[] = [
            'line'   => (int) $row['line'],
            'values' => $validation['values'],
            'errors' => $validation['errors'],
            'valid'  => $isValid,
        ];
    }

    return [
        'rows'    => $previewRows,
        'summary' => [
            'total'   => count($previewRows),
            'valid'   => $validCount,
            'invalid' => count($previewRows) - $validCount,
        ],
    ];
}

/**
 * Detect the MIME type of an uploaded CSV file.
 */
function studentImportMimeType(string $filePath): string
{
    if (!function_exists('finfo_open')) {
        return '';
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);

    if ($finfo === false) {
        return '';
    }

    $mime = finfo_file($finfo, $filePath);
    finfo_close($finfo);

    return is_string($mime) ? strtolower($mime) : '';
}

/**
 * Validate the shape of the uploaded file before parsing it.
 *
 * @return string|null Error message or null when acceptable.
 */
function studentImportUploadError(array $file): ?string
{
    if (!isset($file['error']) || is_array($file['error'])) {
        return 'No CSV file was uploaded.';
    }

    if ((int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return 'Choose a CSV file to upload.';
    }

    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        return 'The upload failed. Check the file and try again.';
    }

    $size = (int) ($file['size'] ?? 0);

    if ($size <= 0) {
        return 'The uploaded file is empty.';
    }

    if ($size > STUDENT_IMPORT_MAX_BYTES) {
        return 'The CSV file must be 2 MB or smaller.';
    }

    $name = (string) ($file['name'] ?? '');

    if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'csv') {
        return 'Only .csv files are accepted.';
    }

    $tmpPath = (string) ($file['tmp_name'] ?? '');

    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        return 'The uploaded file could not be verified.';
    }

    $allowedMimeTypes = [
        'text/plain',
        'text/csv',
        'text/comma-separated-values',
        'application/csv',
        'application/vnd.ms-excel',
    ];
    $mime = studentImportMimeType($tmpPath);

    if ($mime !== '' && !in_array($mime, $allowedMimeTypes, true)) {
        return 'The uploaded file does not look like a CSV document.';
    }

    return null;
}
