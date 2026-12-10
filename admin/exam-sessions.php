<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

$pdo = getDatabaseConnection();
$actor = currentUser();
$actorId = (int) ($actor['id'] ?? 0);

$periods = examinationPeriodOptions($pdo);
$selectedPeriodId = (int) ($_GET['period_id'] ?? $_POST['period_id'] ?? 0);
if ($selectedPeriodId <= 0 && $periods !== []) {
    $selectedPeriodId = (int) $periods[0]['id'];
}

$errors = [];
$form = ['session_name' => '', 'exam_date' => '', 'start_time' => '', 'end_time' => '', 'is_active' => '1'];

if (isAdminPost()) {
    $action = adminInput($_POST, 'action');
    $isAjax = ((string) ($_POST['ajax'] ?? '') === '1');
    requireAdminCsrf('exam-sessions.php');

    if ($action === 'create') {
        $selectedPeriodId = (int) ($_POST['period_id'] ?? 0);
        $form['session_name'] = trim((string) ($_POST['session_name'] ?? ''));
        $form['exam_date'] = trim((string) ($_POST['exam_date'] ?? ''));
        $form['start_time'] = trim((string) ($_POST['start_time'] ?? ''));
        $form['end_time'] = trim((string) ($_POST['end_time'] ?? ''));
        $form['is_active'] = ((string) ($_POST['is_active'] ?? '1') === '1') ? '1' : '0';

        if ($selectedPeriodId <= 0) { $errors['period_id'] = 'Select an examination period.'; }
        if ($form['session_name'] === '') { $errors['session_name'] = 'Session name is required.'; }
        elseif (strlen($form['session_name']) > 150) { $errors['session_name'] = 'Session name must be 150 characters or fewer.'; }
        if ($form['exam_date'] !== '' && !isValidDate($form['exam_date'])) { $errors['exam_date'] = 'Enter a valid exam date (YYYY-MM-DD).'; }
        foreach (['start_time' => $form['start_time'], 'end_time' => $form['end_time']] as $k => $v) {
            if ($v !== '' && !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $v)) { $errors[$k] = 'Enter a valid time (HH:MM).'; }
        }
        if ($form['start_time'] !== '' && $form['end_time'] !== '' && empty($errors['start_time']) && empty($errors['end_time']) && $form['end_time'] < $form['start_time']) {
            $errors['end_time'] = 'End time must be the same as or after start time.';
        }

        if (empty($errors['period_id'])) {
            $chk = $pdo->prepare('SELECT id FROM examination_periods WHERE id = :id LIMIT 1');
            $chk->execute(['id' => $selectedPeriodId]);
            if ($chk->fetchColumn() === false) { $errors['period_id'] = 'Selected examination period does not exist.'; }
        }

        // Prevent accidental duplicate sessions (same period + same name/date/time). No DB unique constraint added.
        if ($errors === []) {
            $dupStmt = $pdo->prepare(
                'SELECT id FROM exam_sessions
                 WHERE examination_period_id = :pid
                   AND LOWER(TRIM(session_name)) = LOWER(TRIM(:name))
                   AND ((exam_date IS NULL AND :edate1 IS NULL) OR exam_date = :edate2)
                   AND ((start_time IS NULL AND :stime1 IS NULL) OR start_time = :stime2)
                   AND ((end_time IS NULL AND :etime1 IS NULL) OR end_time = :etime2)
                 LIMIT 1'
            );
            $dupStmt->execute([
                'pid' => $selectedPeriodId,
                'name' => $form['session_name'],
                'edate1' => $form['exam_date'] !== '' ? $form['exam_date'] : null,
                'edate2' => $form['exam_date'] !== '' ? $form['exam_date'] : null,
                'stime1' => $form['start_time'] !== '' ? $form['start_time'] : null,
                'stime2' => $form['start_time'] !== '' ? $form['start_time'] : null,
                'etime1' => $form['end_time'] !== '' ? $form['end_time'] : null,
                'etime2' => $form['end_time'] !== '' ? $form['end_time'] : null,
            ]);
            if ($dupStmt->fetchColumn() !== false) {
                $errors['session_name'] = 'A matching exam session already exists for this examination period (same name/date/time). Use a different name or schedule.';
            }
        }

        if ($errors === []) {
            try {
                $stmt = $pdo->prepare('INSERT INTO exam_sessions (examination_period_id, session_name, exam_date, start_time, end_time, is_active) VALUES (:pid, :name, :edate, :stime, :etime, :active)');
                $stmt->execute([
                    'pid' => $selectedPeriodId,
                    'name' => $form['session_name'],
                    'edate' => $form['exam_date'] !== '' ? $form['exam_date'] : null,
                    'stime' => $form['start_time'] !== '' ? $form['start_time'] : null,
                    'etime' => $form['end_time'] !== '' ? $form['end_time'] : null,
                    'active' => (int) $form['is_active'],
                ]);
                $newId = (int) $pdo->lastInsertId();
                writeAuditLog($pdo, $actorId, 'exam_session_created', 'exam_session', $newId, null, [
                    'examination_period_id' => $selectedPeriodId,
                    'session_name' => $form['session_name'],
                    'exam_date' => $form['exam_date'] !== '' ? $form['exam_date'] : null,
                    'start_time' => $form['start_time'] !== '' ? $form['start_time'] : null,
                    'end_time' => $form['end_time'] !== '' ? $form['end_time'] : null,
                    'is_active' => (int) $form['is_active'],
                ]);
                if ($isAjax) {
                    header('Content-Type: application/json; charset=UTF-8');
                    echo json_encode(['ok' => true, 'message' => 'Exam session saved.', 'id' => $newId]);
                    exit;
                }
                setAdminFlash('success', 'Exam session added.');
                redirectAdmin('exam-sessions.php?period_id=' . $selectedPeriodId);
            } catch (Throwable $e) {
                error_log('Exam session create failed: ' . $e->getMessage());
                $errors['general'] = 'Could not save the exam session. Please try again.';
            }
        }

        if ($isAjax) {
            header('Content-Type: application/json; charset=UTF-8');
            http_response_code(400);
            $msg = $errors['general'] ?? ($errors['session_name'] ?? ($errors['period_id'] ?? ($errors['exam_date'] ?? ($errors['end_time'] ?? 'Please fix the highlighted errors before saving.'))));
            echo json_encode(['ok' => false, 'message' => $msg, 'errors' => $errors]);
            exit;
        }
    } elseif ($action === 'toggle') {
        $sessionId = (int) ($_POST['session_id'] ?? 0);
        $selectedPeriodId = (int) ($_POST['period_id'] ?? 0);
        if ($sessionId > 0) {
            try {
                $pdo->beginTransaction();
                $stmt = $pdo->prepare('SELECT * FROM exam_sessions WHERE id = :id LIMIT 1 FOR UPDATE');
                $stmt->execute(['id' => $sessionId]);
                $row = $stmt->fetch();
                if ($row === false) {
                    $pdo->rollBack();
                    setAdminFlash('danger', 'Exam session not found.');
                    redirectAdmin('exam-sessions.php?period_id=' . $selectedPeriodId);
                }
                $newActive = ((int) $row['is_active'] === 1) ? 0 : 1;
                $upd = $pdo->prepare('UPDATE exam_sessions SET is_active = :a WHERE id = :id');
                $upd->execute(['a' => $newActive, 'id' => $sessionId]);
                writeAuditLog($pdo, $actorId, 'exam_session_status_changed', 'exam_session', $sessionId, ['is_active' => (int) $row['is_active']], ['is_active' => $newActive]);
                $pdo->commit();
                setAdminFlash('success', $newActive === 1 ? 'Exam session activated.' : 'Exam session deactivated.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('Exam session toggle failed: ' . $e->getMessage());
                setAdminFlash('danger', 'Could not update exam session status.');
            }
        }
        redirectAdmin('exam-sessions.php?period_id=' . $selectedPeriodId);
    } else {
        setAdminFlash('danger', 'Unknown exam session action.');
        redirectAdmin('exam-sessions.php?period_id=' . $selectedPeriodId);
    }
}

