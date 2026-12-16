<?php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
$s = db()->prepare("SELECT role, content FROM (SELECT * FROM ca_ai_messages WHERE user_id = ? ORDER BY id DESC LIMIT 30) t ORDER BY id");
$s->execute([current_user()['id']]);
$history = $s->fetchAll();
$no_key = setting('openai_key') === '';
page_header('AI Agent');
?>
<div class="chat-wrap">
  <?php if ($no_key): ?><div class="flash warn">OpenAI API key not set yet. <?= current_user()['role'] === 'admin' ? '<a href="settings.php">Add it in Settings</a>.' : 'Ask the admin to add it.' ?></div><?php endif; ?>
  <div class="chat" id="chat">
    <?php if (!$history): ?>
      <div class="empty-bot" id="emptyBot">
        <div class="floaty" style="display:inline-block"><?= bot_svg(72) ?></div>
        <h2>Assalam o Alaikum, <?= e(current_user()['name']) ?>!</h2>
        <p class="muted">Bolein, likhein ya bill ki photo bhejein.<br>English, Urdu, Roman Urdu — jaise aasaan ho.</p>
      </div>
    <?php endif; ?>
    <?php foreach ($history as $h): ?>
      <div class="msg <?= $h['role'] === 'user' ? 'u' : 'a' ?>"><?= e($h['content']) ?></div>
    <?php endforeach; ?>
  </div>
  <div class="chips" id="chips">
    <button class="chip">Tahir ko 20 laptop bechay, 10,000 wale, Meezan mein payment</button>
    <button class="chip">Abhi printer ki ink khareedi, Rs 3,500, cash</button>
    <button class="chip">Ahmed se kitne lene hain?</button>
    <button class="chip">Mere accounts ka audit karo</button>
    <button class="chip">Financial position batao</button>
  </div>
  <form class="composer" id="composer" autocomplete="off">
    <input type="file" id="photo" accept="image/*" capture="environment" hidden>
    <button type="button" class="cbtn" id="photoBtn" title="Bill photo"><?= icon('M4 8h3l2-3h6l2 3h3v11H4zM12 17a3.5 3.5 0 100-7 3.5 3.5 0 000 7') ?></button>
    <textarea id="text" rows="1" placeholder="Ask anything…"></textarea>
    <button type="button" class="cbtn" id="micBtn" title="Voice note"><?= icon('M12 3a3 3 0 00-3 3v6a3 3 0 006 0V6a3 3 0 00-3-3zM5 11a7 7 0 0014 0M12 18v3') ?></button>
    <button type="submit" class="cbtn send" title="Send"><?= icon('M5 12h14M13 6l6 6-6 6') ?></button>
  </form>
  <div class="between" style="margin-top:6px"><small id="status"></small><button class="btn-ghost sm" id="clearBtn" type="button">New chat</button></div>
</div>
<script>window.CSRF = <?= json_encode(csrf_token()) ?>;</script>
<?php page_footer();
