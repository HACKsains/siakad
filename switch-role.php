<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
requireAuth();

$role = trim((string)($_GET['role'] ?? $_POST['role'] ?? ''));
if ($role !== '' && hasRole($role)) {
    setActiveRole($role);
    header('Location: ' . getRoleDashboardUrl($role));
    exit;
}
header('Location: ' . BASE_URL . '/gateway?force=1');
exit;
