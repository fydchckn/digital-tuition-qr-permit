<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';
require_once __DIR__ . '/includes/student_import.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

if (isAdminPost()) {
    $action = adminInput($_POST, 'action');

    if ($action === 'preview') {
        requireAdminCsrf('student-import.php');

        $file = $_FILES['csv_file'] ?? [];
        $uploadError = is_array($file) ? studentImportUploadError($file) : 'No CSV file was uploaded.';

        if ($uploadError !== null) {
            setAdminFlash('danger', $uploadError);
            redirectAdmin('student-import.php');
        }

        try {
            $parsed = studentImportReadCsv((string) $file['tmp_name']);
            $preview = studentImportBuildPreview($pdo, $parsed['rows']);

            $_SESSION['student_import_preview'] = [
                'token'      => bin2hex(random_bytes(32)),
                'created_at' => time(),
                'filename'   => basename((string) $file['name']),
                'rows'       => $preview['rows'],
                'summary'    => $preview['summary'],
            ];

            unset($_SESSION['student_import_result']);

            setAdminFlash(
                'success',
                sprintf(
                    'CSV checked: %d valid and %d rejected row(s). Review the preview before importing.',
                    $preview['summary']['valid'],
                    $preview['summary']['invalid']
                )
            );
        } catch (RuntimeException $exception) {
            setAdminFlash('danger', $exception->getMessage());
        } catch (Throwable $exception) {
            error_log('CSV preview failed: ' . $exception->getMessage());
            setAdminFlash('danger', 'The CSV file could not be checked.');
        }

        redirectAdmin('student-import.php');
    }

    if ($action === 'cancel_preview') {
        requireAdminCsrf('student-import.php');
        unset($_SESSION['student_import_preview']);
        setAdminFlash('info', 'CSV preview cleared. No records were imported.');
        redirectAdmin('student-import.php');
    }

    if ($action === 'import') {
        requireAdminCsrf('student-import.php');

        $preview = $_SESSION['student_import_preview'] ?? null;
        $submittedToken = (string) ($_POST['import_token'] ?? '');

        if (!is_array($preview) || !isset($preview['token'], $preview['created_at'], $preview['rows'])) {
            setAdminFlash('danger', 'The CSV preview expired. Upload the file again.');
            redirectAdmin('student-import.php');
        }

        $isExpired = (time() - (int) $preview['created_at']) > 1800;

        if ($isExpired || !hash_equals((string) $preview['token'], $submittedToken)) {
            unset($_SESSION['student_import_preview']);
            setAdminFlash('danger', 'The CSV preview expired or was invalid. Upload the file again.');
            redirectAdmin('student-import.php');
        }

        $programMap = studentImportProgramMap($pdo);
        $seenStudentNumbers = [];
        $seenUsernames = [];
        $seenEmails = [];
        $imported = 0;
        $rejected = [];
        $placeholderHash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);

        try {
            $pdo->beginTransaction();

            foreach ($preview['rows'] as $previewRow) {
                $line = (int) ($previewRow['line'] ?? 0);
                $data = is_array($previewRow['values'] ?? null) ? $previewRow['values'] : [];

                $validation = studentImportValidateRow(
                    $data,
                    $line,
                    $pdo,
                    $programMap,
                    $seenStudentNumbers,
                    $seenUsernames,
                    $seenEmails
                );

                if ($validation['errors'] !== []) {
                    $rejected[] = [
                        'line'           => $line,
                        'full_name'      => (string) ($validation['values']['full_name'] ?? ''),
                        'student_number' => (string) ($validation['values']['student_number'] ?? ''),
                        'errors'         => $validation['errors'],
                    ];

                    continue;
                }

                $values = $validation['values'];
                $pdo->exec('SAVEPOINT student_import_row');

                try {
                    $insert = $pdo->prepare(
                        'INSERT INTO users (full_name, username, email, password_hash, role, status)
                         VALUES (:full_name, :username, :email, :password_hash, :role, :status)'
                    );
                    $insert->execute([
                        'full_name'     => $values['full_name'],
                        'username'      => $values['username'],
                        'email'         => $values['email'],
                        'password_hash' => $placeholderHash,
                        'role'          => 'student',
                        'status'        => 'inactive',
                    ]);

                    $newUserId = (int) $pdo->lastInsertId();
                    $profileId = upsertStudentProfile($pdo, $newUserId, $values);

                    writeAuditLog(
                        $pdo,
                        $actorId,
                        'student_imported',
                        'student_profile',
                        $profileId,
                        null,
                        studentProfileAuditValues($values) + [
                            'user_id' => $newUserId,
                            'source'  => 'csv',
                            'file'    => (string) ($preview['filename'] ?? ''),
                        ]
                    );

                    $pdo->exec('RELEASE SAVEPOINT student_import_row');
                    $imported++;
                } catch (Throwable $rowException) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT student_import_row');
                    $pdo->exec('RELEASE SAVEPOINT student_import_row');

                    $rejected[] = [
                        'line'           => $line,
                        'full_name'      => (string) ($values['full_name'] ?? ''),
                        'student_number' => (string) ($values['student_number'] ?? ''),
                        'errors'         => ['The database rejected this row. It may conflict with an existing record.'],
                    ];

                    error_log('CSV row import failed on line ' . $line . ': ' . $rowException->getMessage());
                }
            }

            $summary = [
                'file'     => (string) ($preview['filename'] ?? ''),
                'total'    => count($preview['rows']),
                'imported' => $imported,
                'rejected' => count($rejected),
            ];

            writeAuditLog(
                $pdo,
                $actorId,
                'student_csv_import',
                'student_import',
                null,
                null,
                $summary
            );

            $pdo->commit();

            $_SESSION['student_import_result'] = [
                'summary' => $summary,
                'rejected' => $rejected,
            ];
            unset($_SESSION['student_import_preview']);

            if ($imported > 0) {
                setAdminFlash(
                    'success',
                    sprintf('Imported %d student record(s). %d row(s) were rejected.', $imported, count($rejected))
                );
            } else {
                setAdminFlash('warning', 'No student records were imported. All rows were rejected.');
            }

            redirectAdmin('student-import.php');
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log('CSV import failed: ' . $exception->getMessage());
            setAdminFlash('danger', 'The import was cancelled because the database transaction failed.');
            redirectAdmin('student-import.php');
        }
    }

    setAdminFlash('danger', 'Unknown import action.');
    redirectAdmin('student-import.php');
}

