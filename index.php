<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . '/gateway');
} elseif (isset($_GET['sso_login']) && defined('ILMUNA_SSO_ENABLED') && ILMUNA_SSO_ENABLED) {
    header('Location: ' . BASE_URL . '/login?sso_login=1');
} else {
    header('Location: ' . BASE_URL . '/login');
}
exit;
