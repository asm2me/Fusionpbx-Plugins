<?php
/** App-level password gate. Included by index.php before anything else. */

function cfsync_require_login(array $config): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }

    if (!empty($_SESSION['cfsync_authed'])) {
        return;
    }

    $error = null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['cfsync_password'])) {
        if (!empty($config['app_password_hash']) && password_verify($_POST['cfsync_password'], $config['app_password_hash'])) {
            $_SESSION['cfsync_authed'] = true;
            session_regenerate_id(true);
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        }
        $error = 'Incorrect password.';
    }

    cfsync_render_login($error);
    exit;
}

function cfsync_render_login(?string $error): void
{
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>cfsync — sign in</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="style.css">
</head>
<body class="login-body">
<form method="post" class="login-box" autocomplete="off">
  <h1>cfsync</h1>
  <p class="sub">DNS &amp; mail sync tool</p>
  <?php if ($error): ?><p class="error"><?= htmlspecialchars($error) ?></p><?php endif; ?>
  <input type="password" name="cfsync_password" placeholder="Password" autofocus required>
  <button type="submit">Sign in</button>
</form>
</body>
</html>
<?php
}