$preview = $_SESSION['student_import_preview'] ?? null;

if (is_array($preview) && (time() - (int) ($preview['created_at'] ?? 0)) > 1800) {
    unset($_SESSION['student_import_preview']);
    $preview = null;
}

$result = $_SESSION['student_import_result'] ?? null;
unset($_SESSION['student_import_result']);

$pageTitle = 'Student CSV Import';
$activeAdminNav = 'import';

adminLayoutStart($pageTitle, $activeAdminNav, 'Upload, validate, preview, and import sample student records.');
?>
<?php if (is_array($result)): ?>
    <?php $summary = is_array($result['summary'] ?? null) ? $result['summary'] : []; ?>
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white">
            <h2 class="h5 mb-0">Import Result</h2>
        </div>
        <div class="card-body">
            <p class="mb-2">
                File: <strong><?= e((string) ($summary['file'] ?? '—')) ?></strong>
            </p>
            <div class="row g-2 mb-3">
                <div class="col-sm-4">
                    <div class="border rounded p-2 text-center">
                        <div class="small text-muted">Total rows</div>
                        <div class="fs-4 fw-semibold"><?= e((string) ($summary['total'] ?? 0)) ?></div>
                    </div>
                </div>
                <div class="col-sm-4">
                    <div class="border rounded p-2 text-center">
                        <div class="small text-muted">Imported</div>
                        <div class="fs-4 fw-semibold text-success"><?= e((string) ($summary['imported'] ?? 0)) ?></div>
                    </div>
                </div>
                <div class="col-sm-4">
                    <div class="border rounded p-2 text-center">
                        <div class="small text-muted">Rejected</div>
                        <div class="fs-4 fw-semibold text-danger"><?= e((string) ($summary['rejected'] ?? 0)) ?></div>
                    </div>
                </div>
            </div>

            <div class="alert alert-info small mb-3">
                Imported accounts are <strong>inactive</strong> and have an unknown placeholder password.
                Open <a href="<?= e(adminUrl('students.php')) ?>">Student Records</a>, edit each imported student,
                set a real password, and activate the account before it can be used.
            </div>

            <?php if (($result['rejected'] ?? []) !== []): ?>
                <h3 class="h6">Rejected Rows</h3>
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col">Line</th>
                                <th scope="col">Name</th>
                                <th scope="col">Student No.</th>
                                <th scope="col">Reason</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($result['rejected'] as $rejectedRow): ?>
                                <tr>
                                    <td><?= e((string) ($rejectedRow['line'] ?? '—')) ?></td>
                                    <td><?= e((string) ($rejectedRow['full_name'] ?? '')) ?></td>
                                    <td><?= e((string) ($rejectedRow['student_number'] ?? '')) ?></td>
                                    <td class="small text-danger"><?= e(implode(' ', (array) ($rejectedRow['errors'] ?? []))) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-header bg-white">
                <h2 class="h5 mb-0">Upload CSV</h2>
            </div>
            <div class="card-body">
                <form method="post" action="<?= e(adminUrl('student-import.php')) ?>" enctype="multipart/form-data">
                    <?= adminCsrfField() ?>
                    <input type="hidden" name="action" value="preview">
                    <input type="hidden" name="MAX_FILE_SIZE" value="<?= e((string) STUDENT_IMPORT_MAX_BYTES) ?>">

                    <div class="mb-3">
                        <label class="form-label" for="csv_file">CSV File</label>
                        <input class="form-control" id="csv_file" name="csv_file" type="file" accept=".csv,text/csv" required>
                        <div class="form-text">Required columns: <?= e(implode(', ', studentImportRequiredColumns())) ?>. Maximum 2 MB and <?= e((string) STUDENT_IMPORT_MAX_ROWS) ?> rows.</div>
                    </div>

                    <button class="btn btn-primary" type="submit">Check CSV</button>
                </form>

                <hr>

                <h3 class="h6">Sample Format</h3>
                <p class="small text-muted">
                    Use fictional sample records during development. Create the program code first
                    (for example <code>BSIT</code>) because each row references an existing active program.
                    <a href="<?= e(adminUrl('program-form.php')) ?>">Add a program</a>.
                </p>
                <pre class="bg-light border rounded p-2 small mb-2">full_name,username,email,student_number,program_code,year_level,section,contact_number,address
