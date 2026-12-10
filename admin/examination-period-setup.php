<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);
$programs = programOptions($pdo);
$errors = [];
$generalError = null;
$reviewMode = false;
$savedPeriods = [];
$semesterValues = ['school_year' => '', 'semester' => 'first', 'semester_start_date' => '', 'semester_end_date' => ''];
$periodNames = canonicalExamPeriodNames();
$periodRows = [];
foreach ($periodNames as $name) {
    $periodRows[$name] = ['name' => $name, 'exam_start_date' => '', 'exam_end_date' => '', 'assessment_due_date' => '', 'payment_cutoff_date' => '', 'permit_validity_start_date' => '', 'permit_validity_end_date' => '', 'status' => 'draft'];
}
$feeRowsByPeriod = [];

function defaultFeeRows(?array $programs = null, string $defaultAmount = ''): array
{
    $rows = [];
    foreach ($programs ?? [] as $program) {
        if ((int) ($program['is_active'] ?? 1) !== 1) {
            continue;
        }
        $programId = (int) ($program['id'] ?? 0);
        if ($programId <= 0) {
            continue;
        }
        $rows[] = [
            'fee_id' => 0,
            'program_id' => $programId,
            'year_level' => '',
            'section' => '',
            'name' => 'Examination Fee',
            'amount' => $defaultAmount,
            'is_active' => '1',
        ];
    }
    if ($rows !== []) {
        return $rows;
    }
    return [['fee_id' => 0, 'program_id' => 0, 'year_level' => '', 'section' => '', 'name' => 'Examination Fee', 'amount' => $defaultAmount, 'is_active' => '1']];
}

/**
 * Ensure every active program has a fee row for the period so the exam setup
 * automatically applies to all programs, not just one manually selected one.
 *
 * @param array<int,array<string,mixed>> $rows
 * @param array<int,array<string,mixed>> $programs
 * @return array<int,array<string,mixed>>
 */
function ensureAllProgramsInFeeRows(array $rows, array $programs, string $defaultAmount = ''): array
{
    if ($rows === []) {
        return defaultFeeRows($programs, $defaultAmount);
    }

    $covered = [];
    foreach ($rows as $row) {
        $covered[(int) ($row['program_id'] ?? 0)] = true;
    }

    foreach ($programs as $program) {
        if ((int) ($program['is_active'] ?? 1) !== 1) {
            continue;
        }
        $programId = (int) ($program['id'] ?? 0);
        if ($programId <= 0 || isset($covered[$programId])) {
            continue;
        }
        $rows[] = [
            'fee_id' => 0,
            'program_id' => $programId,
            'year_level' => '',
            'section' => '',
            'name' => 'Examination Fee',
            'amount' => $defaultAmount,
            'is_active' => '1',
        ];
        $covered[$programId] = true;
    }

    return array_values($rows);
}

foreach ($periodNames as $name) {
    $feeRowsByPeriod[$name] = defaultFeeRows($programs);
}

function setupNormalizeFeeRowsForPeriod(array $input, string $periodKey, array $programs = []): array
{
    $all = $input['fees'][$periodKey] ?? [];
    $rows = [];
    $count = 0;
    foreach (['fee_id', 'program_id', 'year_level', 'section', 'name', 'amount', 'is_active'] as $k) {
        if (isset($all[$k]) && is_array($all[$k])) {
            $count = max($count, count($all[$k]));
        }
    }
    if ($count === 0) {
        $count = 1;
    }
    for ($i = 0; $i < $count; $i++) {
        $rows[] = [
            'fee_id' => (int) (($all['fee_id'][$i] ?? 0)),
            'program_id' => (int) (($all['program_id'][$i] ?? 0)),
            'year_level' => trim((string) ($all['year_level'][$i] ?? '')),
            'section' => trim((string) ($all['section'][$i] ?? '')),
            'name' => trim((string) ($all['name'][$i] ?? 'Examination Fee')),
            'amount' => trim((string) ($all['amount'][$i] ?? '')),
            'is_active' => trim((string) ($all['is_active'][$i] ?? '1')),
        ];
    }
    $filtered = [];
    foreach ($rows as $row) {
        $isEmpty = ((int) $row['fee_id'] <= 0) && $row['program_id'] <= 0 && $row['year_level'] === '' && $row['section'] === '' && ($row['name'] === '' || $row['name'] === 'Examination Fee') && $row['amount'] === '';
        if (!$isEmpty) {
            $filtered[] = $row;
        }
    }
    return $filtered !== [] ? array_values($filtered) : defaultFeeRows($programs);
}

function loadExistingSemesterSetupIntoForm(PDO $pdo, string $schoolYear, string $semester, array &$semesterValues, array &$periodRows, array &$feeRowsByPeriod): bool
{
    $found = false;
    $activePrograms = programOptions($pdo);
    $semesterValues['school_year'] = $schoolYear;
    $semesterValues['semester'] = $semester;
    $cal = loadSemesterCalendar($pdo, $schoolYear, $semester);
    if ($cal !== null) {
        $semesterValues['semester_start_date'] = (string) $cal['start_date'];
        $semesterValues['semester_end_date'] = (string) $cal['end_date'];
        $found = true;
    }
    $setup = loadSemesterPeriodSetup($pdo, $schoolYear, $semester);
    foreach (canonicalExamPeriodNames() as $name) {
        $item = $setup[$name] ?? ['period' => null, 'fees' => []];
        $p = $item['period'];
        if ($p !== null) {
            $found = true;
            $periodRows[$name] = [
                'name' => (string) $p['name'], // preserve existing DB name (may be legacy alias like "Prelim")
                'exam_start_date' => (string) ($p['exam_start_date'] ?? ''),
                'exam_end_date' => (string) ($p['exam_end_date'] ?? ''),
                'assessment_due_date' => (string) ($p['assessment_due_date'] ?? ''),
                'payment_cutoff_date' => (string) ($p['payment_cutoff_date'] ?? ''),
                'permit_validity_start_date' => (string) ($p['permit_validity_start_date'] ?? ''),
                'permit_validity_end_date' => (string) ($p['permit_validity_end_date'] ?? ''),
                'status' => (string) ($p['status'] ?? 'draft'),
            ];
            $rows = [];
            foreach (($item['fees'] ?? []) as $fee) {
                $rows[] = [
                    'fee_id' => (int) $fee['id'],
                    'program_id' => (int) $fee['program_id'],
                    'year_level' => $fee['year_level'] !== null ? (string) ((int) $fee['year_level']) : '',
                    'section' => (string) ($fee['section'] ?? ''),
                    'name' => (string) ($fee['name'] ?? 'Examination Fee'),
                    'amount' => number_format((float) ($fee['amount'] ?? 0), 2, '.', ''),
                    'is_active' => (string) ((int) ($fee['is_active'] ?? 1)),
                ];
            }
            $defaultAmount = '';
            foreach ($rows as $existingRow) {
                if (trim((string) ($existingRow['amount'] ?? '')) !== '') {
                    $defaultAmount = (string) $existingRow['amount'];
                    break;
                }
            }
            $feeRowsByPeriod[$name] = ensureAllProgramsInFeeRows($rows, $activePrograms, $defaultAmount);
        } else {
            $periodRows[$name]['name'] = $name;
            $feeRowsByPeriod[$name] = defaultFeeRows($activePrograms);
        }
    }
    return $found;
}

