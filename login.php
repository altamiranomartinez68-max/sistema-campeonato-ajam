<?php
// login.php — Acceso administrativo con CSRF, regeneración de sesión y límite de intentos
require_once 'security.php';
lidam_start_session();

if (lidam_is_admin()) {
    header('Location: index.php');
    exit();
}

require_once 'conexion.php';

$error = '';
if (isset($_SESSION['mensaje'])) {
    $error = (string)$_SESSION['mensaje'];
    unset($_SESSION['mensaje'], $_SESSION['tipo_alerta']);
}
$ahora = time();
$intentos = $_SESSION['login_attempts'] ?? 0;
$bloqueo_hasta = $_SESSION['login_lock_until'] ?? 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    lidam_verify_csrf('login.php');

    if ($ahora < $bloqueo_hasta) {
        $restantes = $bloqueo_hasta - $ahora;
        $error = "Demasiados intentos fallidos. Espere {$restantes} segundos antes de reintentar.";
    } else {
        $username = trim((string)($_POST['username'] ?? ''));
        $password = (string)($_POST['password'] ?? '');

        if ($username === '' || $password === '') {
            $error = 'Complete usuario y contraseña.';
        } else {
            $stmt = $pdo->prepare("SELECT id, username, password, rol FROM usuarios WHERE username = :username LIMIT 1");
            $stmt->execute(['username' => $username]);
            $usuario = $stmt->fetch();

            if ($usuario && password_verify($password, $usuario['password'])) {
                session_regenerate_id(true);
                unset($_SESSION['login_attempts'], $_SESSION['login_lock_until']);
                $_SESSION['admin_logged'] = true;
                $_SESSION['admin_id']     = (int)$usuario['id'];
                $_SESSION['admin_user']   = $usuario['username'];
                $_SESSION['admin_rol']    = $usuario['rol'];
                $_SESSION['csrf_token']   = bin2hex(random_bytes(32));
                header('Location: index.php');
                exit();
            } else {
                $intentos++;
                $_SESSION['login_attempts'] = $intentos;
                if ($intentos >= 5) {
                    $_SESSION['login_lock_until'] = $ahora + 60;
                    $_SESSION['login_attempts']   = 0;
                    $error = 'Demasiados intentos fallidos. Acceso bloqueado durante 60 segundos.';
                } else {
                    $error = 'Credenciales incorrectas. Inténtelo de nuevo.';
                }
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Acceso Administrativo</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700&display=swap" rel="stylesheet">
    <style>
        body { background-color: #121212; color: #fff; font-family: 'Montserrat', sans-serif; }
        .login-card { background-color: #1e1e1e; border: 1px solid #2d2d2d; border-radius: 12px; max-width: 400px; margin: 100px auto; padding: 2rem; box-shadow: 0 8px 24px rgba(0,0,0,0.5); }
        .btn-gold { background: linear-gradient(135deg, #c5a059 0%, #9e7f43 100%); color: #000; font-weight: 700; border: none; }
        .btn-gold:hover { background: #9e7f43; color: #000; }
        .form-control { background-color: #0f0f0f; border: 1px solid #3d3d3d; color: #fff; }
        .form-control:focus { background-color: #0f0f0f; color: #fff; border-color: #c5a059; box-shadow: 0 0 8px rgba(197, 160, 89, 0.4); }
        .form-label { color: #cbd5e1 !important; }
    </style>
</head>
<body>
<div class="container">
    <div class="login-card text-center">
        <img src="logo.png" alt="Logo L.I.D.A.M." style="max-height: 80px;" class="mb-3">
        <h4 class="mb-4" style="color: #c5a059; font-weight: 700;">PANEL DE ACCESO</h4>

        <?php if ($error !== ''): ?>
            <div class="alert alert-danger py-2 small"><?= e($error) ?></div>
        <?php endif; ?>

        <form action="login.php" method="POST">
            <?= lidam_csrf_field() ?>
            <div class="mb-3 text-start">
                <label class="form-label small">Usuario</label>
                <input type="text" name="username" class="form-control" required autocomplete="username">
            </div>
            <div class="mb-4 text-start">
                <label class="form-label small">Contraseña</label>
                <input type="password" name="password" class="form-control" required autocomplete="current-password">
            </div>
            <button type="submit" class="btn btn-gold w-100 py-2 mb-2">Ingresar</button>
            <a href="index.php" class="text-secondary d-block mt-3 small">Volver al modo visitante</a>
        </form>
    </div>
</div>
</body>
</html>
