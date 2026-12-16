<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_admin();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $a = post('action');
    try {
        if ($a === 'add') {
            if (strlen($_POST['password'] ?? '') < 6) throw new AccountingError('Password must be at least 6 characters.');
            db()->prepare("INSERT INTO ca_users (name, username, password_hash, role) VALUES (?, ?, ?, ?)")
                ->execute([post('name'), strtolower(post('username')), password_hash($_POST['password'], PASSWORD_DEFAULT), post('role') === 'admin' ? 'admin' : 'staff']);
            audit('user', 'Added team member ' . post('name') . ' (' . post('role') . ')');
            flash('Team member added ✓');
        } elseif ($a === 'toggle') {
            if ((int)post('id') === current_user()['id']) throw new AccountingError("You can't disable yourself.");
            db()->prepare("UPDATE ca_users SET active = 1 - active WHERE id = ?")->execute([(int)post('id')]);
            audit('user', 'Changed access for user #' . (int)post('id'));
            flash('Updated ✓');
        } elseif ($a === 'password') {
            if (strlen($_POST['password'] ?? '') < 6) throw new AccountingError('Password must be at least 6 characters.');
            db()->prepare("UPDATE ca_users SET password_hash = ? WHERE id = ?")->execute([password_hash($_POST['password'], PASSWORD_DEFAULT), (int)post('id')]);
            audit('user', 'Password reset for user #' . (int)post('id'));
            flash('Password changed ✓');
        }
    } catch (PDOException $e) {
        flash('Username already taken.', 'err');
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('users.php');
}
$users = db()->query("SELECT * FROM ca_users ORDER BY id")->fetchAll();
page_header('Team');
?>
<div class="grid g2">
  <div class="card"><h2>Team members</h2><table>
    <?php foreach ($users as $u): ?>
      <tr class="<?= $u['active'] ? '' : 'void' ?>"><td><b><?= e($u['name']) ?></b><br><small>@<?= e($u['username']) ?> · <?= $u['role'] ?></small></td>
        <td class="n">
          <form method="post" style="display:inline-flex;gap:6px"><?= csrf_field() ?><input type="hidden" name="action" value="password"><input type="hidden" name="id" value="<?= $u['id'] ?>">
            <input type="password" name="password" placeholder="New password" style="width:130px;padding:6px 9px"><button class="btn-ghost sm">Set</button></form>
          <?php if ($u['id'] != current_user()['id']): ?>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $u['id'] ?>">
            <button class="btn-ghost sm"><?= $u['active'] ? 'Disable' : 'Enable' ?></button></form>
          <?php endif; ?>
        </td></tr>
    <?php endforeach; ?>
  </table></div>
  <form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <h2>Add team member</h2>
    <div class="f"><label>Name</label><input name="name" required></div>
    <div class="row"><div class="f"><label>Username</label><input name="username" required></div>
      <div class="f"><label>Password</label><input type="password" name="password" required></div></div>
    <div class="f"><label>Role</label><select name="role"><option value="staff">Staff — can record entries</option><option value="admin">Admin — full access + settings</option></select></div>
    <button class="btn">Add</button>
    <p><small>Every entry each person makes (and every AI action) shows in the Audit log with their name.</small></p>
  </form>
</div>
<?php page_footer();