function setupFeeRowValidation(array $row, PDO $pdo): array
{
    $yearLevelRaw = trim((string) ($row['year_level'] ?? ''));
    $sectionRaw = trim((string) ($row['section'] ?? ''));
    $values = [
        'fee_id' => (int) ($row['fee_id'] ?? 0),
        'examination_period_id' => 0,
        'program_id' => (int) ($row['program_id'] ?? 0),
        'year_level' => $yearLevelRaw === '' ? null : (int) $yearLevelRaw,
        'section' => $sectionRaw === '' ? null : $sectionRaw,
        'name' => trim((string) ($row['name'] ?? '')) !== '' ? trim((string) ($row['name'] ?? '')) : 'Examination Fee',
        'amount' => trim((string) ($row['amount'] ?? '')),
        'is_active' => trim((string) ($row['is_active'] ?? '1')) !== '' ? trim((string) ($row['is_active'] ?? '1')) : '1',
    ];
    $errors = [];
    if ($values['program_id'] <= 0) {
        $errors['program_id'] = 'Select a program.';
    } else {
        $st = $pdo->prepare('SELECT id,is_active FROM programs WHERE id=:id LIMIT 1');
        $st->execute(['id' => $values['program_id']]);
        $p = $st->fetch();
        if ($p === false) {
            $errors['program_id'] = 'The selected program does not exist.';
        } elseif ((int) $p['is_active'] !== 1) {
            $errors['program_id'] = 'Choose an active program.';
        }
    }
    if ($yearLevelRaw !== '' && !in_array($values['year_level'], yearLevelOptions(), true)) {
        $errors['year_level'] = 'Select a valid year level (1st to 4th year), or leave blank for all year levels.';
    }
    if ($values['section'] !== null && strlen($values['section']) > 50) {
        $errors['section'] = 'Section must be 50 characters or fewer.';
    }
    if ($values['name'] === '') {
        $errors['name'] = 'Fee name is required.';
    } elseif (strlen($values['name']) > 100) {
        $errors['name'] = 'Fee name must be 100 characters or fewer.';
    }
    if ($values['amount'] === '') {
        $errors['amount'] = 'Amount is required.';
    } elseif (!preg_match('/^\d+(\.\d{1,2})?$/', $values['amount'])) {
        $errors['amount'] = 'Enter a valid amount with up to two decimal places.';
    } elseif ((float) $values['amount'] < 0) {
        $errors['amount'] = 'Amount cannot be negative.';
    } elseif ((float) $values['amount'] > 9999999999.99) {
        $errors['amount'] = 'Amount is too large.';
    }
    if (!in_array($values['is_active'], ['0', '1'], true)) {
        $errors['is_active'] = 'Select a valid status.';
    }
    return ['values' => $values, 'errors' => $errors];
}

function periodKey(string $name): string
{
    return (string) preg_replace('/[^a-z0-9]+/i', '_', strtolower($name));
}

// GET load: /admin/examination-period-setup.php?school_year=YYYY-YYYY&semester=first&load=1
if (!isAdminPost()) {
    $getSchoolYear = trim((string) ($_GET['school_year'] ?? ''));
    $getSemester = trim((string) ($_GET['semester'] ?? ''));
    $getLoad = trim((string) ($_GET['load'] ?? ''));
    if ($getLoad === '1' && $getSchoolYear !== '' && in_array($getSemester, semesterValues(), true)) {
        $loaded = loadExistingSemesterSetupIntoForm($pdo, $getSchoolYear, $getSemester, $semesterValues, $periodRows, $feeRowsByPeriod);
        if ($loaded) {
            setAdminFlash('info', 'Loaded existing setup for ' . $getSchoolYear . ' / ' . semesterLabel($getSemester) . '. Review/edit then Review/Save.');
        } else {
            setAdminFlash('info', 'No saved semester setup found for ' . $getSchoolYear . ' / ' . semesterLabel($getSemester) . '. You can configure it now.');
        }
    }
}

