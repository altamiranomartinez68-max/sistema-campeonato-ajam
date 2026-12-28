<?php
// crear_usuario.php — Administración segura de personal (solo rol admin)
require_once 'security.php';
lidam_require_admin(true);

require_once 'conexion.php';

$mensaje     = '';
$tipo_alerta = '';

if (isset($_SESSION['mensaje'])) {
    $mensaje     = e((string)$_SESSION['mensaje']);
    $tipo_alerta = (string)($_SESSION['tipo_alerta'] ?? 'info');
    unset($_SESSION['mensaje'], $_SESSION['tipo_alerta']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['accion'])) {
    lidam_verify_csrf('crear_usuario.php');

    if ($_POST['accion'] === 'guardar') {
        $username_input = trim((string)($_POST['username'] ?? ''));
        $password_input = (string)($_POST['password'] ?? '');

        if ($username_input === '' || mb_strlen($username_input, 'UTF-8') > 100) {
            $mensaje     = 'Ingrese un nombre de usuario válido (máximo 100 caracteres).';
            $tipo_alerta = 'warning';
        } elseif (strlen($password_input) < 6) {
            $mensaje     = 'La contraseña debe tener al menos 6 caracteres.';
            $tipo_alerta = 'warning';
        } else {
            try {
                $clave_encriptada = password_hash($password_input, PASSWORD_BCRYPT);
                $check = $pdo->prepare("SELECT id, rol FROM usuarios WHERE username = :user");
                $check->execute(['user' => $username_input]);
                $existe = $check->fetch();

                if ($existe) {
                    if ($existe['rol'] === 'admin' && $username_input !== $_SESSION['admin_user']) {
                        $mensaje     = 'No puede modificar la contraseña de otro Administrador Principal.';
                        $tipo_alerta = 'warning';
                    } else {
                        $stmt = $pdo->prepare("UPDATE usuarios SET password = :pass WHERE id = :id");
                        $stmt->execute(['pass' => $clave_encriptada, 'id' => (int)$existe['id']]);
                        $mensaje     = 'Contraseña de <strong>' . e($username_input) . '</strong> actualizada correctamente.';
                        $tipo_alerta = 'success';
                    }
                } else {
                    $stmt = $pdo->prepare("INSERT INTO usuarios (username, password, rol) VALUES (:user, :pass, 'directivo')");
                    $stmt->execute(['user' => $username_input, 'pass' => $clave_encriptada]);
                    $mensaje     = 'Directivo <strong>' . e($username_input) . '</strong> creado con éxito.';
                    $tipo_alerta = 'success';
                }
            } catch (Exception $e) {
                error_log('[L.I.D.A.M. crear_usuario] ' . $e->getMessage());
                $mensaje     = 'Error interno al procesar la solicitud.';
                $tipo_alerta = 'danger';
            }
        }
    }

    if ($_POST['accion'] === 'eliminar') {
        $id_borrar = (int)($_POST['id_usuario'] ?? 0);
        $stmt_check = $pdo->prepare("SELECT username, rol FROM usuarios WHERE id = :id");
        $stmt_check->execute(['id' => $id_borrar]);
        $u_borrar = $stmt_check->fetch();

        if ($u_borrar && ($u_borrar['username'] === $_SESSION['admin_user'] || $u_borrar['rol'] === 'admin')) {
            $mensaje     = 'No puedes eliminar cuentas de Administrador Principal.';
            $tipo_alerta = 'warning';
        } elseif ($u_borrar) {
            $stmt = $pdo->prepare("DELETE FROM usuarios WHERE id = :id AND rol != 'admin'");
            $stmt->execute(['id' => $id_borrar]);
            $mensaje     = 'Usuario <strong>' . e($u_borrar['username']) . '</strong> eliminado del sistema.';
            $tipo_alerta = 'danger';
        }
    }
}

