<?php
require __DIR__ . '/common.php';
require_user(true);
require __DIR__ . '/config.php';

$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = $_POST['action'] ?? '';

    // ADD a new account
    if ($action === 'add') {
        $name     = trim($_POST['full_name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $role     = (($_POST['role'] ?? '') === 'admin') ? 'admin' : 'staff';

        if ($name === '' || $username === '' || strlen($password) < 6) {
            $message = 'Please fill in all fields. Password must be at least 6 characters.';
        } else {
            $hash = password_hash($password, PASSWORD_DEFAULT);
            try {
                $stmt = $conn->prepare(
                    'INSERT INTO users (full_name, username, password_hash, role) VALUES (?, ?, ?, ?)'
                );
                $stmt->execute([$name, $username, $hash, $role]);
                $message = 'Account created for ' . htmlspecialchars($username) . '.';
            } catch (PDOException $e) {
                if ($e->getCode() !== '23505') throw $e;
                $message = 'That username is already taken.';
            }
        }
    }

    // ACTIVATE / DEACTIVATE an account
    if ($action === 'toggle') {
        $id = (int)($_POST['user_id'] ?? 0);
        if ($id === (int)$_SESSION['user_id']) {
            $message = "You can't deactivate your own account.";
        } else {
            $stmt = $conn->prepare(
                "UPDATE users SET status = CASE WHEN status = 'active' THEN 'inactive' ELSE 'active' END WHERE user_id = ?"
            );
            $stmt->execute([$id]);
            $message = 'Account status updated.';
        }
    }

    // RESET a password
    if ($action === 'reset') {
        $id  = (int)($_POST['user_id'] ?? 0);
        $new = $_POST['new_password'] ?? '';
        if (strlen($new) < 6) {
            $message = 'New password must be at least 6 characters.';
        } else {
            $hash = password_hash($new, PASSWORD_DEFAULT);
            $stmt = $conn->prepare('UPDATE users SET password_hash = ? WHERE user_id = ?');
            $stmt->execute([$hash, $id]);
            $message = 'Password updated.';
        }
    }
}

$users = $conn->query(
    'SELECT user_id, full_name, username, role, status, created_at FROM users ORDER BY user_id'
)->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><script defer src="script.js"></script>
  <title>User Management - Customer Counter</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
  <?php include __DIR__ . '/nav.php'; ?>

  <main class="wrap" id="main"><h1>Staff accounts</h1>
    <?php if ($message): ?><div class="msg"><?= $message ?></div><?php endif; ?>

    <div class="box">
      <h2>Add Account</h2>
      <form method="POST"><?php csrf_field(); ?>
        <input type="hidden" name="action" value="add">
        <label>Full name<input type="text" name="full_name" required></label>
        <label>Username<input type="text" name="username" required></label>
        <label>Password (6+ characters)<input type="password" name="password" required></label>
        <label>Role<select name="role">
          <option value="staff">Staff</option>
          <option value="admin">Owner / Admin</option>
        </select></label>
        <button class="btn" type="submit">Add</button>
      </form>
    </div>

    <div class="box">
      <h2>Accounts</h2>
      <div class="scroll" tabindex="0" role="region" aria-label="Scrollable table"><table>
        <tr><th>Name</th><th>Username</th><th>Role</th><th>Status</th><th>Actions</th></tr>
        <?php foreach ($users as $u): ?>
          <tr>
            <td><?= htmlspecialchars($u['full_name']) ?></td>
            <td><?= htmlspecialchars($u['username']) ?></td>
            <td><?= $u['role'] ?></td>
            <td class="<?= $u['status'] ?>"><?= $u['status'] ?></td>
            <td>
              <form class="inline" method="POST"><?php csrf_field(); ?>
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                <button class="btn btn-gray" type="submit">
                  <?= $u['status'] === 'active' ? 'Deactivate' : 'Activate' ?>
                </button>
              </form>
              <form class="inline" method="POST"><?php csrf_field(); ?>
                <input type="hidden" name="action" value="reset">
                <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                <label>New password<input type="password" name="new_password" required></label>
                <button class="btn" type="submit">Reset</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </table></div>
    </div>
  </main>
  
</body>
</html>