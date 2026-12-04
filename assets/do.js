/* IPC Do — 画面の動き(確認ダイアログ、全員選択、終日、自動送信、未読数の更新、チャット) */
(function () {
  'use strict';
  var csrf = document.body.getAttribute('data-csrf') || '';

  // 削除などの前に確認する
  document.addEventListener('submit', function (e) {
    var f = e.target;
    var msg = f.getAttribute && f.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) { e.preventDefault(); }
  }, true);

  // 全員を選ぶ / 選択を外す
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-check-all],[data-check-none]');
    if (!b) { return; }
    var name = b.getAttribute('data-check-all') || b.getAttribute('data-check-none');
    var on = b.hasAttribute('data-check-all');
    document.querySelectorAll('input[type=checkbox][name="' + name + '[]"]').forEach(function (c) { c.checked = on; });
  });

  // 選んだらすぐ表示を切り替える(日付・表示する人)
  document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
    el.addEventListener('change', function () { if (el.value) { el.form.submit(); } });
  });

  // 終日のときは時刻を隠す
  var allDay = document.getElementById('all_day');
  if (allDay) {
    var sync = function () {
      document.querySelectorAll('.time-field').forEach(function (t) { t.hidden = allDay.checked; t.disabled = allDay.checked; });
    };
    allDay.addEventListener('change', sync);
    sync();
  }

  // メニューの未読数を更新する
  function setBadges(b) {
    if (!b) { return; }
    Object.keys(b).forEach(function (k) {
      document.querySelectorAll('[data-badge="' + k + '"]').forEach(function (el) {
        var n = b[k];
        el.textContent = n > 99 ? '99+' : (n || '');
        el.classList.toggle('hide', !n);
      });
    });
  }

  function api(base) { return base + (base.indexOf('?') >= 0 ? '&' : '?'); }

  var chat = document.getElementById('chat');
  var apiBase = chat ? chat.getAttribute('data-api') : './?p=chat_api';

  // チャット以外の画面でも、ときどき未読数を確認する
  if (csrf && !chat) {
    setInterval(function () {
      if (document.hidden) { return; }
      fetch(api(apiBase) + 'action=badges', { credentials: 'same-origin' })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (j) { if (j) { setBadges(j.badges); } })
        .catch(function () {});
    }, 60000);
  }

  if (!chat) { return; }

  /* ---------------- チャット ---------------- */
  var room = chat.getAttribute('data-room');
  var log = document.getElementById('chat-log');
  var olderBtn = document.getElementById('chat-older');
  var form = document.getElementById('chat-form');
  var input = document.getElementById('chat-input');
  var lastId = 0;
  var firstId = 0;
  var lastDay = '';
  var busy = false;
  var timer = null;

  function nearBottom() { return log.scrollHeight - log.scrollTop - log.clientHeight < 80; }
  function toBottom() { log.scrollTop = log.scrollHeight; }

  function msgEl(m) {
    var d = document.createElement('div');
    d.className = 'msg' + (m.mine ? ' mine' : '') + (m.deleted ? ' deleted' : '');
    d.setAttribute('data-id', m.id);
    var head = document.createElement('div');
    head.className = 'msg-head';
    head.textContent = (m.mine ? '' : m.name + '  ') + m.time.replace(/^.*\) /, '');
    var body = document.createElement('div');
    body.className = 'msg-body';
    if (m.deleted) { body.textContent = '(削除されました)'; } else { body.innerHTML = m.html; } // html はサーバー側でエスケープ済み
    d.appendChild(head);
    d.appendChild(body);
    if (m.mine && !m.deleted) {
      var del = document.createElement('button');
      del.type = 'button';
      del.className = 'msg-del';
      del.textContent = '削除';
      del.setAttribute('data-del', m.id);
      d.appendChild(del);
    }
    return d;
  }

  function dayEl(m) {
    var s = document.createElement('div');
    s.className = 'msg-day';
    s.setAttribute('data-day', m.day);
    s.textContent = m.dayLabel;
    return s;
  }

  function append(list) {
    var stick = nearBottom();
    list.forEach(function (m) {
      if (m.id <= lastId) { return; }
      if (m.day !== lastDay) { log.appendChild(dayEl(m)); lastDay = m.day; }
      log.appendChild(msgEl(m));
      lastId = m.id;
      if (!firstId) { firstId = m.id; }
    });
    if (stick) { toBottom(); }
  }

  function prepend(list) {
    if (!list.length) { return; }
    var oldHeight = log.scrollHeight;
    var frag = document.createDocumentFragment();
    var day = '';
    list.forEach(function (m) {
      if (m.day !== day) { frag.appendChild(dayEl(m)); day = m.day; }
      frag.appendChild(msgEl(m));
    });
    // 先頭の日付の見出しが重なるときは古い方を消す
    var firstDay = log.querySelector('.msg-day');
    if (firstDay && firstDay.getAttribute('data-day') === day) { firstDay.remove(); }
    log.insertBefore(frag, olderBtn.nextSibling);
    firstId = list[0].id;
    log.scrollTop += log.scrollHeight - oldHeight;
  }

  function markDeleted(ids) {
    (ids || []).forEach(function (id) {
      var el = log.querySelector('.msg[data-id="' + id + '"]');
      if (el && !el.classList.contains('deleted')) {
        el.classList.add('deleted');
        el.querySelector('.msg-body').textContent = '(削除されました)';
        var b = el.querySelector('.msg-del');
        if (b) { b.remove(); }
      }
    });
  }

  function handle(j) {
    if (!j || !j.ok) { return; }
    if (j.older) { prepend(j.messages); } else { append(j.messages || []); }
    if (j.first || j.older) { olderBtn.classList.toggle('hide', !j.hasOlder); }
    if (j.first) { toBottom(); }
    markDeleted(j.deleted);
    setBadges(j.badges);
  }

  function poll() {
    if (busy) { return; }
    busy = true;
    fetch(api(apiBase) + 'action=poll&room=' + room + '&after=' + lastId, { credentials: 'same-origin' })
      .then(function (r) {
        if (r.status === 401) { location.reload(); return null; }
        return r.ok ? r.json() : null;
      })
      .then(handle)
      .catch(function () {})
      .then(function () { busy = false; });
  }

  function schedule() {
    clearTimeout(timer);
    timer = setTimeout(function () { poll(); schedule(); }, document.hidden ? 30000 : 4000);
  }

  function post(data) {
    var fd = new FormData();
    fd.append('csrf', csrf);
    fd.append('room', room);
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(apiBase, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; });
  }

  form.addEventListener('submit', function (e) {
    e.preventDefault();
    var text = input.value.trim();
    if (!text) { return; }
    var btn = form.querySelector('button');
    btn.disabled = true;
    post({ action: 'send', body: text, after: lastId })
      .then(function (j) {
        if (j && j.ok) { input.value = ''; autosize(); handle(j); toBottom(); }
        else { alert('送信できませんでした。ページを再読み込みしてから、もう一度お試しください。'); }
      })
      .catch(function () { alert('送信できませんでした。通信状態を確認してください。'); })
      .then(function () { btn.disabled = false; input.focus(); });
  });

  // Enter で送信、Shift+Enter で改行(日本語の変換中は送信しない)。スマホでは Enter は改行
  var touch = window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
  if (!touch) { input.placeholder = 'メッセージを入力(Enterで送信、Shift+Enterで改行)'; }
  input.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing && e.keyCode !== 229 && !touch) {
      e.preventDefault();
      form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit', { cancelable: true }));
    }
  });

  function autosize() {
    input.style.height = 'auto';
    input.style.height = Math.min(input.scrollHeight, 160) + 'px';
  }
  input.addEventListener('input', autosize);

  log.addEventListener('click', function (e) {
    var b = e.target.closest('[data-del]');
    if (!b || !window.confirm('このメッセージを削除しますか?')) { return; }
    post({ action: 'delete', id: b.getAttribute('data-del'), after: lastId }).then(handle).catch(function () {});
  });

  olderBtn.addEventListener('click', function () {
    fetch(api(apiBase) + 'action=poll&room=' + room + '&before=' + firstId, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(handle)
      .catch(function () {});
  });

  document.addEventListener('visibilitychange', function () { if (!document.hidden) { poll(); } schedule(); });
  poll();
  schedule();
})();