$selectedPeriod = null;
foreach ($periods as $p) {
    if ((int) $p['id'] === $selectedPeriodId) {
        $selectedPeriod = $p;
        break;
    }
}

$sessions = $selectedPeriodId > 0 ? examSessionsForPeriod($pdo, $selectedPeriodId, false) : [];
$sessionSortAllowed = ['session' => 'session_name', 'date' => 'exam_date', 'status' => 'is_active'];
$sessionSortState = adminSortState($sessionSortAllowed, 'date', 'asc');
$sessionSort = $sessionSortState['sort'];
$sessionDir = $sessionSortState['dir'];
if (!empty($sessions)) {
    usort($sessions, static function (array $a, array $b) use ($sessionSort, $sessionDir): int {
        $cmp = 0;
        if ($sessionSort === 'session') {
            $cmp = strcasecmp((string) ($a['session_name'] ?? ''), (string) ($b['session_name'] ?? ''));
        } elseif ($sessionSort === 'status') {
            // Active(1) first asc, Inactive(0) second
            $av = ((int) ($a['is_active'] ?? 0) === 1) ? 1 : 2;
            $bv = ((int) ($b['is_active'] ?? 0) === 1) ? 1 : 2;
            $cmp = $av <=> $bv;
        } else { // date
            $ad = (string) ($a['exam_date'] ?? '');
            $bd = (string) ($b['exam_date'] ?? '');
            if ($ad === $bd) $cmp = 0;
            elseif ($ad === '') $cmp = 1;
            elseif ($bd === '') $cmp = -1;
            else $cmp = strcmp($ad, $bd);
        }
        if ($cmp === 0) {
            $cmp = strcmp((string) ($a['start_time'] ?? ''), (string) ($b['start_time'] ?? ''));
        }
        if ($cmp === 0) $cmp = ((int) ($a['id'] ?? 0)) <=> ((int) ($b['id'] ?? 0));
        return $sessionDir === 'desc' ? -$cmp : $cmp;
    });
}
$sessionSortParams = ['period_id' => $selectedPeriodId];