if (isAdminPost()) {
    $action = adminInput($_POST, 'action');
    requireAdminCsrf('examination-period-setup.php');

    $semValidation = validateSemesterCalendarData($_POST, $pdo);
    $semesterValues = $semValidation['values'];
    $errors = $semValidation['errors'];
    if (!in_array($semesterValues['semester'], guidedSemesterValues(), true)) {
        $errors['semester'] = 'Select First Semester or Second Semester for this guided setup.';
    }

    if ($action === 'load') {
        if ($semesterValues['school_year'] === '' || !in_array($semesterValues['semester'], semesterValues(), true)) {
            $generalError = 'Select a school year and semester first, then click Load Existing Setup.';
        } else {
            $loaded = loadExistingSemesterSetupIntoForm($pdo, $semesterValues['school_year'], $semesterValues['semester'], $semesterValues, $periodRows, $feeRowsByPeriod);
            $errors = [];
            $generalError = null;
            setAdminFlash('info', $loaded
                ? 'Loaded existing setup for ' . $semesterValues['school_year'] . ' / ' . semesterLabel($semesterValues['semester']) . '. Review/edit then Review/Save.'
                : 'No saved setup found for ' . $semesterValues['school_year'] . ' / ' . semesterLabel($semesterValues['semester']) . '. You can configure it now.');
        }
    } else {
        foreach ($periodNames as $name) {
            $k = periodKey($name);
            $periodRows[$name] = [
                'name' => trim((string) ($_POST['period'][$k]['name'] ?? $name)) !== '' ? trim((string) ($_POST['period'][$k]['name'] ?? $name)) : $name,
                'exam_start_date' => trim((string) ($_POST['period'][$k]['exam_start_date'] ?? '')),
                'exam_end_date' => trim((string) ($_POST['period'][$k]['exam_end_date'] ?? '')),
                'assessment_due_date' => trim((string) ($_POST['period'][$k]['assessment_due_date'] ?? '')),
                'payment_cutoff_date' => trim((string) ($_POST['period'][$k]['payment_cutoff_date'] ?? '')),
                'permit_validity_start_date' => trim((string) ($_POST['period'][$k]['permit_validity_start_date'] ?? '')),
                'permit_validity_end_date' => trim((string) ($_POST['period'][$k]['permit_validity_end_date'] ?? '')),
                'status' => trim((string) ($_POST['period'][$k]['status'] ?? 'draft')),
            ];
            $feeRowsByPeriod[$name] = setupNormalizeFeeRowsForPeriod($_POST, $k, $programs);
        }
    }

    if (preg_match('/^add_fee_(.+)$/', $action, $m)) {
        $target = $m[1];
        foreach ($periodNames as $name) {
            if (periodKey($name) === $target) {
                $feeRowsByPeriod[$name][] = ['fee_id' => 0, 'program_id' => 0, 'year_level' => '', 'section' => '', 'name' => 'Examination Fee', 'amount' => '', 'is_active' => '1'];
                break;
            }
        }
        $action = 'edit';
        $errors = [];
    }
    if (preg_match('/^remove_fee_(.+)_(\d+)$/', $action, $m)) {
        $target = $m[1];
        $idx = (int) $m[2];
        foreach ($periodNames as $name) {
            if (periodKey($name) === $target && isset($feeRowsByPeriod[$name][$idx]) && count($feeRowsByPeriod[$name]) > 1) {
                array_splice($feeRowsByPeriod[$name], $idx, 1);
                $feeRowsByPeriod[$name] = array_values($feeRowsByPeriod[$name]);
                break;
            }
        }
        $action = 'edit';
        $errors = [];
    }
    if ($action === 'copy_fees_all') {
        $source = $feeRowsByPeriod[$periodNames[0]] ?? [];
        // copy values but reset fee_id so copied rows become new rows for other periods (no cross-period ID misuse)
        $copied = [];
        foreach ($source as $r) { $r2 = $r; $r2['fee_id'] = 0; $copied[] = $r2; }
        foreach ($periodNames as $name) {
            $feeRowsByPeriod[$name] = array_values($copied);
        }
        $action = 'edit';
        $errors = [];
    }

    $validatedPeriods = [];
    $allValidatedFees = [];
    $periodDateRanges = [];
    $semStart = $semesterValues['semester_start_date'];
    $semEnd = $semesterValues['semester_end_date'];

    foreach ($periodNames as $name) {
        $k = periodKey($name);
        $row = $periodRows[$name];
        $input = [
            'name' => $name, // canonical slot name for validation/lookup
            'school_year' => $semesterValues['school_year'],
            'semester' => $semesterValues['semester'],
            'assessment_due_date' => $row['assessment_due_date'],
            'payment_cutoff_date' => $row['payment_cutoff_date'],
            'exam_start_date' => $row['exam_start_date'],
            'exam_end_date' => $row['exam_end_date'],
            'permit_validity_start_date' => $row['permit_validity_start_date'],
            'permit_validity_end_date' => $row['permit_validity_end_date'],
            'status' => $row['status'] !== '' ? $row['status'] : 'draft',
        ];
        $pv = validateExamPeriodData($input, $pdo, null);
        $perErrors = $pv['errors'];
        unset($perErrors['name'], $perErrors['school_year'], $perErrors['semester']);

        if (empty($errors['semester_start_date']) && empty($errors['semester_end_date']) && isValidDate($semStart) && isValidDate($semEnd)) {
            if ($pv['values']['exam_start_date'] !== '' && isValidDate($pv['values']['exam_start_date']) && ($pv['values']['exam_start_date'] < $semStart || $pv['values']['exam_start_date'] > $semEnd)) {
                $perErrors['exam_start_date'] = $name . ' start date must be within the semester dates (' . $semStart . ' to ' . $semEnd . ').';
            }
            if ($pv['values']['exam_end_date'] !== '' && isValidDate($pv['values']['exam_end_date']) && ($pv['values']['exam_end_date'] < $semStart || $pv['values']['exam_end_date'] > $semEnd)) {
                $perErrors['exam_end_date'] = $name . ' end date must be within the semester dates (' . $semStart . ' to ' . $semEnd . ').';
            }
        }

        $s = $pv['values']['exam_start_date'];
        $e = $pv['values']['exam_end_date'];
        if ($s !== '' && $e !== '' && isValidDate($s) && isValidDate($e) && $e >= $s) {
            foreach ($periodDateRanges as $otherName => $range) {
                if ($s <= $range['end'] && $e >= $range['start']) {
                    if ($s <= $range['end']) {
                        $perErrors['exam_start_date'] = $name . ' must start after ' . $otherName . ' ends.';
                    } else {
                        $perErrors['exam_start_date'] = $name . ' dates overlap with ' . $otherName . '. Adjust exam dates so periods do not overlap.';
                    }
                    break;
                }
            }
            $periodDateRanges[$name] = ['start' => $s, 'end' => $e];
        }

        foreach ($perErrors as $fk => $msg) {
            $errors['period_' . $k . '_' . $fk] = $msg;
        }
        $validatedPeriods[$name] = ['values' => $pv['values'], 'errors' => $perErrors];

        $validatedFees = [];
        $seenScopes = [];
        foreach ($feeRowsByPeriod[$name] as $i => $row) {
            $fv = setupFeeRowValidation($row, $pdo);
            $rowErrors = $fv['errors'];
            $scopeKey = ((int) $fv['values']['program_id']) . '|' . ((int) ($fv['values']['year_level'] ?? 0)) . '|' . strtolower(trim((string) ($fv['values']['section'] ?? '')));
            if (($fv['values']['program_id'] ?? 0) > 0) {
                if (isset($seenScopes[$scopeKey])) {
                    $rowErrors['program_id'] = 'Duplicate fee schedule entry for the same program/year/section in this period.';
                }
                $seenScopes[$scopeKey] = true;
            }
            $validatedFees[] = ['values' => $fv['values'], 'errors' => $rowErrors];
            foreach ($rowErrors as $fk => $msg) {
                $errors['fee_' . $k . '_' . $i . '_' . $fk] = $name . ' fee row ' . ($i + 1) . ': ' . $msg;
            }
        }
        $allValidatedFees[$name] = $validatedFees;
    }

    if ($action === 'review' && $errors === []) {
        $reviewMode = true;
    } elseif ($action === 'save') {
        if ($errors !== []) {
            $generalError = 'Please correct the highlighted errors before saving.';
        } else {
            try {
                $pdo->beginTransaction();
                if (!semesterCalendarTableExists($pdo)) {
                    throw new RuntimeException('Semester calendar table is missing. Apply database/migrations/2026_12_09_phase1_semester_calendars.sql first (backup the real DB before applying outside a disposable test).');
                }
                $savedPeriods = [];
                foreach ($periodNames as $canonicalName) {
                    $pv = $validatedPeriods[$canonicalName]['values'];
                    // Find existing by alias to avoid duplicate "Prelim" vs "Preliminary Examination" records.
                    $existing = findExamPeriodByAliases($pdo, $semesterValues['school_year'], $semesterValues['semester'], $canonicalName);
                    $existingId = $existing ? (int) $existing['id'] : 0;
                    $storedName = $existing ? (string) $existing['name'] : $canonicalName; // preserve existing naming

                    if ($existingId > 0) {
                        $upd = $pdo->prepare('UPDATE examination_periods SET name = :name, exam_start_date = :exam_start_date, exam_end_date = :exam_end_date, permit_validity_start_date = :permit_validity_start_date, permit_validity_end_date = :permit_validity_end_date, status = :status WHERE id = :id');
                        $upd->execute([
                            'name' => $storedName,
                            'exam_start_date' => $pv['exam_start_date'],
                            'exam_end_date' => $pv['exam_end_date'],
                            'permit_validity_start_date' => $pv['permit_validity_start_date'] === '' ? null : $pv['permit_validity_start_date'],
                            'permit_validity_end_date' => $pv['permit_validity_end_date'] === '' ? null : $pv['permit_validity_end_date'],
                            'status' => $pv['status'],
                            'id' => $existingId,
                        ]);
                        $periodId = $existingId;
                        writeAuditLog($pdo, $actorId, 'exam_period_updated', 'examination_period', $periodId, null, examPeriodAuditValues($pv + ['name' => $storedName, 'school_year' => $semesterValues['school_year'], 'semester' => $semesterValues['semester']]));
                    } else {
                        $ins = $pdo->prepare('INSERT INTO examination_periods (name, school_year, semester, exam_start_date, exam_end_date, permit_validity_start_date, permit_validity_end_date, status) VALUES (:name, :school_year, :semester, :exam_start_date, :exam_end_date, :permit_validity_start_date, :permit_validity_end_date, :status)');
                        $ins->execute([
                            'name' => $canonicalName,
                            'school_year' => $semesterValues['school_year'],
                            'semester' => $semesterValues['semester'],
                            'exam_start_date' => $pv['exam_start_date'],
                            'exam_end_date' => $pv['exam_end_date'],
                            'permit_validity_start_date' => $pv['permit_validity_start_date'] === '' ? null : $pv['permit_validity_start_date'],
                            'permit_validity_end_date' => $pv['permit_validity_end_date'] === '' ? null : $pv['permit_validity_end_date'],
                            'status' => $pv['status'],
                        ]);
                        $periodId = (int) $pdo->lastInsertId();
                        writeAuditLog($pdo, $actorId, 'exam_period_created', 'examination_period', $periodId, null, examPeriodAuditValues($pv + ['name' => $canonicalName, 'school_year' => $semesterValues['school_year'], 'semester' => $semesterValues['semester']]));
                    }

                    $insertFee = $pdo->prepare('INSERT INTO fee_schedules (examination_period_id, program_id, year_level, section, name, amount, is_active) VALUES (:examination_period_id, :program_id, :year_level, :section, :name, :amount, :is_active)');
                    $updateFee = $pdo->prepare('UPDATE fee_schedules SET program_id = :program_id, year_level = :year_level, section = :section, name = :name, amount = :amount, is_active = :is_active WHERE id = :id AND examination_period_id = :ep');
                    $createdFees = 0;
                    $updatedFees = 0;
                    $skippedFees = 0;
                    $protectedFeeWarnings = [];
                    foreach ($allValidatedFees[$canonicalName] as $fv) {
                        $v = $fv['values'];
                        $feeId = (int) ($v['fee_id'] ?? 0);
                        $params = [
                            'program_id' => (int) $v['program_id'],
                            'year_level' => $v['year_level'] !== null ? (int) $v['year_level'] : null,
                            'section' => $v['section'] !== null && $v['section'] !== '' ? $v['section'] : null,
                            'name' => (string) $v['name'],
                            'amount' => number_format((float) $v['amount'], 2, '.', ''),
                            'is_active' => (int) $v['is_active'],
                        ];

                        $applyFeeUpdate = function (int $existingFeeId) use ($pdo, $updateFee, $actorId, $params, $v, $periodId, $canonicalName, &$updatedFees, &$protectedFeeWarnings): void {
                            $lockStmt = $pdo->prepare('SELECT * FROM fee_schedules WHERE id = :id AND examination_period_id = :ep LIMIT 1 FOR UPDATE');
                            $lockStmt->execute(['id' => $existingFeeId, 'ep' => $periodId]);
                            $existingFee = $lockStmt->fetch();
                            if ($existingFee === false) {
                                return;
                            }

                            $assessStmt = $pdo->prepare('SELECT COUNT(*) FROM assessments WHERE fee_schedule_id = :id');
                            $assessStmt->execute(['id' => $existingFeeId]);
                            $assessmentCount = (int) $assessStmt->fetchColumn();

                            $existingAmount = number_format((float) ($existingFee['amount'] ?? 0), 2, '.', '');
                            $existingProgramId = (int) ($existingFee['program_id'] ?? 0);
                            $existingYear = $existingFee['year_level'] !== null ? (int) $existingFee['year_level'] : null;
                            $newYear = $params['year_level'] !== null ? (int) $params['year_level'] : null;
                            $existingSection = $existingFee['section'] !== null ? (string) $existingFee['section'] : '';
                            $newSection = $params['section'] !== null ? (string) $params['section'] : '';
                            $existingName = (string) ($existingFee['name'] ?? '');
                            $existingActive = (int) ($existingFee['is_active'] ?? 0);

                            $protectedChanged = (
                                $existingAmount !== (string) $params['amount']
                                || $existingProgramId !== (int) $params['program_id']
                                || $existingYear !== $newYear
                                || $existingSection !== $newSection
                            );
                            $activeChanged = $existingActive !== (int) $params['is_active'];

                            if ($assessmentCount > 0 && $protectedChanged) {
                                $protectedFeeWarnings[] = $canonicalName . ' / Fee #' . $existingFeeId . ' (' . $existingName . '): protected amount/scope fields were not changed because assessments already exist. Existing assessments were preserved.';
                                // Preserve protected fields and existing name; allow safe activation change only.
                                if ($activeChanged) {
                                    $safeParams = $params;
                                    $safeParams['amount'] = $existingAmount;
                                    $safeParams['program_id'] = $existingProgramId;
                                    $safeParams['year_level'] = $existingYear;
                                    $safeParams['section'] = $existingSection !== '' ? $existingSection : null;
                                    $safeParams['name'] = $existingName;
                                    $conflict = $pdo->prepare("SELECT id FROM fee_schedules WHERE examination_period_id = :ep AND id <> :id AND program_id = :pid AND year_level_key = COALESCE(:yl, 0) AND section_key = COALESCE(:sec, '') LIMIT 1");
                                    $conflict->execute(['ep' => $periodId, 'id' => $existingFeeId, 'pid' => $safeParams['program_id'], 'yl' => $safeParams['year_level'], 'sec' => $safeParams['section']]);
                                    if ($conflict->fetchColumn() === false) {
                                        $updateFee->execute($safeParams + ['id' => $existingFeeId, 'ep' => $periodId]);
                                        $updatedFees++;
                                        writeAuditLog($pdo, $actorId, 'fee_schedule_updated', 'fee_schedule', $existingFeeId, null, feeScheduleAuditValues($safeParams + ['examination_period_id' => $periodId, 'amount' => $safeParams['amount']]));
                                    }
                                }
                                return;
                            }

                            $conflict = $pdo->prepare("SELECT id FROM fee_schedules WHERE examination_period_id = :ep AND id <> :id AND program_id = :pid AND year_level_key = COALESCE(:yl, 0) AND section_key = COALESCE(:sec, '') LIMIT 1");
                            $conflict->execute(['ep' => $periodId, 'id' => $existingFeeId, 'pid' => $params['program_id'], 'yl' => $params['year_level'], 'sec' => $params['section']]);
                            if ($conflict->fetchColumn() !== false) {
                                throw new RuntimeException('Cannot save ' . $canonicalName . ' fee schedule: duplicate program/year/section scope conflicts with an existing fee schedule.');
                            }

                            $updateFee->execute($params + ['id' => $existingFeeId, 'ep' => $periodId]);
                            $updatedFees++;
                            writeAuditLog($pdo, $actorId, 'fee_schedule_updated', 'fee_schedule', $existingFeeId, null, feeScheduleAuditValues($v + ['examination_period_id' => $periodId, 'amount' => $params['amount']]));
                        };

                        if ($feeId > 0) {
                            // Existing row: update it (allows real edits; no duplicate creation).
                            $existsOwned = $pdo->prepare('SELECT id FROM fee_schedules WHERE id = :id AND examination_period_id = :ep LIMIT 1');
                            $existsOwned->execute(['id' => $feeId, 'ep' => $periodId]);
                            if ($existsOwned->fetchColumn() !== false) {
                                $applyFeeUpdate($feeId);
                                continue;
                            }
                            // If ID not owned by this period (e.g. copied row), fall through to create-new path.
                        }

                        // New row: skip if same scope already exists for this period (prevents duplicates).
                        $existsFee = $pdo->prepare("SELECT id FROM fee_schedules WHERE examination_period_id = :ep AND program_id = :pid AND year_level_key = COALESCE(:yl, 0) AND section_key = COALESCE(:sec, '') LIMIT 1");
                        $existsFee->execute(['ep' => $periodId, 'pid' => $params['program_id'], 'yl' => $params['year_level'], 'sec' => $params['section']]);
                        $existingFeeId = $existsFee->fetchColumn();
                        if ($existingFeeId !== false) {
                            // Existing scope found (e.g. from prior setup) - update it so admin edits are not silently ignored.
                            $existingFeeId = (int) $existingFeeId;
                            $applyFeeUpdate($existingFeeId);
                            $skippedFees++; // counted as "matched existing scope" for report clarity
                            continue;
                        }

                        $insertFee->execute($params + ['examination_period_id' => $periodId]);
                        $feeIdNew = (int) $pdo->lastInsertId();
                        $createdFees++;
                        writeAuditLog($pdo, $actorId, 'fee_schedule_created', 'fee_schedule', $feeIdNew, null, feeScheduleAuditValues($v + ['examination_period_id' => $periodId, 'amount' => $params['amount']]));
                    }

                    $savedPeriods[$canonicalName] = ['id' => $periodId, 'created_fees' => $createdFees, 'updated_fees' => $updatedFees, 'skipped_fees' => $skippedFees, 'stored_name' => $storedName, 'protected_warnings' => $protectedFeeWarnings];
                }

                upsertSemesterCalendar($pdo, $semesterValues['school_year'], $semesterValues['semester'], $semesterValues['semester_start_date'], $semesterValues['semester_end_date']);
                $pdo->commit();
                $reviewMode = true;
                $generalError = null;
                $warningCount = 0;
                foreach ($savedPeriods as $sp) {
                    $warningCount += count($sp['protected_warnings'] ?? []);
                }
                $successMsg = 'Semester setup saved. Examination periods and fee schedules were created/updated (existing records preserved).';
                if ($warningCount > 0) {
                    $successMsg .= ' ' . $warningCount . ' protected fee schedule row(s) with existing assessments were not overwritten (amount/scope preserved). See warnings below.';
                }
                setAdminFlash('success', $successMsg);
            } catch (PDOException $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Semester exam period setup save failed: ' . $exception->getMessage());
                $generalError = 'Could not save the semester setup. No partial changes were committed. ' . ($exception->getCode() === '23000' ? 'A duplicate/conflicting record exists.' : 'Please review the values and try again.');
            } catch (Throwable $exception) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Semester exam period setup save failed: ' . $exception->getMessage());
                $generalError = $exception->getMessage() !== '' ? $exception->getMessage() : 'Could not save the semester setup. No partial changes were committed.';
            }
        }
    } else {
        if ($errors !== [] && $action !== 'edit' && $action !== 'load') {
            $generalError = 'Please correct the highlighted errors before reviewing.';
        }
    }
}

