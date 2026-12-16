<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_admin();
if (!setting('cron_key')) save_setting('cron_key', bin2hex(random_bytes(12)));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $a = post('action');
    try {
        if ($a === 'save') {
            foreach (['company_name', 'company_phone', 'company_address', 'openai_model', 'ultramsg_instance', 'reminder_message'] as $k) save_setting($k, post($k));
            foreach (['openai_key', 'ultramsg_token'] as $k) if (post($k) !== '') save_setting($k, post($k));   // blank = keep existing
            audit('settings', 'Updated settings');
            flash('Settings saved ✓');
        } elseif ($a === 'import') {
            // Migration from old software / Excel: CSV import
            if (empty($_FILES['csv']['tmp_name'])) throw new AccountingError('Choose a CSV file.');
            $type = post('type');
            $fh = fopen($_FILES['csv']['tmp_name'], 'r');
            $head = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', $h))), fgetcsv($fh) ?: []);
            $n = 0;
            in_tx(function () use ($fh, $head, $type, &$n) {
                while (($r = fgetcsv($fh)) !== false) {
                    $row = [];
                    foreach ($head as $i => $h) $row[$h] = trim($r[$i] ?? '');
                    if (($row['name'] ?? '') === '') continue;
                    if ($type === 'customers') {
                        $id = find_or_create_customer($row['name'], $row['phone'] ?? null);
                        $ob = (float)preg_replace('/[^0-9.\-]/', '', $row['balance'] ?? '0');
                        if ($ob > 0) post_journal(today(), "Opening balance: {$row['name']}", [
                            ['account_id' => sys_account('ar'), 'debit' => $ob, 'customer_id' => $id],
                            ['account_id' => sys_account('capital'), 'credit' => $ob],
                        ], 'opening', $id);
                    } elseif ($type === 'suppliers') {
                        $id = find_or_create_supplier($row['name'], $row['phone'] ?? null);
                        $ob = (float)preg_replace('/[^0-9.\-]/', '', $row['balance'] ?? '0');
                        if ($ob > 0) post_journal(today(), "Opening payable: {$row['name']}", [
                            ['account_id' => sys_account('capital'), 'debit' => $ob],
                            ['account_id' => sys_account('ap'), 'credit' => $ob, 'supplier_id' => $id],
                        ], 'opening', $id);
                    } elseif ($type === 'items') {
                        $qty = (float)($row['qty'] ?? 0); $cost = (float)($row['cost'] ?? 0);
                        db()->prepare("INSERT INTO ca_items (name, sku, cost_price, sale_price) VALUES (?, ?, ?, ?)")
                            ->execute([$row['name'], $row['sku'] ?? null, $cost, (float)($row['sale_price'] ?? 0)]);
                        $id = (int)db()->lastInsertId();
                        if ($qty > 0) {
                            stock_move($id, $qty, 'opening', 'item', $id);
                            if ($cost > 0) post_journal(today(), "Opening stock: {$row['name']} x$qty", [
                                ['account_id' => sys_account('inventory'), 'debit' => $qty * $cost],
                                ['account_id' => sys_account('capital'), 'credit' => $qty * $cost],
                            ], 'opening', $id);
                        }
                    }
                    $n++;
                }
            });
            fclose($fh);
            audit('import', "Imported $n $type from CSV");
            flash("Imported $n $type ✓");
        }
    } catch (AccountingError $e) { flash($e->getMessage(), 'err'); }
    redirect('settings.php');
}
global $APP_URL;
page_header('Settings');
?>
<div class="grid g2">
  <form method="post" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="save">
    <h2>Business</h2>
    <div class="f"><label>Business name (shows on invoices)</label><input name="company_name" value="<?= e(setting('company_name')) ?>"></div>
    <div class="row"><div class="f"><label>Phone</label><input name="company_phone" value="<?= e(setting('company_phone')) ?>"></div></div>
    <div class="f"><label>Address</label><textarea name="company_address" rows="2"><?= e(setting('company_address')) ?></textarea></div>

    <h2 style="margin-top:18px">AI agent (OpenAI)</h2>
    <div class="f"><label>API key <?= setting('openai_key') ? '<span class="pill ok">saved</span>' : '<span class="pill bad">missing</span>' ?></label>
      <input name="openai_key" type="password" placeholder="<?= setting('openai_key') ? '•••••••• (leave blank to keep)' : 'sk-…' ?>"></div>
    <div class="f"><label>Model</label><select name="openai_model"><?php foreach (['gpt-4o-mini' => 'gpt-4o-mini (cheap, fast)', 'gpt-4o' => 'gpt-4o (smarter)', 'gpt-4.1-mini' => 'gpt-4.1-mini', 'gpt-4.1' => 'gpt-4.1'] as $m => $l): ?>
      <option value="<?= $m ?>" <?= setting('openai_model') === $m ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>

    <h2 style="margin-top:18px">WhatsApp (Ultramsg)</h2>
    <div class="row"><div class="f"><label>Instance ID</label><input name="ultramsg_instance" value="<?= e(setting('ultramsg_instance')) ?>" placeholder="instance12345"></div>
      <div class="f"><label>Token <?= setting('ultramsg_token') ? '<span class="pill ok">saved</span>' : '' ?></label><input name="ultramsg_token" type="password" placeholder="<?= setting('ultramsg_token') ? '•••• (blank = keep)' : '' ?>"></div></div>
    <div class="f"><label>Reminder message</label><textarea name="reminder_message" rows="3"><?= e(setting('reminder_message')) ?></textarea>
      <small>Tags: {name} {invoice} {balance} {due} {link} {company}</small></div>
    <button class="btn">Save settings</button>
  </form>

  <div>
    <div class="card mb">
      <h2>Payment reminders</h2>
      <p><small>Sends WhatsApp reminders for credit invoices due tomorrow or overdue (max once every 3 days per invoice).</small></p>
      <a href="cron_reminders.php?run=1" class="btn-ghost sm">Run now</a>
      <p><small><b>Hostinger cron job (daily):</b><br><code style="word-break:break-all">curl -s "<?= e(rtrim($APP_URL, '/')) ?>/cron_reminders.php?key=<?= e(setting('cron_key')) ?>"</code></small></p>
    </div>
    <form method="post" enctype="multipart/form-data" class="card"><?= csrf_field() ?><input type="hidden" name="action" value="import">
      <h2>Import old data (migration)</h2>
      <div class="f"><label>What</label><select name="type">
        <option value="customers">Customers — columns: name, phone, balance</option>
        <option value="suppliers">Suppliers — columns: name, phone, balance</option>
        <option value="items">Stock items — columns: name, sku, qty, cost, sale_price</option></select></div>
      <div class="f"><input type="file" name="csv" accept=".csv" required></div>
      <button class="btn-ghost">Import CSV</button>
      <p><small>Export from your old software / Excel as CSV with a header row. Opening balances are posted against Owner capital.</small></p>
    </form>
  </div>
</div>
<?php page_footer();
