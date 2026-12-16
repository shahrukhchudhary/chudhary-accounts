// ===== Invoice / purchase item rows =====
document.addEventListener('click', function (e) {
  const add = e.target.closest('[data-add-row]');
  if (add) {
    const box = document.querySelector(add.dataset.addRow);
    const tpl = box.querySelector('.items-row');
    const row = tpl.cloneNode(true);
    row.querySelectorAll('input').forEach(i => i.value = '');
    row.querySelectorAll('select').forEach(s => s.selectedIndex = 0);
    box.appendChild(row);
    calcTotal();
  }
  const rm = e.target.closest('[data-rm-row]');
  if (rm) {
    const row = rm.closest('.items-row');
    if (row.parentNode.querySelectorAll('.items-row').length > 1) row.remove();
    calcTotal();
  }
  const conf = e.target.closest('[data-confirm]');
  if (conf && !confirm(conf.dataset.confirm)) e.preventDefault();
});
document.addEventListener('input', function (e) {
  if (e.target.closest('.items-row')) calcTotal();
});
document.addEventListener('change', function (e) {
  // fill price from item list
  if (e.target.matches('input[list="itemlist"]')) {
    const opt = [...document.querySelectorAll('#itemlist option')].find(o => o.value === e.target.value);
    const row = e.target.closest('.items-row');
    const price = row && row.querySelector('[data-price]');
    if (opt && price && !price.value) price.value = opt.dataset[price.dataset.price] || '';
    calcTotal();
  }
  const pm = e.target.closest('#pay_method');
  if (pm) {
    const b = document.getElementById('bank_wrap'), d = document.getElementById('due_wrap');
    if (b) b.style.display = pm.value === 'credit' ? 'none' : '';
    if (d) d.style.display = pm.value === 'credit' ? '' : 'none';
  }
});
function calcTotal() {
  const out = document.getElementById('total_out');
  if (!out) return;
  let t = 0;
  document.querySelectorAll('.items-row').forEach(r => {
    const n = r.querySelectorAll('input[type=number]');
    t += (parseFloat(n[0]?.value) || 0) * (parseFloat(n[1]?.value) || 0);
  });
  out.textContent = 'Rs ' + t.toLocaleString('en-PK');
}