Sample Student One,student.sample01,student.sample01@example.com,2026-0001,BSIT,1,1-A,09170000001,Sample City</pre>
                <a class="btn btn-sm btn-outline-secondary" href="<?= e(appUrl('assets/samples/student-import-sample.csv')) ?>">Download Sample CSV</a>
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card shadow-sm">
            <div class="card-header bg-white">
                <h2 class="h5 mb-0">Import Rules</h2>
            </div>
            <div class="card-body">
                <ul class="small text-muted mb-0">
                    <li>Only <code>.csv</code> files up to 2 MB are accepted, with a maximum of <?= e((string) STUDENT_IMPORT_MAX_ROWS) ?> data rows.</li>
                    <li>Required columns: <code><?= e(implode('</code>, <code>', studentImportRequiredColumns())) ?></code>.</li>
                    <li>Optional columns: <code><?= e(implode('</code>, <code>', studentImportOptionalColumns())) ?></code>.</li>
                    <li>Program codes must match an existing <strong>active</strong> program.</li>
                    <li>Duplicate student numbers, usernames, and emails are rejected both in the file and against the database.</li>
                    <li>Rows with errors are shown before import. Valid and rejected rows are reported after import.</li>
                    <li>There is no password column. Imported accounts are inactive until an administrator sets a password and activates them.</li>
                    <li>All changes are recorded in the append-only audit log.</li>
                </ul>
            </div>
        </div>
    </div>
</div>

<?php if (is_array($preview)): ?>
    <?php $summary = is_array($preview['summary'] ?? null) ? $preview['summary'] : []; ?>
    <div class="card shadow-sm mt-4">
        <div class="card-header bg-white d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2">
            <div>
                <h2 class="h5 mb-0">Preview: <?= e((string) ($preview['filename'] ?? 'CSV')) ?></h2>
                <p class="small text-muted mb-0">
                    <?= e((string) ($summary['total'] ?? 0)) ?> total,
                    <span class="text-success"><?= e((string) ($summary['valid'] ?? 0)) ?> valid</span>,
                    <span class="text-danger"><?= e((string) ($summary['invalid'] ?? 0)) ?> rejected</span>.
                </p>
            </div>
            <div class="d-flex flex-wrap gap-2">
                <form method="post" action="<?= e(adminUrl('student-import.php')) ?>" class="m-0">
                    <?= adminCsrfField() ?>
                    <input type="hidden" name="action" value="cancel_preview">
                    <button class="btn btn-outline-secondary btn-sm" type="submit">Cancel Preview</button>
                </form>
                <form method="post" action="<?= e(adminUrl('student-import.php')) ?>" class="m-0">
                    <?= adminCsrfField() ?>
                    <input type="hidden" name="action" value="import">
                    <input type="hidden" name="import_token" value="<?= e((string) ($preview['token'] ?? '')) ?>">
                    <button class="btn btn-success btn-sm" type="submit" <?= (int) ($summary['valid'] ?? 0) === 0 ? 'disabled' : '' ?> onclick="return confirm('Import the valid rows now? Rejected rows will not be imported.');">
                        Import Valid Rows
                    </button>
                </form>
            </div>
        </div>
        <div class="card-body">
            <div class="alert alert-warning small">
                Review all rejected rows before importing. If you import now, only rows marked valid are inserted.
                Rows are re-checked again during import.
            </div>

            <h3 class="h6">Rows Needing Attention</h3>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">Line</th>
                            <th scope="col">Name</th>
                            <th scope="col">Student No.</th>
                            <th scope="col">Program</th>
                            <th scope="col">Validation</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php $hasInvalidRows = false; ?>
                        <?php foreach ($preview['rows'] as $previewRow): ?>
                            <?php if ((bool) $previewRow['valid']) { continue; } ?>
                            <?php $hasInvalidRows = true; ?>
                            <tr>
                                <td><?= e((string) $previewRow['line']) ?></td>
                                <td><?= e((string) $previewRow['values']['full_name']) ?></td>
                                <td><?= e((string) $previewRow['values']['student_number']) ?></td>
                                <td><?= e((string) $previewRow['values']['program_code']) ?></td>
                                <td class="small text-danger"><?= e(implode(' ', (array) $previewRow['errors'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$hasInvalidRows): ?>
                            <?php adminEmptyRow(5, 'Every row passed validation.') ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
<?php endif; ?>
<?php
adminLayoutEnd();
