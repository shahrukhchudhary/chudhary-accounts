<?php
// JSON endpoint for the AI agent chat: text, voice note (audio), or bill photo (image).
require_once __DIR__ . '/../inc/bootstrap.php';
require_once __DIR__ . '/../inc/ai.php';
header('Content-Type: application/json; charset=utf-8');

if (!current_user()) { http_response_code(401); echo json_encode(['error' => 'Please log in again.']); exit; }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
check_csrf();

if (($_POST['action'] ?? '') === 'clear') {
    db()->prepare("DELETE FROM ca_ai_messages WHERE user_id = ?")->execute([current_user()['id']]);
    echo json_encode(['ok' => true]); exit;
}

try {
    $text = trim($_POST['text'] ?? '');
    $transcript = null;
    $image = null;
    $receipt = null;

    if (!empty($_FILES['audio']['tmp_name']) && is_uploaded_file($_FILES['audio']['tmp_name'])) {
        $ext = preg_match('/\.(webm|ogg|mp4|m4a|mp3|wav)$/i', $_FILES['audio']['name'], $m) ? strtolower($m[1]) : 'webm';
        $transcript = transcribe_audio($_FILES['audio']['tmp_name'], 'voice.' . $ext);
        if ($transcript === '') throw new AccountingError('Voice note samajh nahi aaya, dobara try karein.');
        $text = trim($text . ' ' . $transcript);
    }

    if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
        $info = @getimagesize($_FILES['image']['tmp_name']);
        if (!$info || !in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'])) throw new AccountingError('Photo must be JPG, PNG or WEBP.');
        if ($_FILES['image']['size'] > 8 * 1024 * 1024) throw new AccountingError('Photo too large (max 8 MB).');
        $dir = __DIR__ . '/../uploads/receipts';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $fname = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . image_type_to_extension($info[2]);
        move_uploaded_file($_FILES['image']['tmp_name'], "$dir/$fname");
        $receipt = 'uploads/receipts/' . $fname;
        $image = 'data:' . $info['mime'] . ';base64,' . base64_encode(file_get_contents("$dir/$fname"));
    }

    if ($text === '' && !$image) throw new AccountingError('Kuch likhein, voice note bhejein ya bill ki photo.');

    $r = agent_run($text, $image, $receipt);
    $r['transcript'] = $transcript;
    echo json_encode($r, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code($e instanceof AccountingError ? 400 : 500);
    echo json_encode(['error' => $e instanceof AccountingError ? $e->getMessage() : 'Server error: ' . $e->getMessage()]);
}
