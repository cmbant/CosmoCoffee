// CosmoCoffee progressive enhancements. Everything works without JS; this only avoids page reloads.
(function () {
  'use strict';
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

  function post(url, data) {
    var body = data instanceof FormData ? data : new URLSearchParams(data);
    return fetch(url, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch', 'X-CSRF-Token': csrf } });
  }

  document.addEventListener('DOMContentLoaded', function () {
    // Mobile nav toggle
    var menu = document.querySelector('.user-menu');
    if (menu) {
      document.addEventListener('click', function (e) { if (menu.open && !menu.contains(e.target)) { menu.open = false; } });
      document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && menu.open) { menu.open = false; menu.querySelector('summary').focus(); } });
    }
    var toggle = document.querySelector('.nav-toggle');
    if (toggle) {
      toggle.addEventListener('click', function () {
        var nav = document.getElementById('main-nav');
        var open = nav.classList.toggle('open');
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
    }

    // Grow textareas to fit their content (capped by CSS max-height, beyond which they scroll).
    document.querySelectorAll('textarea.autogrow').forEach(function (ta) {
      var min = ta.offsetHeight;
      function fit() { ta.style.height = 'auto'; ta.style.height = Math.max(min, ta.scrollHeight + 2) + 'px'; }
      ta.addEventListener('input', fit);
      fit();
    });

    // Confirm dialogs on dangerous forms
    document.querySelectorAll('form[data-confirm]').forEach(function (f) {
      f.addEventListener('submit', function (e) { if (!confirm(f.dataset.confirm)) e.preventDefault(); });
    });

    document.querySelectorAll('button[data-confirm]').forEach(function (b) {
      b.addEventListener('click', function (e) { if (!confirm(b.dataset.confirm)) e.preventDefault(); });
    });

    // Bookmark star / "add to <club>" buttons (arXiv listings, everyone's bookmarks): update in place.
    function syncBookmark(form, on, club) {
      var box = form.closest('.bm-controls');
      var forms = box ? box.querySelectorAll('form') : [form];
      Array.prototype.forEach.call(forms, function (f) {
        var b = f.querySelector('button');
        if (f.classList.contains('bookmark-form')) {
          f.action = on ? '/bookmarks/delete' : '/bookmarks/add';
          b.classList.toggle('on', on);
          b.setAttribute('aria-pressed', on ? 'true' : 'false');
          if (b.classList.contains('star')) { b.textContent = on ? '\u2605' : '\u2606'; b.title = on ? 'Remove bookmark' : 'Bookmark'; }
          else { b.textContent = on ? '\u2605 Bookmarked' : '\u2606 Bookmark'; }
        } else if (f.classList.contains('club-form')) {
          var inClub = on && String(club) === b.dataset.club;
          f.querySelector('input[name=club_id]').value = inClub ? '0' : b.dataset.club;
          b.classList.toggle('on', inClub);
          b.setAttribute('aria-pressed', inClub ? 'true' : 'false');
          b.textContent = (inClub ? '\u2713 ' : 'add to ') + b.dataset.name;
        }
      });
      var more = box && box.querySelector('.bm-more');
      if (more) { more.hidden = !on; }
    }
    document.querySelectorAll('form.bookmark-form, form.club-form').forEach(function (form) {
      form.addEventListener('submit', function (e) {
        e.preventDefault();
        var btn = form.querySelector('button');
        btn.disabled = true;
        post(form.action, new FormData(form)).then(function (r) { return r.json(); }).then(function (j) {
          btn.disabled = false;
          if (!j.ok) { alert(j.error || 'Could not change bookmark'); return; }
          syncBookmark(form, !!j.bookmarked, j.club_id || 0);
        }).catch(function () { btn.disabled = false; form.submit(); });
      });
    });

    // Bookmark list: [+] opens the note/tags editor in place (without JS the link reloads with ?edit=).
    document.querySelectorAll('a.bm-toggle').forEach(function (a) {
      a.addEventListener('click', function (e) {
        var box = document.getElementById(a.dataset.target);
        if (!box) return;
        e.preventDefault();
        box.hidden = !box.hidden;
        a.textContent = box.hidden ? '+' : '\u2212';
        a.setAttribute('aria-expanded', box.hidden ? 'false' : 'true');
        if (!box.hidden) { var n = box.querySelector('input[name=note]'); if (n) n.focus(); }
      });
    });

    // Copy buttons (BibTeX)
    document.querySelectorAll('[data-copy]').forEach(function (b) {
      b.addEventListener('click', function () {
        var el = document.getElementById(b.dataset.copy);
        navigator.clipboard.writeText(el.textContent).then(function () { b.textContent = 'Copied'; });
      });
    });

    var ta = document.getElementById('post-body');
    if (!ta) return;

    // BBCode toolbar
    document.querySelectorAll('.toolbar button[data-tag]').forEach(function (b) {
      b.addEventListener('click', function () {
        var t = b.dataset.tag, s = ta.selectionStart, e = ta.selectionEnd, sel = ta.value.slice(s, e), open, close;
        if (t === 'math') { open = '$'; close = '$'; }
        else if (t === 'url') { var u = prompt('Link URL', 'https://'); if (!u) return; open = '[url=' + u + ']'; close = '[/url]'; if (!sel) sel = u; }
        else if (t === 'list') { open = '[list]\n[*]'; close = '\n[/list]'; }
        else { open = '[' + t + ']'; close = '[/' + t + ']'; }
        ta.setRangeText(open + sel + close, s, e, 'end');
        ta.focus();
        schedulePreview();
      });
    });

    // Live preview (server-rendered with the same renderer as saved posts)
    var preview = document.getElementById('live-preview'), timer = null;
    function attachmentIds() {
      return Array.prototype.map.call(document.querySelectorAll('input[name="attachments[]"]'), function (i) { return i.value; });
    }
    function schedulePreview() {
      clearTimeout(timer);
      timer = setTimeout(function () {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('body', ta.value);
        if (ta.dataset.post) fd.append('post_id', ta.dataset.post);
        attachmentIds().forEach(function (id) { fd.append('attachments[]', id); });
        post('/preview', fd).then(function (r) { return r.ok ? r.text() : ''; }).then(function (html) {
          preview.hidden = !html;
          preview.innerHTML = html;
          if (window.MathJax && MathJax.typesetPromise) MathJax.typesetPromise([preview]);
        });
      }, 700);
    }
    ta.addEventListener('input', schedulePreview);

    // Attachments: upload and insert [attachment=N] (N = index in newest-first order, as phpBB)
    var list = document.getElementById('attachment-list');
    function bindInsert(b) {
      b.addEventListener('click', function () {
        var ids = attachmentIds().map(Number).sort(function (a, c) { return c - a; });
        var idx = ids.indexOf(Number(b.dataset.insert));
        ta.setRangeText('[attachment=' + idx + ']' + b.dataset.name + '[/attachment]', ta.selectionStart, ta.selectionEnd, 'end');
        schedulePreview();
      });
    }
    function bindRemove(b) {
      b.addEventListener('click', function () { b.closest('li').remove(); schedulePreview(); });
    }
    list.querySelectorAll('button[data-insert]').forEach(bindInsert);
    list.querySelectorAll('button[data-remove]').forEach(bindRemove);
    var file = document.getElementById('attachment-file'), status = document.getElementById('upload-status');
    function upload(f) {
      if (attachmentIds().length >= Number(file.dataset.max || 5)) {
        status.textContent = 'At most ' + (file.dataset.max || 5) + ' attachments per post.';
        return Promise.resolve();
      }
      var fd = new FormData();
      fd.append('_csrf', csrf);
      fd.append('file', f, f.name || 'pasted-image.png');
      status.textContent = 'Uploading ' + (f.name || 'image') + '…';
      return post(file.dataset.upload, fd).then(function (r) { return r.json(); }).then(function (j) {
        if (!j.ok) { status.textContent = j.error; return; }
        status.textContent = '';
        // The new attachment becomes index 0 (newest first), so shift existing [attachment=N] tags, as phpBB does.
        var start = ta.selectionStart, end = ta.selectionEnd, before = ta.value.length;
        ta.value = ta.value.replace(/\[attachment=(\d+)\]/g, function (m, n) { return '[attachment=' + (Number(n) + 1) + ']'; });
        var shift = ta.value.length - before;
        ta.setSelectionRange(start + shift, end + shift);
        var li = document.createElement('li');
        var hidden = document.createElement('input');
        hidden.type = 'hidden'; hidden.name = 'attachments[]'; hidden.value = j.id;
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'small-btn'; b.dataset.insert = j.id; b.dataset.name = j.filename; b.textContent = 'Insert in message';
        li.appendChild(hidden);
        li.appendChild(document.createTextNode(j.filename + ' '));
        li.appendChild(b);
        var rm = document.createElement('button');
        rm.type = 'button'; rm.className = 'small-btn'; rm.dataset.remove = ''; rm.textContent = 'Remove';
        li.appendChild(document.createTextNode(' '));
        li.appendChild(rm);
        list.appendChild(li);
        bindInsert(b);
        bindRemove(rm);
        if (j.is_image) b.click();
      }).catch(function () { status.textContent = 'Upload failed'; });
    }
    function uploadAll(files) {
      var chain = Promise.resolve();
      Array.prototype.forEach.call(files, function (f) { chain = chain.then(function () { return upload(f); }); });
      return chain;
    }
    file.multiple = true;
    file.addEventListener('change', function () {
      if (!file.files.length) return;
      uploadAll(file.files).then(function () { file.value = ''; });
    });
    // Drag-and-drop files onto the message box, or paste an image (e.g. a screenshot) into it.
    ta.addEventListener('dragover', function (e) {
      if (e.dataTransfer && Array.prototype.indexOf.call(e.dataTransfer.types, 'Files') >= 0) { e.preventDefault(); ta.classList.add('drop-target'); }
    });
    ta.addEventListener('dragleave', function () { ta.classList.remove('drop-target'); });
    ta.addEventListener('drop', function (e) {
      ta.classList.remove('drop-target');
      if (e.dataTransfer && e.dataTransfer.files.length) { e.preventDefault(); ta.focus(); uploadAll(e.dataTransfer.files); }
    });
    ta.addEventListener('paste', function (e) {
      var files = e.clipboardData ? Array.prototype.filter.call(e.clipboardData.files, function (f) { return /^image\//.test(f.type); }) : [];
      if (files.length) { e.preventDefault(); uploadAll(files); }
    });
  });
})();
