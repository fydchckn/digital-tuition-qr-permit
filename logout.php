<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/auth.php';

logoutUser();

redirect('login.php?logged_out=1');