$pageTitle = 'Exam Period Setup';
$activeAdminNav = 'setup';
adminLayoutStart($pageTitle, $activeAdminNav, 'Configure one semester (First/Second), its 4 exam periods (Prelim/Midterm/Prefinal/Final), and fee schedules. Existing records are preserved.');
?>
<?php if ($generalError !== null): ?>
    <div class="alert alert-danger"><?= e($generalError) ?></div>
<?php endif; ?>

<div class="alert alert-info d-flex flex-column flex-md-row justify-content-between align-items-md-start gap-2">
    <div>
        <strong>Guided setup (one semester at a time):</strong> 1) Select school year + semester and click <strong>Load Existing Setup</strong> to review/edit saved values. 2) Set semester dates and Prelim/Midterm/Prefinal/Final exam dates. 3) Configure fee schedules per period (copy Prelim fees to all if same). 4) Review, then save. Existing records are preserved.
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('exam-sessions.php')) ?>">Exam Sessions</a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= e(adminUrl('fee-schedules.php')) ?>">Fee Schedules</a>
    </div>
</div>

<form method="post" action="<?= e(adminUrl('examination-period-setup.php')) ?>" novalidate>
    <?= adminCsrfField() ?>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white d-flex justify-content-between align-items-center gap-2">
            <h2 class="h5 mb-0">Section 1 - School Year &amp; Semester</h2>
            <button class="btn btn-outline-secondary btn-sm" type="submit" name="action" value="load">Load Existing Setup</button>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-3">
                    <label class="form-label" for="school_year">School Year</label>
                    <?php $syOptions = schoolYearOptions($pdo); $currentSy = (string) $semesterValues['school_year']; if ($currentSy !== '' && !in_array($currentSy, $syOptions, true)) { array_unshift($syOptions, $currentSy); } ?>
                    <select class="<?= e(adminFieldClass($errors, 'school_year', 'form-select')) ?>" id="school_year" name="school_year" required>
                        <option value="">Select school year</option>
                        <?php foreach ($syOptions as $sy): ?><option value="<?= e($sy) ?>" <?= $currentSy === $sy ? 'selected' : '' ?>><?= e($sy) ?></option><?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'school_year') ?>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="semester">Semester</label>
                    <select class="<?= e(adminFieldClass($errors, 'semester', 'form-select')) ?>" id="semester" name="semester">
                        <?php foreach (guidedSemesterValues() as $sem): ?><option value="<?= e($sem) ?>" <?= $semesterValues['semester'] === $sem ? 'selected' : '' ?>><?= e(semesterLabel($sem)) ?></option><?php endforeach; ?>
                    </select>
                    <?= adminFieldError($errors, 'semester') ?>
                    <div class="form-text">First/Second guided setup. Summer remains supported in legacy period forms.</div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="semester_start_date">Semester Start Date</label>
                    <input class="<?= e(adminFieldClass($errors, 'semester_start_date')) ?>" id="semester_start_date" name="semester_start_date" type="date" required value="<?= e($semesterValues['semester_start_date']) ?>">
                    <?= adminFieldError($errors, 'semester_start_date') ?>
                    <div class="invalid-feedback js-date-warning" id="warn_semester_start_date"></div>
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="semester_end_date">Semester End Date</label>
                    <input class="<?= e(adminFieldClass($errors, 'semester_end_date')) ?>" id="semester_end_date" name="semester_end_date" type="date" required value="<?= e($semesterValues['semester_end_date']) ?>">
                    <?= adminFieldError($errors, 'semester_end_date') ?>
                    <div class="invalid-feedback js-date-warning" id="warn_semester_end_date"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white"><h2 class="h5 mb-0">Section 2 - Examination Periods (Prelim / Midterm / Prefinal / Final)</h2></div>
        <div class="card-body">
            <p class="small text-muted">Set actual exam dates for each period. Dates must fall within the semester dates above. Existing period records are matched by alias (e.g. "Prelim") to avoid duplicates. QR scanning starts/ends are optional; leave them blank to accept scans from each permit's issue date through its expiry date.</p>
            <?php foreach ($periodNames as $name): $k = periodKey($name); $p = $periodRows[$name]; ?>
                <div class="border rounded p-3 mb-3">
                    <h3 class="h6 mb-2"><?= e($name) ?><?php if (!empty($p['name']) && $p['name'] !== $name): ?><span class="badge text-bg-light border ms-2">Existing name: <?= e($p['name']) ?></span><?php endif; ?></h3>
                    <input type="hidden" name="period[<?= e($k) ?>][name]" value="<?= e($p['name']) ?>">
                    <div class="row g-2">
                        <div class="col-md-4">
                            <label class="form-label" for="period_<?= e($k) ?>_exam_start_date">Exam Start</label>
                            <input class="form-control<?= isset($errors['period_' . $k . '_exam_start_date']) ? ' is-invalid' : '' ?>" id="period_<?= e($k) ?>_exam_start_date" type="date" name="period[<?= e($k) ?>][exam_start_date]" value="<?= e($p['exam_start_date']) ?>" required data-period-key="<?= e($k) ?>" data-period-name="<?= e($name) ?>" data-date-role="start">
                            <?= adminFieldError($errors, 'period_' . $k . '_exam_start_date') ?>
                            <div class="invalid-feedback js-date-warning" id="warn_period_<?= e($k) ?>_exam_start_date"></div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="period_<?= e($k) ?>_exam_end_date">Exam End</label>
                            <input class="form-control<?= isset($errors['period_' . $k . '_exam_end_date']) ? ' is-invalid' : '' ?>" id="period_<?= e($k) ?>_exam_end_date" type="date" name="period[<?= e($k) ?>][exam_end_date]" value="<?= e($p['exam_end_date']) ?>" required data-period-key="<?= e($k) ?>" data-period-name="<?= e($name) ?>" data-date-role="end">
                            <?= adminFieldError($errors, 'period_' . $k . '_exam_end_date') ?>
                            <div class="invalid-feedback js-date-warning" id="warn_period_<?= e($k) ?>_exam_end_date"></div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Status</label>
                            <select class="form-select" name="period[<?= e($k) ?>][status]">
                                <?php $statusOptions = ['open', 'closed', 'completed']; if ((string)$p['status'] === 'draft') { $statusOptions = array_merge(['draft'], $statusOptions); } ?>
                                <?php foreach ($statusOptions as $st): ?><option value="<?= e($st) ?>" <?= $p['status'] === $st ? 'selected' : '' ?>><?= e(examPeriodStatusLabel($st)) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="row g-2 mt-1">
                        <div class="col-md-4">
                            <label class="form-label" for="period_<?= e($k) ?>_permit_validity_start_date">QR Scanning Starts <span class="text-muted fw-normal">(optional)</span></label>
                            <input class="form-control<?= isset($errors['period_' . $k . '_permit_validity_start_date']) ? ' is-invalid' : '' ?>" id="period_<?= e($k) ?>_permit_validity_start_date" type="date" name="period[<?= e($k) ?>][permit_validity_start_date]" value="<?= e($p['permit_validity_start_date']) ?>">
                            <?= adminFieldError($errors, 'period_' . $k . '_permit_validity_start_date') ?>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label" for="period_<?= e($k) ?>_permit_validity_end_date">QR Scanning Ends <span class="text-muted fw-normal">(optional)</span></label>
                            <input class="form-control<?= isset($errors['period_' . $k . '_permit_validity_end_date']) ? ' is-invalid' : '' ?>" id="period_<?= e($k) ?>_permit_validity_end_date" type="date" name="period[<?= e($k) ?>][permit_validity_end_date]" value="<?= e($p['permit_validity_end_date']) ?>">
                            <?= adminFieldError($errors, 'period_' . $k . '_permit_validity_end_date') ?>
                        </div>
                        <div class="col-md-4 d-flex align-items-end">
                            <p class="form-text mb-2">Leave both blank to use each permit's issue and expiry dates. Set both to restrict scanning to a specific window.</p>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white d-flex justify-content-between align-items-center gap-2">
            <div>
                <h2 class="h5 mb-0">Section 3 - Fee Schedules (per examination period)</h2>
                <p class="small text-muted mb-0">All active programs are pre-filled automatically; enter the amount for each. Use Add Fee Row only for year- or section-specific fees. Existing rows are loaded for editing (amount/scope/status changes are saved to that row). Copy Prelim resets IDs so copied rows become new rows for other periods.</p>
            </div>
            <button class="btn btn-outline-secondary btn-sm" type="submit" name="action" value="copy_fees_all">Copy Prelim Fees to All Periods</button>
        </div>
        <div class="card-body">
            <?php foreach ($periodNames as $name): $k = periodKey($name); $rows = $feeRowsByPeriod[$name]; ?>
                <div class="border rounded p-3 mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h3 class="h6 mb-0"><?= e($name) ?> Fees</h3>
                        <button class="btn btn-sm btn-outline-primary" type="button" onclick="addFeeRow('<?= e($k) ?>')">+ Add Fee Row</button>
                    </div>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr><th>Program</th><th style="width:120px">Year</th><th style="width:130px">Section</th><th style="width:150px">Fee Name</th><th style="width:140px">Amount (PHP)</th><th style="width:110px">Active</th><th style="width:70px"></th></tr></thead>
                            <tbody id="fee-tbody-<?= e($k) ?>">
                                <?php foreach ($rows as $i => $row): $pfx = 'fee_' . $k . '_' . $i . '_'; ?>
                                    <tr>
                                        <td>
                                            <input type="hidden" name="fees[<?= e($k) ?>][fee_id][]" value="<?= e((string) ((int) ($row['fee_id'] ?? 0))) ?>">
                                            <select class="form-select form-select-sm<?= isset($errors[$pfx . 'program_id']) ? ' is-invalid' : '' ?>" name="fees[<?= e($k) ?>][program_id][]">
                                                <option value="0">Select program</option>
                                                <?php foreach ($programs as $program): ?><option value="<?= e((string) $program['id']) ?>" <?= (int) $row['program_id'] === (int) $program['id'] ? 'selected' : '' ?>><?= e((string) $program['code']) ?> - <?= e((string) $program['name']) ?></option><?php endforeach; ?>
                                            </select>
                                            <?= adminFieldError($errors, $pfx . 'program_id') ?>
                                        </td>
                                        <td>
                                            <select class="form-select form-select-sm<?= isset($errors[$pfx . 'year_level']) ? ' is-invalid' : '' ?>" name="fees[<?= e($k) ?>][year_level][]">
                                                <option value="">All</option>
                                                <?php foreach (yearLevelOptions() as $year): ?><option value="<?= e((string) $year) ?>" <?= (string) $row['year_level'] === (string) $year ? 'selected' : '' ?>>Y<?= e((string) $year) ?></option><?php endforeach; ?>
                                            </select>
                                            <?= adminFieldError($errors, $pfx . 'year_level') ?>
                                        </td>
                                        <td>
                                            <input class="form-control form-control-sm<?= isset($errors[$pfx . 'section']) ? ' is-invalid' : '' ?>" name="fees[<?= e($k) ?>][section][]" value="<?= e((string) $row['section']) ?>" placeholder="All">
                                            <?= adminFieldError($errors, $pfx . 'section') ?>
                                        </td>
                                        <td>
                                            <input class="form-control form-control-sm<?= isset($errors[$pfx . 'name']) ? ' is-invalid' : '' ?>" name="fees[<?= e($k) ?>][name][]" value="<?= e((string) $row['name']) ?>">
                                            <?= adminFieldError($errors, $pfx . 'name') ?>
                                        </td>
                                        <td>
                                            <input class="form-control form-control-sm<?= isset($errors[$pfx . 'amount']) ? ' is-invalid' : '' ?>" name="fees[<?= e($k) ?>][amount][]" type="number" min="0" step="0.01" value="<?= e((string) $row['amount']) ?>" placeholder="0.00">
                                            <?= adminFieldError($errors, $pfx . 'amount') ?>
                                        </td>
                                        <td>
                                            <select class="form-select form-select-sm" name="fees[<?= e($k) ?>][is_active][]">
                                                <option value="1" <?= (string) $row['is_active'] === '1' ? 'selected' : '' ?>>Active</option>
                                                <option value="0" <?= (string) $row['is_active'] === '0' ? 'selected' : '' ?>>Inactive</option>
                                            </select>
                                        </td>
                                        <td class="text-end"><button class="btn btn-sm btn-outline-danger" type="button" onclick="removeFeeRow(this)" <?= count($rows) <= 1 ? 'disabled' : '' ?>>Remove</button></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($reviewMode): ?>
        <div class="card shadow-sm mb-4 border-success">
            <div class="card-header bg-success-subtle"><h2 class="h5 mb-0">Section 4 - Review / Saved Result</h2></div>
            <div class="card-body">
                <?php
                    $protectedWarnings = [];
                    foreach ($savedPeriods as $name => $sp) {
                        foreach (($sp['protected_warnings'] ?? []) as $w) {
                            $protectedWarnings[] = $w;
                        }
                    }
                ?>
                <?php if ($protectedWarnings !== []): ?>
                    <div class="alert alert-warning">
                        <strong>Protected fee schedules were not overwritten.</strong>
                        <ul class="mb-0 mt-2">
                            <?php foreach ($protectedWarnings as $w): ?>
                                <li><?= e((string) $w) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                <?php endif; ?>
                <p class="mb-2"><strong>School Year / Semester:</strong> <?= e($semesterValues['school_year']) ?> / <?= e(semesterLabel($semesterValues['semester'])) ?> (<?= e($semesterValues['semester_start_date']) ?> to <?= e($semesterValues['semester_end_date']) ?>)</p>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered mb-0">
                        <thead><tr><th>Exam Period</th><th>Exam Dates</th><th>Status</th><th>Fee Rows</th><th>Assessment Generation</th></tr></thead>
                        <tbody>
                            <?php foreach ($periodNames as $name): $k = periodKey($name); $p = $periodRows[$name]; $saved = $savedPeriods[$name] ?? null; ?>
                                <tr>
                                    <td><?= e($name) ?><?php if (!empty($p['name']) && $p['name'] !== $name): ?><div class="small text-muted">Existing DB name: <?= e($p['name']) ?></div><?php endif; ?></td>
                                    <td><?= e($p['exam_start_date']) ?> to <?= e($p['exam_end_date']) ?></td>
                                    <td><?= e(examPeriodStatusLabel($p['status'])) ?></td>
                                    <td><?= e((string) count($allValidatedFees[$name] ?? [])) ?> configured<?= $saved ? ' (created ' . $saved['created_fees'] . ', updated ' . ($saved['updated_fees'] ?? 0) . ')' : '' ?></td>
                                    <td><?php if ($saved && !empty($saved['id'])): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(adminUrl('assessments.php?period_id=' . (int) $saved['id'])) ?>">Generate Assessments</a><?php else: ?><span class="text-muted small">Save first</span><?php endif; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="alert alert-warning mt-3 mb-0 small">Saving creates missing exam periods/fee schedules and updates existing period dates/status for this school year + semester. Existing fee rows are updated by ID (or by matching scope) so edits are not silently ignored. Existing assessments/payments are not deleted.</div>
            </div>
        </div>
    <?php endif; ?>

    <div class="d-flex flex-wrap gap-2">
        <button class="btn btn-outline-primary" type="submit" name="action" value="review">Review Setup</button>
        <?php if ($reviewMode): ?><button class="btn btn-success" type="submit" name="action" value="save">Save Semester Setup</button><?php endif; ?>
        <a class="btn btn-outline-secondary" href="<?= e(adminUrl('examination-periods.php')) ?>">Cancel</a>
    </div>