$pageTitle = 'Exam Sessions';
$activeAdminNav = 'exam_sessions';
adminLayoutStart($pageTitle, $activeAdminNav, 'Manage individual subject/exam sessions per examination period. The same QR permit can be scanned once per session.');
?>
<?php if (!empty($errors['general'])): ?><div class="alert alert-danger"><?= e($errors['general']) ?></div><?php endif; ?>

<div class="card shadow-sm mb-4">
    <div class="card-header bg-white"><h2 class="h6 mb-0">Select Examination Period</h2></div>
    <div class="card-body">
        <form method="get" action="<?= e(adminUrl('exam-sessions.php')) ?>" class="row g-2 align-items-end">
            <div class="col-md-8">
                <label class="form-label" for="period_id">Examination Period</label>
                <select class="form-select" id="period_id" name="period_id" onchange="this.form.submit()">
                    <option value="0">Select period</option>
                    <?php foreach ($periods as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" <?= $selectedPeriodId === (int) $p['id'] ? 'selected' : '' ?>><?= e((string) $p['name'] . ' - ' . (string) $p['school_year'] . ' / ' . semesterLabel((string) $p['semester']) . ' [' . strtoupper((string) $p['status']) . ']') ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-4"><button class="btn btn-outline-primary" type="submit">Load Sessions</button></div>
        </form>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card shadow-sm">
            <div class="card-header bg-white"><h2 class="h6 mb-0">Add Exam Session</h2></div>
            <div class="card-body">
                <form method="post" action="<?= e(adminUrl('exam-sessions.php')) ?>" novalidate id="examSessionCreateForm" data-autosave="1">
                    <?= adminCsrfField() ?>
                    <input type="hidden" name="action" value="create">
                    <input type="hidden" name="period_id" value="<?= (int) $selectedPeriodId ?>">
                    <div class="mb-3">
                        <label class="form-label" for="session_name">Session / Subject Name</label>
                        <input class="form-control<?= isset($errors['session_name']) ? ' is-invalid' : '' ?>" id="session_name" name="session_name" value="<?= e($form['session_name']) ?>" maxlength="150" required placeholder="e.g. Mathematics">
                        <?= adminFieldError($errors, 'session_name') ?>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="exam_date">Exam Date (optional)</label>
                        <input class="form-control<?= isset($errors['exam_date']) ? ' is-invalid' : '' ?>" id="exam_date" name="exam_date" type="date" value="<?= e($form['exam_date']) ?>">
                        <?= adminFieldError($errors, 'exam_date') ?>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-6">
                            <label class="form-label" for="start_time">Start Time (optional)</label>
                            <input class="form-control<?= isset($errors['start_time']) ? ' is-invalid' : '' ?>" id="start_time" name="start_time" type="time" value="<?= e($form['start_time']) ?>">
                            <?= adminFieldError($errors, 'start_time') ?>
                        </div>
                        <div class="col-6">
                            <label class="form-label" for="end_time">End Time (optional)</label>
                            <input class="form-control<?= isset($errors['end_time']) ? ' is-invalid' : '' ?>" id="end_time" name="end_time" type="time" value="<?= e($form['end_time']) ?>">
                            <?= adminFieldError($errors, 'end_time') ?>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="is_active">Status</label>
                        <select class="form-select" id="is_active" name="is_active">
                            <option value="1" <?= $form['is_active'] === '1' ? 'selected' : '' ?>>Active</option>
                            <option value="0" <?= $form['is_active'] === '0' ? 'selected' : '' ?>>Inactive</option>
                        </select>
                    </div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <button class="btn btn-primary" type="submit" <?= $selectedPeriodId <= 0 ? 'disabled' : '' ?>>Add Session</button>
                        <span id="examSessionSaveStatus" class="small text-muted" aria-live="polite"></span>
                    </div>
                    <?php if ($selectedPeriodId <= 0): ?><div class="form-text text-danger">Select an examination period first.</div><?php endif; ?>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        <div class="card shadow-sm">
            <div class="card-header bg-white d-flex justify-content-between align-items-center">
                <h2 class="h6 mb-0">Sessions for Selected Period</h2>
                <span class="badge text-bg-light border"><?= count($sessions) ?> session(s)</span>
            </div>
            <div class="card-body p-0">
                <?php if ($selectedPeriodId <= 0): ?>
                    <div class="p-3 text-muted">Select an examination period to view sessions.</div>
                <?php elseif (empty($sessions)): ?>
                    <div class="p-3 text-muted">No exam sessions configured yet for this period.</div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr>
                                <th><?= adminSortTh('Session', 'session', $sessionSort, $sessionDir, $sessionSortParams) ?></th>
                                <th><?= adminSortTh('Date', 'date', $sessionSort, $sessionDir, $sessionSortParams) ?></th>
                                <th>Time</th>
                                <th><?= adminSortTh('Status', 'status', $sessionSort, $sessionDir, $sessionSortParams) ?></th>
                                <th class="text-end">Action</th>
                            </tr></thead>
                            <tbody>
                                <?php foreach ($sessions as $s): ?>
                                    <tr>
                                        <td><?= e((string) $s['session_name']) ?></td>
                                        <td><?= e((string) ($s['exam_date'] ?? '-')) ?></td>
                                        <td><?= e(($s['start_time'] || $s['end_time']) ? (substr((string) $s['start_time'], 0, 5) . ' - ' . substr((string) $s['end_time'], 0, 5)) : '-') ?></td>
                                        <td><?= ((int) $s['is_active'] === 1) ? '<span class="badge text-bg-success">Active</span>' : '<span class="badge text-bg-secondary">Inactive</span>' ?></td>
                                        <td class="text-end">
                                            <form method="post" action="<?= e(adminUrl('exam-sessions.php')) ?>" class="d-inline">
                                                <?= adminCsrfField() ?>
                                                <input type="hidden" name="action" value="toggle">
                                                <input type="hidden" name="session_id" value="<?= (int) $s['id'] ?>">
                                                <input type="hidden" name="period_id" value="<?= (int) $selectedPeriodId ?>">
                                                <button class="btn btn-sm btn-outline-<?= ((int) $s['is_active'] === 1) ? 'warning' : 'success' ?>" type="submit"><?= ((int) $s['is_active'] === 1) ? 'Deactivate' : 'Activate' ?></button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="alert alert-info mt-3 mb-0 small">
            Scanning rule: the same QR permit can be scanned once per exam session. Duplicate scans for the same session are rejected; different sessions are allowed.
        </div>
    </div>
</div>
<script>
(function () {
    var form = document.getElementById('examSessionCreateForm');
    var statusEl = document.getElementById('examSessionSaveStatus');
    if (!form || !statusEl) return;

    var dirty = false;
    var saving = false;
    var saved = false;

    function setStatus(text, cls) {
        statusEl.className = 'small ' + (cls || 'text-muted');
        statusEl.textContent = text;
    }
    function hasPendingChanges() {
        if (saving || saved) return false;
        var name = form.querySelector('[name="session_name"]');
        var date = form.querySelector('[name="exam_date"]');
        var st = form.querySelector('[name="start_time"]');
        var et = form.querySelector('[name="end_time"]');
        var active = form.querySelector('[name="is_active"]');
        var hasName = name && name.value.trim() !== '';
        var hasOther = (date && date.value) || (st && st.value) || (et && et.value) || (active && active.value !== '1');
        return !!(dirty && (hasName || hasOther));
    }
    function markDirty() { if (!saved) { dirty = true; setStatus('Unsaved changes', 'text-warning'); } }
    form.querySelectorAll('input,select,textarea').forEach(function (el) {
        el.addEventListener('change', markDirty);
        el.addEventListener('input', markDirty);
    });

    async function autoSave() {
        if (!hasPendingChanges()) return { ok: true, skipped: true };
        if (saving) return { ok: false, message: 'Save already in progress.' };
        saving = true;
        setStatus('Saving...', 'text-secondary');
        try {
            var fd = new FormData(form);
            fd.set('ajax', '1');
            var res = await fetch(form.action, {
                method: 'POST',
                body: fd,
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            });
            var data = null;
            try { data = await res.json(); } catch (e) { data = null; }
            if (res.ok && data && data.ok) {
                saved = true;
                dirty = false;
                setStatus('Saved. Redirecting...', 'text-success');
                return { ok: true, data: data };
            }
            var msg = (data && data.message) ? data.message : 'Save failed. Please fix errors and save manually.';
            setStatus('Save failed: ' + msg, 'text-danger');
            return { ok: false, message: msg };
        } catch (e) {
            setStatus('Save failed: network/error. Please save manually.', 'text-danger');
            return { ok: false, message: 'Network error' };
        } finally {
            saving = false;
        }
    }

    // Auto-save before navigating away via links/buttons that cause navigation.
    document.addEventListener('click', function (ev) {
        var link = ev.target.closest('a[href]');
        if (!link) return;
        if (link.target && link.target !== '_self') return;
        if (link.hasAttribute('download')) return;
        var href = link.getAttribute('href') || '';
        if (href === '' || href.charAt(0) === '#') return;
        if (!hasPendingChanges()) return;
        ev.preventDefault();
        autoSave().then(function (result) {
            if (result.ok) {
                window.location.href = link.href;
            }
            // if failed, stay on page and show message
        });
    }, true);

    // Also intercept the period selector GET form submit (navigates away/reloads)
    var periodForm = document.querySelector('form[method="get"][action*="exam-sessions.php"]');
    if (periodForm) {
        periodForm.addEventListener('submit', function (ev) {
            if (!hasPendingChanges()) return;
            ev.preventDefault();
            autoSave().then(function (result) { if (result.ok) periodForm.submit(); });
        });
    }

    window.addEventListener('beforeunload', function (e) {
        if (!hasPendingChanges()) return;
        e.preventDefault();
        e.returnValue = '';
    });

    // Normal submit should mark as not-dirty
    form.addEventListener('submit', function () { dirty = false; saved = true; setStatus('Saving...', 'text-secondary'); });
})();
</script>
<?php adminLayoutEnd(); ?>
