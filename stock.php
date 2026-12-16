<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

function stock_adjust_account() {
    $s = db()->query("SELECT id FROM ca_accounts WHERE name = 'Stock adjustment' AND type = 'expense'");
    if ($id = $s->fetchColumn()) return (int)$id;
    db()->exec("INSERT INTO ca_accounts (name, type) VALUES ('Stock adjustment', 'expense')");
    return (int)db()->lastInsertId();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    try {
        $a = post('action');
        if ($a === 'add') {
            in_tx(function () {
                $qty = (float)post('qty'); $cost = (float)post('cost');
                db()->prepare("INSERT INTO ca_items (name, sku, unit, cost_price, sale_price, low_stock_at) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([post('name'), post('sku') ?: null, post('unit') ?: 'pcs', $cost, (float)post('sale'), (float)post('low', 5)]);
                $id = (int)db()->lastInsertId();
                if ($qty > 0) {
                    stock_move($id, $qty, 'opening', 'item', $id);
                    if ($cost > 0) post_journal(today(), 'Opening stock: ' . post('name') . " x$qty", [
                        ['account_id' => sys_account('inventory'), 'debit' => $qty * $cost],
                        ['account_id' => sys_account('capital'), 'credit' => $qty * $cost],
                    ], 'opening', $id);
                }
                audit('item', 'Added item ' . post('name') . ($qty > 0 ? " (opening $qty)" : ''));
            });
            flash('Item added ✓');
        } elseif ($a === 'edit') {
            db()->prepare("UPDATE ca_items SET name = ?, sku = ?, sale_price = ?, low_stock_at = ? WHERE id = ?")
                ->execute([post('name'), post('sku') ?: null, (float)post('sale'), (float)post('low'), (int)post('id')]);
            audit('item', 'Edited item ' . post('name'));
            flash('Saved ✓');
        } elseif ($a === 'count') {
            in_tx(function () {
                $it = find_item((int)post('id'));
                $diff = (float)post('actual') - (float)$it['qty'];
                if ($diff == 0) return;
                stock_move($it['id'], $diff, 'count', 'item', $it['id']);
                $val = abs($diff) * (float)$it['cost_price'];
                if ($val > 0) {
                    $adj = stock_adjust_account();
                    post_journal(today(), "Stock count {$it['name']}: " . ($diff > 0 ? '+' : '') . $diff, $diff < 0
                        ? [['account_id' => $adj, 'debit' => $val], ['account_id' => sys_account('inventory'), 'credit' => $val]]
                        : [['account_id' => sys_account('inventory'), 'debit' => $val], ['account_id' => $adj, 'credit' => $val]], 'stock_count', $it['id']);
                }
                audit('stock_count', "{$it['name']}: system {$it['qty']} → counted " . post('actual'));
            });
            flash('Stock count updated ✓');
        }
    } catch (Throwable $e) { flash($e->getMessage(), 'err'); }
    redirect('stock.php');
}

$items = db()->query("SELECT * FROM ca_items WHERE active = 1 ORDER BY name")->fetchAll();
$maxq = max(1, ...array_map(fn($i) => (float)$i['qty'], $items ?: [['qty' => 1]]));
$moves = db()->query("SELECT m.*, i.name FROM ca_stock_moves m JOIN ca_items i ON i.id = m.item_id ORDER BY m.id DESC LIMIT 25")->fetchAll();
page_header('Stock');
?>
<details class="card mb"><summary>Add item</summary>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="add">
    <div class="row">
      <div class="f"><label>Name</label><input name="name" required></div>
      <div class="f"><label>SKU / code</label><input name="sku"></div>
      <div class="f" style="max-width:110px"><label>Unit</label><input name="unit" value="pcs"></div>
    </div>
    <div class="row">
      <div class="f"><label>Opening qty</label><input type="number" step="any" name="qty" value="0"></div>
      <div class="f"><label>Cost price</label><input type="number" step="any" name="cost" value="0"></div>
      <div class="f"><label>Sale price</label><input type="number" step="any" name="sale" value="0"></div>
      <div class="f"><label>Low-stock alert at</label><input type="number" step="any" name="low" value="5"></div>
    </div>
    <button class="btn">Add item</button>
  </form>
</details>

<div class="card mb"><div class="tbl-wrap"><table>
  <tr><th>Item</th><th class="n">In stock</th><th class="n">Cost</th><th class="n">Sale</th><th class="n">Value</th><th></th></tr>
  <?php foreach ($items as $i): $low = $i['qty'] <= $i['low_stock_at']; ?>
    <tr class="<?= $low ? 'low' : '' ?>">
      <td><b><?= e($i['name']) ?></b> <?= $i['sku'] ? '<small>' . e($i['sku']) . '</small>' : '' ?>
        <div class="bar <?= $low ? 'lowb' : '' ?>"><i style="width:<?= max(2, min(100, $i['qty'] / $maxq * 100)) ?>%"></i></div></td>
      <td class="n"><b><?= +$i['qty'] ?></b> <small><?= e($i['unit']) ?></small><?= $low ? '<br><span class="pill bad">Low</span>' : '' ?></td>
      <td class="n"><?= money($i['cost_price']) ?></td>
      <td class="n"><?= money($i['sale_price']) ?></td>
      <td class="n"><?= money($i['qty'] * $i['cost_price']) ?></td>
      <td class="n"><button class="btn-ghost sm" onclick="document.getElementById('ed<?= $i['id'] ?>').toggleAttribute('hidden')">Edit</button></td>
    </tr>
    <tr id="ed<?= $i['id'] ?>" hidden><td colspan="6">
      <div class="grid g2">
      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="edit"><input type="hidden" name="id" value="<?= $i['id'] ?>">
        <div class="f"><label>Name</label><input name="name" value="<?= e($i['name']) ?>"></div>
        <div class="f"><label>SKU</label><input name="sku" value="<?= e($i['sku']) ?>"></div>
        <div class="f"><label>Sale price</label><input type="number" step="any" name="sale" value="<?= +$i['sale_price'] ?>"></div>
        <div class="f"><label>Low at</label><input type="number" step="any" name="low" value="<?= +$i['low_stock_at'] ?>"></div>
        <button class="btn-ghost f">Save</button></form>
      <form method="post" class="row"><?= csrf_field() ?><input type="hidden" name="action" value="count"><input type="hidden" name="id" value="<?= $i['id'] ?>">
        <div class="f"><label>Physical count</label><input type="number" step="any" name="actual" value="<?= +$i['qty'] ?>"></div>
        <button class="btn-ghost f">Update count</button></form>
      </div>
    </td></tr>
  <?php endforeach; ?>
  <?php if (!$items): ?><tr><td colspan="6" class="muted">No items yet.</td></tr><?php endif; ?>
</table></div></div>

<div class="card"><h2>Stock movements</h2><div class="tbl-wrap"><table>
  <tr><th>When</th><th>Item</th><th>Reason</th><th class="n">Change</th></tr>
  <?php foreach ($moves as $m): ?>
    <tr><td><?= date('d M, h:i A', strtotime($m['created_at'])) ?></td><td><?= e($m['name']) ?></td><td><?= e($m['reason']) ?></td>
    <td class="n"><b style="color:<?= $m['qty_change'] > 0 ? 'var(--ok)' : 'var(--bad)' ?>"><?= ($m['qty_change'] > 0 ? '+' : '') . +$m['qty_change'] ?></b></td></tr>
  <?php endforeach; ?>
</table></div></div>
<?php page_footer();