</form>
<script>
function addFeeRow(periodKey) {
    var tbody = document.getElementById('fee-tbody-' + periodKey);
    if (!tbody) return;
    var rows = tbody.querySelectorAll('tr');
    if (!rows.length) return;
    var last = rows[rows.length - 1];
    var clone = last.cloneNode(true);

    clone.querySelectorAll('input').forEach(function(el) {
        if (el.type === 'hidden' && el.name.indexOf('[fee_id]') !== -1) {
            el.value = '0';
        } else if (el.type === 'number' || el.type === 'text') {
            if (el.name.indexOf('[name]') !== -1) {
                el.value = 'Examination Fee';
            } else {
                el.value = '';
            }
        }
    });
    clone.querySelectorAll('select').forEach(function(el) {
        if (el.name.indexOf('[is_active]') !== -1) {
            el.value = '1';
        } else if (el.name.indexOf('[program_id]') !== -1) {
            el.value = '0';
        } else {
            el.value = '';
        }
    });
    clone.querySelectorAll('.invalid-feedback').forEach(function(el) { el.remove(); });
    clone.querySelectorAll('.is-invalid').forEach(function(el) { el.classList.remove('is-invalid'); });

    var removeBtn = clone.querySelector('button');
    if (removeBtn) {
        removeBtn.disabled = false;
        removeBtn.type = 'button';
        removeBtn.setAttribute('onclick', 'removeFeeRow(this)');
        removeBtn.textContent = 'Remove';
    }

    tbody.appendChild(clone);
    updateRemoveButtons(periodKey);
}
function removeFeeRow(btn) {
    var row = btn.closest('tr');
    var tbody = row ? row.parentElement : null;
    if (!tbody) return;
    var rows = tbody.querySelectorAll('tr');
    if (rows.length <= 1) return;
    row.remove();
    // derive period key from tbody id
    var id = tbody.id || '';
    var key = id.replace('fee-tbody-', '');
    if (key) updateRemoveButtons(key);
}
function updateRemoveButtons(periodKey) {
    var tbody = document.getElementById('fee-tbody-' + periodKey);
    if (!tbody) return;
    var rows = tbody.querySelectorAll('tr');
    rows.forEach(function(row) {
        var btn = row.querySelector('button');
        if (btn) btn.disabled = rows.length <= 1;
    });
}