$directivos = $pdo->prepare("SELECT id, username, rol FROM usuarios WHERE username != :me ORDER BY username ASC");
$directivos->execute(['me' => $_SESSION['admin_user']]);
$lista_directivos = $directivos->fetchAll();
?>
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>L.I.D.A.M. - Control de Personal</title>
    <link rel="icon" type="image/png" href="logo.png">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700;800&display=swap" rel="stylesheet">
    <style>
        :root { --gold: #c5a059; --dark-bg: #121212; --card-bg: #1e1e1e; }
        body { background-color: var(--dark-bg); color: #fff; font-family: 'Montserrat', sans-serif; }
        .custom-card { background-color: var(--card-bg); border: 1px solid #2d2d2d; border-radius: 12px; }
        .card-header { background: linear-gradient(to right, #262626, #1a1a1a); border-bottom: 2px solid var(--gold); font-weight: 700; text-transform: uppercase; padding: 1rem; }
        .form-control { background-color: #0f0f0f !important; border: 1px solid #3d3d3d !important; color: #ffffff !important; }
        .form-control:focus { background-color: #141414 !important; color: #ffffff !important; border-color: var(--gold) !important; box-shadow: 0 0 8px rgba(197, 160, 89, 0.4) !important; }
        .form-label { color: #e2e8f0 !important; }
        .text-muted { color: #cbd5e1 !important; }
        .form-control::placeholder { color: #64748b !important; opacity: 1; }
        .btn-gold { background: linear-gradient(135deg, var(--gold) 0%, #9e7f43 100%); color: #000; font-weight: 700; border: none; }
        .btn-gold:hover { background: var(--gold); color: #000; opacity: 0.9; }
        .table-custom { background-color: #1a1a1a !important; color: #ffffff !important; }
        .table-custom th { color: var(--gold) !important; background-color: #161616 !important; border-bottom: 2px solid var(--gold) !important; }
        .table-custom tbody tr { background-color: #1e1e1e !important; }
        .table-custom td { border-bottom: 1px solid #282828 !important; vertical-align: middle; color: #ffffff !important; background-color: #1e1e1e !important; }
        .alert-success { background-color: #0f5132 !important; color: #ffffff !important; border-color: #13653f !important; }
        .alert-danger { background-color: #842029 !important; color: #ffffff !important; border-color: #a52834 !important; }
        .alert-warning { background-color: #664d03 !important; color: #ffffff !important; border-color: #806004 !important; }
    </style>
</head>
<body>

<div class="container my-5">
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
        <div>
            <h2 style="font-weight: 800;">PANEL DE ADMINISTRACIÓN DE PERSONAL</h2>
            <p class="text-muted mb-0">Alta, baja y modificación de contraseñas para los directivos de la liga.</p>
        </div>
        <a href="index.php" class="btn btn-outline-light px-4">Volver al Inicio</a>
    </div>

    <?php if ($mensaje !== ''): ?>
        <div class="alert alert-<?= e($tipo_alerta) ?> text-center"><?= $mensaje ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-4">
            <div class="card custom-card">
                <div class="card-header text-white"><span style="color: var(--gold);">Gestionar Credenciales</span></div>
                <div class="card-body p-4">
                    <form action="crear_usuario.php" method="POST">
                        <?= lidam_csrf_field() ?>
                        <input type="hidden" name="accion" value="guardar">

                        <div class="mb-3">
                            <label class="form-label small fw-bold">Nombre de Usuario</label>
                            <input type="text" name="username" id="form-user" class="form-control" placeholder="Ej: Gonzalo Gonzales" maxlength="100" required autocomplete="off">
                            <span class="d-block mt-1 text-muted" style="font-size:0.75rem;">* Si el usuario ya existe, se modificará su contraseña.</span>
                        </div>
                        <div class="mb-4">
                            <label class="form-label small fw-bold">Contraseña (Nueva o Reemplazo)</label>
                            <input type="password" name="password" class="form-control" placeholder="Mínimo 6 caracteres" minlength="6" required>
                        </div>

                        <button type="submit" class="btn btn-gold w-100 py-2">Aplicar Cambios</button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-8">
            <div class="card custom-card">
                <div class="card-header text-white"><span>Directivos Registrados</span></div>
                <div class="table-responsive">
                    <table class="table table-custom mb-0 text-center">
                        <thead>
                            <tr>
                                <th class="text-start p-3">Nombre de Usuario</th>
                                <th>Permisos / Rol</th>
                                <th>Acciones</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($lista_directivos)): ?>
                                <tr><td colspan="3" class="text-muted py-4">No hay más directivos registrados.</td></tr>
                            <?php else: ?>
                                <?php foreach ($lista_directivos as $u): ?>
                                <tr>
                                    <td class="text-start p-3 fw-bold" style="color: #ffffff !important;"><?= e($u['username']) ?></td>
                                    <td><span class="badge bg-dark text-white border border-secondary px-3 py-1"><?= e(strtoupper($u['rol'])) ?></span></td>
                                    <td>
                                        <div class="d-flex justify-content-center gap-2">
                                            <button type="button" class="btn btn-sm btn-outline-warning btn-editar-user" data-username="<?= e($u['username']) ?>">Modificar</button>

                                            <?php if ($u['rol'] !== 'admin'): ?>
                                            <form action="crear_usuario.php" method="POST" onsubmit="return confirm('¿Eliminar el acceso a este usuario?');">
                                                <?= lidam_csrf_field() ?>
                                                <input type="hidden" name="accion" value="eliminar">
                                                <input type="hidden" name="id_usuario" value="<?= (int)$u['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">Eliminar</button>
                                            </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('.btn-editar-user').forEach(function(btn) {
    btn.addEventListener('click', function() {
        var input = document.getElementById('form-user');
        if (input) {
            input.value = btn.getAttribute('data-username') || '';
            input.focus();
        }
    });
});
</script>
</body>
</html>
