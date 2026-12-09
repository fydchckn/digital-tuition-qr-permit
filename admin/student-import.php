<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');

require_once __DIR__ . '/includes/layout.php';

setAdminFlash('info', 'CSV import has been disabled. Please add students individually using the Student Record form.');
redirectAdmin('students.php');