(function initExamDateValidation() {
    var periodStartInputs = Array.prototype.slice.call(document.querySelectorAll('input[data-period-key][data-date-role="start"]'));
    var periodOrder = periodStartInputs.map(function (i) { return i.getAttribute('data-period-key'); });
    var periodNames = {};
    periodStartInputs.forEach(function (i) { periodNames[i.getAttribute('data-period-key')] = i.getAttribute('data-period-name') || i.getAttribute('data-period-key'); });

    function getInput(key, role) {
        return document.querySelector('input[data-period-key="' + key + '"][data-date-role="' + role + '"]');
    }
    function getWarningEl(input) {
        if (!input) return null;
        var id = input.id;
        if (!id) return null;
        return document.getElementById('warn_' + id);
    }
    function showWarning(input, message) {
        if (!input) return;
        input.classList.add('is-invalid');
        input.setCustomValidity(message || 'Invalid date.');
        var warn = getWarningEl(input);
        if (warn) {
            warn.textContent = message || '';
            warn.style.display = 'block';
        }
    }
    function clearWarning(input) {
        if (!input) return;
        input.classList.remove('is-invalid');
        input.setCustomValidity('');
        var warn = getWarningEl(input);
        if (warn) {
            warn.textContent = '';
            warn.style.display = '';
        }
    }
    function parseDate(value) {
        if (!value || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return null;
        var d = new Date(value + 'T00:00:00');
        if (isNaN(d.getTime())) return null;
        return value;
    }
    function addDays(dateStr, days) {
        var d = new Date(dateStr + 'T00:00:00');
        d.setDate(d.getDate() + days);
        var m = String(d.getMonth() + 1).padStart(2, '0');
        var day = String(d.getDate()).padStart(2, '0');
        return d.getFullYear() + '-' + m + '-' + day;
    }
    function compare(a, b) { // YYYY-MM-DD lexical works
        if (a === b) return 0;
        return a < b ? -1 : 1;
    }
    function periodName(key) { return periodNames[key] || key; }
    function prevKey(key) {
        var idx = periodOrder.indexOf(key);
        return idx > 0 ? periodOrder[idx - 1] : null;
    }
    function nextKey(key) {
        var idx = periodOrder.indexOf(key);
        return (idx >= 0 && idx < periodOrder.length - 1) ? periodOrder[idx + 1] : null;
    }

    function syncEndMin(startInput, endInput) {
        if (!endInput) return;
        var startVal = startInput ? parseDate(startInput.value) : null;
        if (startVal) {
            endInput.min = startVal;
        } else {
            endInput.removeAttribute('min');
        }
    }

    function validateOwnPeriod(key, changedRole) {
        var startInput = getInput(key, 'start');
        var endInput = getInput(key, 'end');
        var startVal = startInput ? parseDate(startInput.value) : null;
        var endVal = endInput ? parseDate(endInput.value) : null;
        var name = periodName(key);

        syncEndMin(startInput, endInput);

        // If start changed and existing end is now invalid, keep end value but warn (no silent change).
        if (changedRole === 'start' && startVal && endVal && compare(endVal, startVal) < 0) {
            showWarning(endInput, 'End date cannot be earlier than the start date.');
            // start itself may be fine unless cross-period conflict found later
            clearWarning(startInput);
            return { ok: false, cleared: null };
        }

        // If end changed and is before start, prevent acceptance (clear end).
        if (changedRole === 'end' && startVal && endVal && compare(endVal, startVal) < 0) {
            showWarning(endInput, 'End date cannot be earlier than the start date.');
            endInput.value = '';
            syncEndMin(startInput, endInput);
            return { ok: false, cleared: 'end' };
        }

        // If end changed but no start yet, just clear warning on end.
        if (changedRole === 'end' && !startVal && endVal) {
            clearWarning(endInput);
            return { ok: true, cleared: null };
        }

        // Clear own warnings when valid.
        if (startVal && endVal && compare(endVal, startVal) >= 0) {
            clearWarning(startInput);
            clearWarning(endInput);
        } else {
            // Only clear the role that was changed or if no conflict
            if (changedRole === 'start') clearWarning(startInput);
            if (changedRole === 'end') clearWarning(endInput);
        }

        return { ok: true, cleared: null };
    }

    function validateCrossPeriod(changedKey, changedRole) {
        // Validate in chronological order. If the changed field causes a conflict, prevent acceptance by clearing it.
        var changedInput = getInput(changedKey, changedRole);
        var changedVal = changedInput ? parseDate(changedInput.value) : null;

        // Clear cross-period warnings first (will be re-added if still invalid).
        periodOrder.forEach(function (key) {
            ['start', 'end'].forEach(function (role) {
                var input = getInput(key, role);
                if (!input) return;
                // don't clear if it's the end-kept-invalid case (start changed made end invalid)
                // we'll revalidate below.
            });
        });

        // Revalidate all boundaries in order.
        for (var i = 1; i < periodOrder.length; i++) {
            var prev = periodOrder[i - 1];
            var curr = periodOrder[i];
            var prevEnd = parseDate(getInput(prev, 'end').value);
            var currStart = parseDate(getInput(curr, 'start').value);
            var currEnd = parseDate(getInput(curr, 'end').value);
            var currStartInput = getInput(curr, 'start');
            var currEndInput = getInput(curr, 'end');
            var prevEndInput = getInput(prev, 'end');

            // Constraint: curr.start must be after prev.end
            if (prevEnd && currStart && compare(currStart, prevEnd) <= 0) {
                var msg = periodName(curr) + ' must start after ' + periodName(prev) + ' ends.';
                // The changed field gets blocked if it's the one causing it.
                if (changedKey === curr && changedRole === 'start') {
                    showWarning(currStartInput, msg);
                    currStartInput.value = '';
                    currStart = null;
                } else if (changedKey === prev && changedRole === 'end') {
                    showWarning(prevEndInput, msg);
                    // previous end was changed and now conflicts with next start: block acceptance of changed prev end
                    prevEndInput.value = '';
                    prevEnd = null;
                } else {
                    // Conflict caused by another field; mark the changed field's counterpart? show on changed field.
                    if (changedKey === curr) {
                        showWarning(currStartInput, msg);
                    } else if (changedKey === prev) {
                        showWarning(prevEndInput, msg);
                    } else {
                        showWarning(currStartInput, msg);
                    }
                }
            } else {
                // clear only if no own-period error remains
                if (currStartInput && currStartInput.validationMessage === '' || (currStartInput && !currStartInput.classList.contains('is-invalid'))) {
                    // keep as-is; own validation handles
                }
                // Clear cross-period warning on start if it was a cross-period message (safe to clear and revalidate own)
                if (currStartInput && currStartInput.dataset.crossError === '1') {
                    currStartInput.dataset.crossError = '';
                }
            }
        }

        // Second pass: set/clear cross-period messages cleanly.
        // We'll do a full clean validation pass.
    }

    function clearAllWarnings() {
        periodOrder.forEach(function (key) {
            ['start', 'end'].forEach(function (role) {
                clearWarning(getInput(key, role));
            });
        });
    }

    function validateAll(changedKey, changedRole) {
        var changedInput = changedKey ? getInput(changedKey, changedRole) : null;
        var changedOldValue = null; // not tracked; we use clearing for changed field only

        // If the changed field has a new value, clear any previous rejection marker.
        if (changedInput && changedInput.value !== '') {
            delete changedInput.dataset.rejectedMsg;
        }

        // First: validate own periods and enforce end>=start.
        periodOrder.forEach(function (key) {
            syncEndMin(getInput(key, 'start'), getInput(key, 'end'));
        });

        // Own-period and cross-period validation handled in the full pass below.

        // Full validation pass for all periods (without clearing user-just-changed-invalid end case incorrectly).
        var messages = {};
        periodOrder.forEach(function (key) {
            messages[key] = { start: '', end: '' };
        });

        // Own period checks
        periodOrder.forEach(function (key) {
            var startInput = getInput(key, 'start');
            var endInput = getInput(key, 'end');
            var s = parseDate(startInput.value);
            var e = parseDate(endInput.value);
            syncEndMin(startInput, endInput);

            if (s && e && compare(e, s) < 0) {
                // end before start
                messages[key].end = 'End date cannot be earlier than the start date.';
            }
        });

        // Cross-period checks in order
        for (var i = 1; i < periodOrder.length; i++) {
            var prev = periodOrder[i - 1];
            var curr = periodOrder[i];
            var prevStart = parseDate(getInput(prev, 'start').value);
            var prevEnd = parseDate(getInput(prev, 'end').value);
            var currStart = parseDate(getInput(curr, 'start').value);
            var currEnd = parseDate(getInput(curr, 'end').value);

            if (prevEnd && currStart && compare(currStart, prevEnd) <= 0) {
                // conflict
                var msg = periodName(curr) + ' must start after ' + periodName(prev) + ' ends.';
                // Decide where to show/prevent acceptance.
                if (changedKey === curr && changedRole === 'start') {
                    messages[curr].start = msg;
                } else if (changedKey === prev && changedRole === 'end') {
                    messages[prev].end = msg;
                } else if (changedKey === prev && changedRole === 'start') {
                    // prev start changed; prev end/curr start conflict is secondary - show on curr start if it exists, else prev end
                    messages[curr].start = msg;
                } else if (changedKey === curr && changedRole === 'end') {
                    // curr end changed but start conflicts; show on curr start
                    messages[curr].start = messages[curr].start || msg;
                } else {
                    messages[curr].start = messages[curr].start || msg;
                }
            }

            // Also check full overlap (covers cases like prev range engulfing curr due to edits)
            if (prevStart && prevEnd && currStart && currEnd && compare(prevEnd, prevStart) >= 0 && compare(currEnd, currStart) >= 0) {
                if (compare(currStart, prevEnd) <= 0 || compare(prevStart, currEnd) <= 0 && compare(currStart, prevStart) <= 0) {
                    var msg2 = 'This date overlaps with ' + periodName(prev) + '.';
                    if (changedKey === curr && (changedRole === 'start' || changedRole === 'end')) {
                        messages[curr][changedRole] = messages[curr][changedRole] || msg2;
                    } else if (changedKey === prev && (changedRole === 'start' || changedRole === 'end')) {
                        messages[prev][changedRole] = messages[prev][changedRole] || ('This date overlaps with ' + periodName(curr) + '.');
                    } else {
                        messages[curr].start = messages[curr].start || msg2;
                    }
                }
            }
        }

        // Apply messages. For the changed field, prevent acceptance if invalid.
        periodOrder.forEach(function (key) {
            ['start', 'end'].forEach(function (role) {
                var input = getInput(key, role);
                if (!input) return;
                var msg = messages[key][role];
                if (msg) {
                    var isChangedField = (changedKey === key && changedRole === role);
                    var isEndInvalidatedByStart = (changedKey === key && changedRole === 'start' && role === 'end' && msg === 'End date cannot be earlier than the start date.');
                    var isCrossPeriodOnChanged = isChangedField && msg !== 'End date cannot be earlier than the start date.';

                    if (isEndInvalidatedByStart) {
                        // Keep existing end value, show warning, require correction.
                        showWarning(input, msg);
                        return;
                    }

                    if (isChangedField) {
                        // Prevent invalid selection from being accepted.
                        input.dataset.rejectedMsg = msg;
                        showWarning(input, msg);
                        input.value = '';
                        // keep min synced
                        if (role === 'end') syncEndMin(getInput(key, 'start'), input);
                        return;
                    }

                    // Not the changed field - show warning but do not clear.
                    showWarning(input, msg);
                } else {
                    // No error for this field; keep rejection warning only for the just-rejected empty changed field.
                    var keepRejected = (changedKey === key && changedRole === role && !input.value && input.dataset.rejectedMsg);
                    if (keepRejected) {
                        showWarning(input, input.dataset.rejectedMsg);
                    } else {
                        delete input.dataset.rejectedMsg;
                        clearWarning(input);
                    }
                }
            });
        });

        // If a changed field was rejected/cleared, keep its warning visible.
        if (changedKey && changedRole) {
            var changedNow = getInput(changedKey, changedRole);
            if (changedNow && changedNow.value === '' && messages[changedKey][changedRole]) {
                showWarning(changedNow, messages[changedKey][changedRole]);
            }
        }
    }

    // Attach listeners
    periodOrder.forEach(function (key) {
        ['start', 'end'].forEach(function (role) {
            var input = getInput(key, role);
            if (!input) return;
            input.addEventListener('change', function () {
                validateAll(key, role);
            });
            input.addEventListener('input', function () {
                // Some browsers fire input for date changes; validate on change is enough but this helps.
            });
        });
    });

    // Initial sync/validation for existing values.
    periodOrder.forEach(function (key) {
        syncEndMin(getInput(key, 'start'), getInput(key, 'end'));
    });
    validateAll(null, null);

    // Semester start/end validation (prevent reversed dates).
    function getSemesterInput(role) {
        return document.getElementById(role === 'start' ? 'semester_start_date' : 'semester_end_date');
    }
    function getSemesterWarn(role) {
        return document.getElementById(role === 'start' ? 'warn_semester_start_date' : 'warn_semester_end_date');
    }
    function showSemWarning(role, msg) {
        var input = getSemesterInput(role);
        var warn = getSemesterWarn(role);
        if (!input || !warn) return;
        input.classList.add('is-invalid');
        warn.textContent = msg;
        warn.style.display = 'block';
    }
    function clearSemWarning(role) {
        var input = getSemesterInput(role);
        var warn = getSemesterWarn(role);
        if (!input || !warn) return;
        if (warn.textContent) { warn.textContent = ''; warn.style.display = ''; }
        if (input.classList.contains('is-invalid')) input.classList.remove('is-invalid');
    }
    function validateSemesterDates(changedRole) {
        var startInput = getSemesterInput('start');
        var endInput = getSemesterInput('end');
        if (!startInput || !endInput) return;
        var s = parseDate(startInput.value);
        var eDate = parseDate(endInput.value);

        if (startInput.value) endInput.min = startInput.value; else endInput.removeAttribute('min');

        if (endInput.value !== '') delete endInput.dataset.rejectedMsg;
        clearSemWarning('start');
        clearSemWarning('end');

        if (s && eDate && compare(eDate, s) < 0) {
            var msg = 'Semester end date must be on or after the semester start date.';
            if (changedRole === 'start') {
                // keep end value, warn on end (same pattern as period start-change)
                showSemWarning('end', msg);
            } else if (changedRole === 'end') {
                // reject invalid end selection
                endInput.dataset.rejectedMsg = msg;
                showSemWarning('end', msg);
                endInput.value = '';
            } else {
                showSemWarning('end', msg);
            }
        } else if (changedRole === 'end' && !endInput.value && endInput.dataset.rejectedMsg) {
            showSemWarning('end', endInput.dataset.rejectedMsg);
        } else {
            delete endInput.dataset.rejectedMsg;
        }
    }

    ['start', 'end'].forEach(function (role) {
        var input = getSemesterInput(role);
        if (!input) return;
        input.addEventListener('change', function () { validateSemesterDates(role); });
    });
    validateSemesterDates(null);

    // Prevent form submission when date validation has blocking errors.
    var form = document.querySelector('form.admin-page-body form, form');
    // The page's main form is the first form? Actually there are multiple forms (logout is in layout; main is the setup form).
    var setupForm = document.querySelector('form[method="post"] input[name="period[prelim][name]"]');
    var mainForm = setupForm ? setupForm.closest('form') : null;
    if (mainForm) {
        mainForm.addEventListener('submit', function (e) {
            validateAll(null, null);
            validateSemesterDates(null);
            var hasInvalid = false;
            periodOrder.forEach(function (key) {
                ['start', 'end'].forEach(function (role) {
                    var input = getInput(key, role);
                    if (input && (input.classList.contains('is-invalid') || !input.checkValidity())) {
                        // only block if our warning is shown
                        var warn = getWarningEl(input);
                        if (warn && warn.textContent) hasInvalid = true;
                    }
                });
            });
            ['start','end'].forEach(function (role) {
                var input = getSemesterInput(role);
                var warn = getSemesterWarn(role);
                if (input && warn && warn.textContent) hasInvalid = true;
            });
            if (hasInvalid) {
                e.preventDefault();
                var first = mainForm.querySelector('input.is-invalid[data-period-key], #semester_start_date.is-invalid, #semester_end_date.is-invalid');
                if (first) { first.focus(); }
            }
        });
    }
})();
</script>
<?php adminLayoutEnd(); ?>