// ===== AI agent chat =====
(function () {
  const form = document.getElementById('composer');
  if (!form) return;
  const chat = document.getElementById('chat'), text = document.getElementById('text');
  const status = document.getElementById('status'), photo = document.getElementById('photo');
  const micBtn = document.getElementById('micBtn');
  const scroll = () => chat.scrollTop = chat.scrollHeight;
  scroll();

  const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const rs = n => 'Rs ' + Number(n).toLocaleString('en-PK');
  function bubble(cls, html) {
    document.getElementById('emptyBot')?.remove();
    const d = document.createElement('div');
    d.className = cls; d.innerHTML = html; chat.appendChild(d); scroll(); return d;
  }
  function typing(on) {
    let t = document.getElementById('typing');
    if (on && !t) bubble('typing', '<i></i><i></i><i></i>').id = 'typing';
    if (!on && t) t.remove();
  }
  function renderActions(acts) {
    (acts || []).forEach(a => {
      if (a.type === 'invoice') {
        bubble('act', `<div class="ico">PDF</div><div><b><a href="invoice.php?id=${a.id}" target="_blank">${esc(a.no)} · ${esc(a.customer)}</a></b><small>${esc(a.method)}</small></div><div class="amt">${rs(a.total)}</div>`);
      } else if (a.type === 'whatsapp') {
        bubble('act', `<div class="ico" style="background:#dcfce7;color:#16a34a">WA</div><div><b>${esc(a.no)} → ${esc(a.to)}</b><small>${a.sent ? 'Sent on WhatsApp ✓' : `<a href="${esc(a.link || '#')}" target="_blank">Tap to send on WhatsApp</a>`}</small></div>`);
      } else {
        bubble('act', `<div class="ico" style="background:#fff1e6;color:#c2410c">✓</div><div><b>${esc(a.label)}</b><small>${esc(a.sub || '')}</small></div><div class="amt">${rs(a.amount)}</div>`);
      }
    });
  }
  async function send(fd, userHtml) {
    fd.append('csrf', window.CSRF);
    if (userHtml) bubble('msg u', userHtml);
    typing(true);
    form.querySelectorAll('button').forEach(b => b.disabled = true);
    try {
      const res = await fetch('api/agent.php', { method: 'POST', body: fd });
      const j = await res.json().catch(() => ({ error: 'Server error (' + res.status + ')' }));
      typing(false);
      if (j.transcript) bubble('msg u', `<span class="tr">🎤 Voice note</span>${esc(j.transcript)}`);
      if (j.error) bubble('msg a', '⚠️ ' + esc(j.error));
      else { renderActions(j.actions); bubble('msg a', esc(j.reply)); }
    } catch (err) {
      typing(false); bubble('msg a', '⚠️ Network error, dobara try karein.');
    }
    form.querySelectorAll('button').forEach(b => b.disabled = false);
  }

  form.addEventListener('submit', e => {
    e.preventDefault();
    const t = text.value.trim();
    if (!t) return;
    const fd = new FormData(); fd.append('text', t);
    text.value = ''; text.style.height = '';
    send(fd, esc(t));
  });
  text.addEventListener('keydown', e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit(); } });
  text.addEventListener('input', () => { text.style.height = 'auto'; text.style.height = Math.min(text.scrollHeight, 140) + 'px'; });
  document.getElementById('chips').addEventListener('click', e => {
    const c = e.target.closest('.chip'); if (!c) return;
    text.value = c.textContent; form.requestSubmit();
  });

  document.getElementById('photoBtn').onclick = () => photo.click();
  photo.onchange = () => {
    const f = photo.files[0]; if (!f) return;
    const fd = new FormData(); fd.append('image', f); fd.append('text', text.value.trim());
    const url = URL.createObjectURL(f);
    send(fd, `<img src="${url}" alt="bill">${esc(text.value.trim() || 'Bill ki photo')}`);
    text.value = ''; photo.value = '';
  };

  document.getElementById('clearBtn').onclick = async () => {
    if (!confirm('Start a new chat? (Records stay saved.)')) return;
    const fd = new FormData(); fd.append('action', 'clear'); fd.append('csrf', window.CSRF);
    await fetch('api/agent.php', { method: 'POST', body: fd });
    location.reload();
  };

  // Voice notes
  let rec = null, chunks = [], t0 = 0, timer = null;
  micBtn.onclick = async () => {
    if (rec && rec.state === 'recording') { rec.stop(); return; }
    if (!navigator.mediaDevices?.getUserMedia) { alert('Voice recording not supported in this browser.'); return; }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ audio: true });
      const type = MediaRecorder.isTypeSupported('audio/webm') ? 'audio/webm' : (MediaRecorder.isTypeSupported('audio/mp4') ? 'audio/mp4' : '');
      rec = new MediaRecorder(stream, type ? { mimeType: type } : undefined);
      chunks = [];
      rec.ondataavailable = e => e.data.size && chunks.push(e.data);
      rec.onstop = () => {
        stream.getTracks().forEach(t => t.stop());
        clearInterval(timer); status.textContent = ''; micBtn.classList.remove('rec');
        const blob = new Blob(chunks, { type: rec.mimeType || 'audio/webm' });
        if (blob.size < 1500) return;
        const ext = (rec.mimeType || '').includes('mp4') ? 'm4a' : 'webm';
        const fd = new FormData(); fd.append('audio', blob, 'voice.' + ext);
        send(fd, null);
      };
      rec.start(); t0 = Date.now(); micBtn.classList.add('rec');
      timer = setInterval(() => status.textContent = '● Recording ' + Math.floor((Date.now() - t0) / 1000) + 's — tap mic to send', 300);
    } catch (err) { alert('Microphone permission denied.'); }
  };
})();
