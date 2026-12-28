<?php
// security.php — Funciones centralizadas de sesión, autenticación, CSRF y escape HTML

function lidam_is_https(): bool {
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        return true;
    }
    return false;
}

function lidam_start_session(): void {
    if (session_status() === PHP_SESSION_NONE) {
        ini_set('session.use_strict_mode', '1');
        ini_set('session.cookie_httponly', '1');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => lidam_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function lidam_is_admin(): bool {
    return isset($_SESSION['admin_logged']) && $_SESSION['admin_logged'] === true;
}

function lidam_is_superadmin(): bool {
    return lidam_is_admin() && isset($_SESSION['admin_rol']) && $_SESSION['admin_rol'] === 'admin';
}

function lidam_require_admin(bool $require_superadmin = false): void {
    lidam_start_session();
    if (!lidam_is_admin() || ($require_superadmin && !lidam_is_superadmin())) {
        header('Location: index.php');
        exit();
    }
}

function lidam_csrf_token(): string {
    lidam_start_session();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function lidam_csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="' . e(lidam_csrf_token()) . '">';
}

function lidam_verify_csrf(string $redirect_url = 'index.php'): void {
    lidam_start_session();
    $token = isset($_POST['csrf_token']) ? (string)$_POST['csrf_token'] : '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $_SESSION['mensaje'] = 'Sesión de formulario expirada o inválida. Intente nuevamente.';
        $_SESSION['tipo_alerta'] = 'danger';
        header('Location: ' . $redirect_url);
        exit();
    }
}

function e($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
