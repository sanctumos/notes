// Sanctum Notes - Workspace & Daily Note UI controller (zero dependencies, ES module).

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

function csrfToken() {
  const m = $('meta[name="csrf-token"]');
  return m ? m.getAttribute('content') || '' : '';
}

function esc(s) {
  return String(s ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

function toast(msg, isError = false) {
  const stack = $('#note-toasts');
  if (!stack) { return; }
  const el = document.createElement('div');
  el.className = 'note-toast mb-2';
  el.setAttribute('role', isError ? 'alert' : 'status');
  el.textContent = msg;
  stack.appendChild(el);
  setTimeout(() => el.remove(), isError ? 5000 : 2800);
}

async function apiFetch(url, { method = 'GET', body = null, formData = null } = {}) {
  const headers = { Accept: 'application/json' };
  if (method !== 'GET') { headers['X-CSRF-Token'] = csrfToken(); }
  let payload = null;
  if (formData) {
    payload = formData;
  } else if (body !== null) {
    headers['Content-Type'] = 'application/json';
    payload = JSON.stringify(body);
  }
  const res = await fetch(url, { method, headers, credentials: 'same-origin', body: payload });
  let json = null;
  try { json = await res.json(); } catch { json = null; }
  if (!res.ok || !json || json.success === false) {
    const err = new Error((json && json.error) || `HTTP ${res.status}`);
    err.status = res.status;
    err.code = json && json.error_object ? json.error_object.code : null;
    err.payload = json;
    throw err;
  }
  return json.data || json;
}

function countWords(text) {
  const t = String(text || '').trim();
  return t ? t.split(/\s+/).length : 0;
}

function autoResize(ta) {
  if (!ta || ta.hidden) { return; }
  ta.style.height = 'auto';
  ta.style.height = Math.max(360, ta.scrollHeight + 12) + 'px';
}

function init() {
  const ws = $('#note-workspace');
  const daily = $('#note-daily-page');
  const root = ws || daily;
  if (!root) { return; }

  const state = {
    isDaily: Boolean(daily),
    dailyDate: daily ? daily.dataset.dailyDate : null,
    noteId: root.dataset.noteId ? Number(root.dataset.noteId) : null,
    version: root.dataset.noteVersion ? Number(root.dataset.noteVersion) : null,
    title: root.dataset.noteTitle || '',
    notebookId: root.dataset.noteNotebookId ? Number(root.dataset.noteNotebookId) : null,
    pinned: root.dataset.notePinned === '1',
    trashed: root.dataset.noteTrashed === '1',
    isNew: root.dataset.isNew === '1',
    mode: root.dataset.mode || 'write',
    dirty: false,
    saving: false,
    saveTimer: null,
    conflictNote: null,
  };

  function syncActiveContext() {
    if (state.noteId) {
      window.NotesActiveNote = { id: state.noteId, title: state.title, notebook_id: state.notebookId };
    } else {
      window.NotesActiveNote = null;
    }
    if (window.NotesShell && typeof window.NotesShell.setContext === 'function') {
      window.NotesShell.setContext({
        note_id: state.noteId,
        note_version: state.version,
        notebook_id: state.notebookId,
      });
    }
    const drawer = $('#note-drawer');
    if (drawer) {
      ['backlinks', 'history'].forEach((k) => {
        const tab = drawer.querySelector(`[role="tab"][data-tab="${k}"]`);
        if (tab) {
          if (state.noteId) { tab.removeAttribute('aria-disabled'); }
          else { tab.setAttribute('aria-disabled', 'true'); }
        }
      });
    }
    $$('[data-open-drawer="backlinks"], [data-open-drawer="history"]').forEach((b) => {
      b.disabled = !state.noteId;
    });
  }
  syncActiveContext();

  // Rail collapse toggle
  if (ws) {
    try {
      if (localStorage.getItem('note.rail') === 'collapsed') { ws.setAttribute('data-rail', 'collapsed'); }
    } catch {}
    const toggleRail = () => {
      const next = ws.getAttribute('data-rail') === 'collapsed' ? '' : 'collapsed';
      if (next) { ws.setAttribute('data-rail', 'collapsed'); } else { ws.removeAttribute('data-rail'); }
      try { localStorage.setItem('note.rail', next); } catch {}
    };
    const btnRail = $('#btn-toggle-rail');
    if (btnRail) { btnRail.addEventListener('click', toggleRail); }
    document.addEventListener('keydown', (e) => {
      if (e.key === '[' && !e.metaKey && !e.ctrlKey && !e.altKey) {
        const tag = (document.activeElement || {}).tagName || '';
        if (!/^(INPUT|TEXTAREA|SELECT)$/.test(tag)) { toggleRail(); e.preventDefault(); }
      }
    });
  }

  // New notebook inline form
  const nbForm = $('#new-notebook-form');
  if (nbForm) {
    nbForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const input = $('#new-notebook-name');
      const name = input ? input.value.trim() : '';
      if (!name) { return; }
      try {
        const d = await apiFetch('/api/create-notebook.php', { method: 'POST', body: { name } });
        toast('Notebook created.');
        window.location.href = '/admin/index.php?notebook=' + encodeURIComponent(d.notebook.id) + '&pane=list';
      } catch (err) {
        toast(err.message, true);
      }
    });
  }

  // Template picker
  const tplPicker = $('#template-picker');
  if (tplPicker) {
    tplPicker.addEventListener('change', async () => {
      const tid = Number(tplPicker.value);
      if (!tid) { return; }
      try {
        const d = await apiFetch('/api/apply-template.php', { method: 'POST', body: { template_id: tid } });
        window.location.href = '/admin/index.php?note=' + encodeURIComponent(d.note.id) + '&pane=editor';
      } catch (err) {
        toast(err.message, true);
        tplPicker.value = '';
      }
    });
  }

  // Note list client-side filter
  const listFilter = $('#note-list-filter');
  if (listFilter) {
    listFilter.addEventListener('input', () => {
      const q = listFilter.value.trim().toLowerCase();
      $$('#note-list-rows .note-row').forEach((row) => {
        const hay = row.dataset.rowSearch || '';
        row.hidden = q !== '' && !hay.includes(q);
      });
    });
  }

  // Editor elements
  const titleEl = $('#note-title');
  const bodyEl = $('#note-body');
  const previewEl = $('#note-preview');
  const statusEl = $('#note-status');
  const wcEl = $('#note-word-count');
  const nbSelect = $('#note-notebook-select');
  const conflictBanner = $('#note-conflict-banner');

  function setStatus(text) {
    if (statusEl) { statusEl.textContent = text; }
  }

  function updateRowTitle(title, body) {
    if (!state.noteId) { return; }
    const row = $(`.note-row[data-row-note-id="${state.noteId}"]`);
    if (!row) { return; }
    const tEl = row.querySelector('.note-row__title');
    if (tEl) {
      const clean = (title || '').trim();
      tEl.textContent = (state.pinned ? '★ ' : '') + (clean || 'Untitled');
      tEl.classList.toggle('note-row__title--untitled', !clean);
    }
    row.dataset.rowSearch = ((title || '') + ' ' + (body || '').slice(0, 120)).toLowerCase();
  }

  async function saveNote({ force = false } = {}) {
    if (state.saving || state.trashed || !bodyEl) { return; }
    clearTimeout(state.saveTimer);
    state.saveTimer = null;
    const title = titleEl ? titleEl.value : state.title;
    const bodyMd = bodyEl.value;
    const notebookId = nbSelect ? Number(nbSelect.value) : state.notebookId;

    if (!state.noteId && !state.isDaily && title.trim() === '' && bodyMd.trim() === '') {
      return;
    }

    state.saving = true;
    setStatus('Saving…');
    try {
      if (!state.noteId) {
        if (state.isDaily) {
          const created = await apiFetch('/api/daily-note.php?date=' + encodeURIComponent(state.dailyDate) + '&create=1');
          if (!created.note) { throw new Error('Could not create daily note.'); }
          state.noteId = created.note.id;
          state.version = created.note.version;
          state.notebookId = created.note.notebook_id;
          const upd = await apiFetch('/api/update-note.php', {
            method: 'POST',
            body: { id: state.noteId, body_md: bodyMd, expected_version: state.version },
          });
          state.version = upd.note.version;
          state.title = upd.note.title;
          state.dirty = false;
          setStatus('Saved · v' + state.version);
          const dayDot = $(`.note-daily-day[href$="${state.dailyDate}"]`);
          if (dayDot) { dayDot.setAttribute('data-has-note', '1'); }
          syncActiveContext();
        } else {
          const created = await apiFetch('/api/create-note.php', {
            method: 'POST',
            body: { title, body_md: bodyMd, notebook_id: notebookId || undefined },
          });
          state.noteId = created.note.id;
          state.version = created.note.version;
          state.title = created.note.title;
          state.notebookId = created.note.notebook_id;
          state.isNew = false;
          state.dirty = false;
          setStatus('Saved · v' + state.version);
          syncActiveContext();
          const url = new URL(window.location.href);
          url.searchParams.delete('new');
          url.searchParams.delete('wikilink');
          url.searchParams.set('note', String(state.noteId));
          url.searchParams.set('pane', 'editor');
          window.history.replaceState({}, '', url.toString());
          ['#btn-pin-note', '#btn-share-menu', '#btn-attach-file'].forEach((s) => {
            const b = $(s); if (b) { b.disabled = false; }
          });
          const exp = $('#btn-export-md');
          if (exp) { exp.href = '/api/export-markdown.php?note_id=' + state.noteId + '&format=md'; }
        }
      } else {
        const payload = { id: state.noteId, title, body_md: bodyMd };
        if (nbSelect && notebookId) { payload.notebook_id = notebookId; }
        if (!force && state.version) { payload.expected_version = state.version; }
        const upd = await apiFetch('/api/update-note.php', { method: 'POST', body: payload });
        state.version = upd.note.version;
        state.title = upd.note.title;
        state.notebookId = upd.note.notebook_id;
        state.dirty = false;
        state.conflictNote = null;
        if (conflictBanner) { conflictBanner.hidden = true; }
        setStatus('Saved · v' + state.version);
        updateRowTitle(state.title, bodyMd);
        syncActiveContext();
      }
    } catch (err) {
      if (err.status === 409 && err.payload && err.payload.current_note) {
        state.conflictNote = err.payload.current_note;
        if (conflictBanner) { conflictBanner.hidden = false; }
        setStatus('Conflict — save paused');
      } else {
        setStatus('Save failed');
        toast(err.message, true);
      }
    } finally {
      state.saving = false;
    }
  }

  function scheduleSave() {
    state.dirty = true;
    setStatus('Unsaved…');
    if (wcEl && bodyEl) { wcEl.textContent = countWords(bodyEl.value) + ' words'; }
    clearTimeout(state.saveTimer);
    state.saveTimer = setTimeout(() => saveNote(), 900);
  }

  if (titleEl && titleEl.type === 'text') {
    titleEl.addEventListener('input', scheduleSave);
  }
  if (bodyEl) {
    autoResize(bodyEl);
    bodyEl.addEventListener('input', () => { autoResize(bodyEl); scheduleSave(); });
  }
  if (nbSelect) {
    nbSelect.addEventListener('change', () => saveNote());
  }
  const btnSaveNow = $('#btn-save-now');
  if (btnSaveNow) { btnSaveNow.addEventListener('click', () => saveNote()); }

  // Conflict banner buttons
  const btnReload = $('#btn-conflict-reload');
  if (btnReload) {
    btnReload.addEventListener('click', () => {
      if (!state.conflictNote) { window.location.reload(); return; }
      if (titleEl) { titleEl.value = state.conflictNote.title || ''; }
      if (bodyEl) { bodyEl.value = state.conflictNote.body_md || ''; autoResize(bodyEl); }
      state.version = state.conflictNote.version;
      state.title = state.conflictNote.title || '';
      state.dirty = false;
      state.conflictNote = null;
      if (conflictBanner) { conflictBanner.hidden = true; }
      setStatus('Reloaded · v' + state.version);
      syncActiveContext();
    });
  }
  const btnOverwrite = $('#btn-conflict-overwrite');
  if (btnOverwrite) {
    btnOverwrite.addEventListener('click', () => {
      if (state.conflictNote) { state.version = state.conflictNote.version; }
      saveNote({ force: false });
    });
  }

  // Write | Preview toggle (no Split in v1)
  async function setMode(next) {
    if (!bodyEl || !previewEl) { return; }
    state.mode = next;
    root.dataset.mode = next;
    $$('[data-mode-btn]').forEach((b) => {
      const on = b.dataset.modeBtn === next;
      b.classList.toggle('active', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    if (next === 'preview') {
      bodyEl.hidden = true;
      previewEl.hidden = false;
      previewEl.innerHTML = '<p class="note-muted">Rendering preview…</p>';
      try {
        const d = await apiFetch('/api/render-markdown.php', {
          method: 'POST',
          body: { body_md: bodyEl.value, note_id: state.noteId },
        });
        previewEl.innerHTML = d.html || '<p class="note-muted">Nothing to preview yet.</p>';
      } catch (err) {
        previewEl.innerHTML = '<p class="text-danger">' + esc(err.message) + '</p>';
      }
    } else {
      previewEl.hidden = true;
      bodyEl.hidden = false;
      autoResize(bodyEl);
      bodyEl.focus();
    }
  }
  $$('[data-mode-btn]').forEach((b) => b.addEventListener('click', () => setMode(b.dataset.modeBtn)));

  // Pin / Trash / Restore / Delete forever
  const btnPin = $('#btn-pin-note');
  if (btnPin) {
    btnPin.addEventListener('click', async () => {
      if (!state.noteId) { return; }
      try {
        const d = await apiFetch('/api/update-note.php', {
          method: 'POST',
          body: { id: state.noteId, is_pinned: !state.pinned, expected_version: state.version || undefined },
        });
        state.pinned = Boolean(d.note.is_pinned);
        state.version = d.note.version;
        btnPin.setAttribute('aria-pressed', state.pinned ? 'true' : 'false');
        btnPin.textContent = state.pinned ? '★ Pinned' : '☆ Pin';
        updateRowTitle(state.title, bodyEl ? bodyEl.value : '');
        toast(state.pinned ? 'Note pinned.' : 'Note unpinned.');
      } catch (err) { toast(err.message, true); }
    });
  }

  const btnTrash = $('#btn-trash-note');
  if (btnTrash) {
    btnTrash.addEventListener('click', async () => {
      if (!state.noteId) { return; }
      try {
        await apiFetch('/api/delete-note.php', { method: 'POST', body: { id: state.noteId } });
        toast('Moved to Trash.');
        window.location.href = '/admin/index.php?pane=list';
      } catch (err) { toast(err.message, true); }
    });
  }

  const restoreHandler = async () => {
    if (!state.noteId) { return; }
    try {
      await apiFetch('/api/restore-note.php', { method: 'POST', body: { id: state.noteId } });
      toast('Note restored.');
      window.location.href = '/admin/index.php?note=' + state.noteId + '&pane=editor';
    } catch (err) { toast(err.message, true); }
  };
  ['#btn-restore-note', '#btn-restore-note-menu'].forEach((s) => {
    const b = $(s); if (b) { b.addEventListener('click', restoreHandler); }
  });

  const btnDelForever = $('#btn-delete-forever');
  if (btnDelForever) {
    btnDelForever.addEventListener('click', async () => {
      if (!state.noteId || !window.confirm('Delete this note permanently? This cannot be undone.')) { return; }
      try {
        await apiFetch('/api/delete-note.php', { method: 'POST', body: { id: state.noteId, forever: true } });
        toast('Note deleted permanently.');
        window.location.href = '/admin/index.php?view=trash&pane=list';
      } catch (err) { toast(err.message, true); }
    });
  }

  // Share popover
  const btnEnableShare = $('#btn-enable-share');
  const btnRevokeShare = $('#btn-revoke-share');
  const btnCopyShare = $('#btn-copy-share');
  if (btnEnableShare) {
    btnEnableShare.addEventListener('click', async () => {
      if (!state.noteId) { return; }
      const allowMd = Boolean($('#share-allow-md') && $('#share-allow-md').checked);
      try {
        const d = await apiFetch('/api/share-note.php', {
          method: 'POST',
          body: { note_id: state.noteId, allow_md: allowMd },
        });
        const fullUrl = window.location.origin + d.share.share_url;
        const inp = $('#share-link-input'); if (inp) { inp.value = fullUrl; }
        const open = $('#share-open-link'); if (open) { open.href = d.share.share_url; }
        $('#share-enabled-box').hidden = false;
        $('#share-disabled-box').hidden = true;
        const menu = $('#btn-share-menu'); if (menu) { menu.textContent = 'Shared'; }
        toast('Share link created.');
      } catch (err) { toast(err.message, true); }
    });
  }
  if (btnRevokeShare) {
    btnRevokeShare.addEventListener('click', async () => {
      if (!state.noteId) { return; }
      try {
        await apiFetch('/api/revoke-share.php', { method: 'POST', body: { note_id: state.noteId } });
        $('#share-enabled-box').hidden = true;
        $('#share-disabled-box').hidden = false;
        const menu = $('#btn-share-menu'); if (menu) { menu.textContent = 'Share'; }
        toast('Share link revoked.');
      } catch (err) { toast(err.message, true); }
    });
  }
  if (btnCopyShare) {
    btnCopyShare.addEventListener('click', async () => {
      const inp = $('#share-link-input');
      if (!inp) { return; }
      const val = inp.value.startsWith('http') ? inp.value : window.location.origin + inp.value;
      try { await navigator.clipboard.writeText(val); toast('Link copied.'); }
      catch { inp.select(); document.execCommand('copy'); toast('Link copied.'); }
    });
  }

  // Attachment upload (button + drag-drop + paste)
  async function uploadFile(file) {
    if (!state.noteId) { toast('Save the note before attaching files.', true); return; }
    const fd = new FormData();
    fd.append('note_id', String(state.noteId));
    fd.append('file', file);
    setStatus('Uploading…');
    try {
      const d = await apiFetch('/api/upload-attachment.php', { method: 'POST', formData: fd });
      const md = d.attachment.markdown;
      if (bodyEl) {
        const start = bodyEl.selectionStart || bodyEl.value.length;
        const end = bodyEl.selectionEnd || bodyEl.value.length;
        bodyEl.value = bodyEl.value.slice(0, start) + '\n' + md + '\n' + bodyEl.value.slice(end);
        autoResize(bodyEl);
        await saveNote();
      }
      toast('Attachment uploaded.');
    } catch (err) {
      setStatus('Upload failed');
      toast(err.message, true);
    }
  }
  const btnAttach = $('#btn-attach-file');
  const fileInput = $('#note-file-input');
  if (btnAttach && fileInput) {
    btnAttach.addEventListener('click', () => fileInput.click());
    fileInput.addEventListener('change', () => {
      if (fileInput.files && fileInput.files[0]) { uploadFile(fileInput.files[0]); fileInput.value = ''; }
    });
  }
  if (bodyEl) {
    bodyEl.addEventListener('dragover', (e) => { if (e.dataTransfer && e.dataTransfer.types.includes('Files')) { e.preventDefault(); } });
    bodyEl.addEventListener('drop', (e) => {
      if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
        e.preventDefault();
        uploadFile(e.dataTransfer.files[0]);
      }
    });
    bodyEl.addEventListener('paste', (e) => {
      const items = e.clipboardData && e.clipboardData.items ? Array.from(e.clipboardData.items) : [];
      const img = items.find((it) => it.kind === 'file' && it.type.startsWith('image/'));
      if (img) {
        const f = img.getAsFile();
        if (f) { e.preventDefault(); uploadFile(f); }
      }
    });
  }

  // Daily Quick-Append
  const appendForm = $('#daily-append-form');
  if (appendForm && state.isDaily) {
    appendForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const inp = $('#daily-append-input');
      const ts = Boolean($('#daily-append-ts') && $('#daily-append-ts').checked);
      const content = inp ? inp.value.trim() : '';
      if (!content) { return; }
      try {
        const d = await apiFetch('/api/daily-append.php', {
          method: 'POST',
          body: { content, date: state.dailyDate, with_timestamp: ts },
        });
        state.noteId = d.note.id;
        state.version = d.note.version;
        state.title = d.note.title;
        if (bodyEl) { bodyEl.value = d.note.body_md; autoResize(bodyEl); }
        if (wcEl) { wcEl.textContent = countWords(d.note.body_md) + ' words'; }
        if (inp) { inp.value = ''; }
        setStatus('Appended · v' + state.version);
        const dayDot = $(`.note-daily-day[href$="${state.dailyDate}"]`);
        if (dayDot) { dayDot.setAttribute('data-has-note', '1'); }
        syncActiveContext();
        toast('Appended to ' + state.dailyDate + '.');
      } catch (err) { toast(err.message, true); }
    });
  }

  // Drawer tabs: Backlinks & History lazy load
  async function loadBacklinks() {
    const panel = $('#note-drawer-panel-backlinks');
    if (!panel || !state.noteId) { return; }
    panel.innerHTML = '<p class="note-drawer__empty">Loading backlinks…</p>';
    try {
      const d = await apiFetch('/api/backlinks.php?note_id=' + state.noteId);
      let html = '';
      if ((d.incoming || []).length === 0) {
        html += '<p class="note-drawer__empty">No notes link here yet. Type <code>[[</code> in any note to link to it.</p>';
      } else {
        html += '<h3 class="h6 mb-2">Linked references (' + d.incoming.length + ')</h3>';
        d.incoming.forEach((it) => {
          html += `<a class="note-drawer-item" href="/admin/index.php?note=${it.note_id}&amp;pane=editor">
            <strong>${esc(it.title || 'Untitled')}</strong>
            ${it.snippet ? `<div class="note-drawer-item__meta mt-1">${esc(it.snippet)}</div>` : ''}
          </a>`;
        });
      }
      if ((d.unresolved || []).length > 0) {
        html += '<h3 class="h6 mt-3 mb-2">Unresolved links</h3>';
        d.unresolved.forEach((u) => {
          const target = u.target_title || u.link_text || '';
          html += `<a class="note-drawer-item" href="/admin/index.php?wikilink=${encodeURIComponent(target)}&amp;pane=editor">
            <span class="note-wikilink is-unresolved">[[${esc(target)}]]</span>
            <span class="note-drawer-item__meta ms-1">Create</span>
          </a>`;
        });
      }
      panel.innerHTML = html;
      const cnt = $('#note-backlinks-count');
      if (cnt) { const n = (d.incoming || []).length; cnt.textContent = n + ' backlink' + (n === 1 ? '' : 's'); }
    } catch (err) {
      panel.innerHTML = '<p class="text-danger">' + esc(err.message) + '</p>';
    }
  }

  async function loadHistory() {
    const panel = $('#note-drawer-panel-history');
    if (!panel || !state.noteId) { return; }
    panel.innerHTML = '<p class="note-drawer__empty">Loading history…</p>';
    try {
      const d = await apiFetch('/api/list-note-revisions.php?note_id=' + state.noteId + '&limit=50');
      const revs = d.revisions || [];
      if (revs.length === 0) {
        panel.innerHTML = '<p class="note-drawer__empty">No saved revisions yet.</p>';
        return;
      }
      let html = '';
      revs.forEach((r) => {
        const isCurrent = Number(r.version) === Number(state.version);
        html += `<div class="note-drawer-item">
          <div class="d-flex justify-content-between align-items-center gap-2">
            <strong>v${esc(r.version)}</strong>
            <span class="note-drawer-item__meta">${esc(r.created_at || '')}</span>
          </div>
          ${r.change_summary ? `<div class="note-drawer-item__meta">${esc(r.change_summary)}</div>` : ''}
          <div class="mt-2 d-flex gap-2">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-rev-diff="${esc(r.version)}">Diff</button>
            ${isCurrent ? '<span class="note-status-pill">Current</span>' : `<button type="button" class="btn btn-sm btn-outline-primary" data-rev-restore="${esc(r.version)}">Restore</button>`}
          </div>
          <div class="mt-2" data-rev-diff-box="${esc(r.version)}" hidden></div>
        </div>`;
      });
      panel.innerHTML = html;
      $$('[data-rev-diff]', panel).forEach((btn) => {
        btn.addEventListener('click', async () => {
          const v = Number(btn.dataset.revDiff);
          const box = $(`[data-rev-diff-box="${v}"]`, panel);
          if (!box) { return; }
          if (!box.hidden) { box.hidden = true; return; }
          box.hidden = false;
          box.innerHTML = '<span class="note-muted small">Loading diff…</span>';
          try {
            const dd = await apiFetch(`/api/diff-note-revisions.php?note_id=${state.noteId}&from_version=${v}&to_version=${state.version}`);
            const ops = (dd.diff && dd.diff.ops) || [];
            if (ops.length === 0) { box.innerHTML = '<span class="note-muted small">No differences from current.</span>'; return; }
            box.innerHTML = '<div class="note-diff">' + ops.slice(0, 120).map((o) =>
              `<span class="note-diff__line" data-op="${esc(o.op)}">${esc(o.text)}</span>`
            ).join('') + '</div>';
          } catch (err) { box.innerHTML = '<span class="text-danger small">' + esc(err.message) + '</span>'; }
        });
      });
      $$('[data-rev-restore]', panel).forEach((btn) => {
        btn.addEventListener('click', async () => {
          const v = Number(btn.dataset.revRestore);
          if (!window.confirm(`Restore version v${v}? A new revision will be saved.`)) { return; }
          try {
            await apiFetch('/api/restore-note-revision.php', {
              method: 'POST',
              body: { note_id: state.noteId, version: v, expected_version: state.version || undefined },
            });
            toast('Restored v' + v + '.');
            window.location.reload();
          } catch (err) { toast(err.message, true); }
        });
      });
    } catch (err) {
      panel.innerHTML = '<p class="text-danger">' + esc(err.message) + '</p>';
    }
  }

  $$('[data-open-drawer]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const tab = btn.dataset.openDrawer;
      if (window.NotesShell) { window.NotesShell.openDrawer(tab); }
      if (tab === 'backlinks') { loadBacklinks(); }
      if (tab === 'history') { loadHistory(); }
    });
  });

  const drawer = $('#note-drawer');
  if (drawer) {
    drawer.addEventListener('click', (e) => {
      const t = e.target.closest('[role="tab"]');
      if (!t || t.getAttribute('aria-disabled') === 'true') { return; }
      if (t.dataset.tab === 'backlinks') { loadBacklinks(); }
      if (t.dataset.tab === 'history') { loadHistory(); }
    });
  }

  // Command Palette (Cmd/Ctrl+K)
  const cmdkModal = $('#cmdk-modal');
  const cmdkInput = $('#cmdk-input');
  const cmdkResults = $('#cmdk-results');
  const defaultCmdkHtml = cmdkResults ? cmdkResults.innerHTML : '';
  let cmdkTimer = null;

  function openCmdk() {
    if (!cmdkModal || !window.bootstrap) { return; }
    window.bootstrap.Modal.getOrCreateInstance(cmdkModal).show();
  }
  if (cmdkModal) {
    cmdkModal.addEventListener('shown.bs.modal', () => { if (cmdkInput) { cmdkInput.focus(); cmdkInput.select(); } });
  }
  if (cmdkInput && cmdkResults) {
    cmdkInput.addEventListener('input', () => {
      const q = cmdkInput.value.trim();
      clearTimeout(cmdkTimer);
      if (!q) { cmdkResults.innerHTML = defaultCmdkHtml; return; }
      cmdkTimer = setTimeout(async () => {
        try {
          const d = await apiFetch('/api/search.php?q=' + encodeURIComponent(q) + '&limit=20');
          const items = d.items || [];
          if (items.length === 0) {
            cmdkResults.innerHTML = `<a class="note-cmdk-item" href="/admin/index.php?wikilink=${encodeURIComponent(q)}&amp;pane=editor" role="option"><strong>＋ Create "${esc(q)}"</strong><span class="note-muted small">No matching notes found</span></a>`;
            return;
          }
          cmdkResults.innerHTML = items.map((it) => `
            <a class="note-cmdk-item" href="/admin/index.php?note=${it.id}&amp;pane=editor" role="option">
              <strong>${esc(it.title || 'Untitled')}</strong>
              ${it.snippet ? `<span class="note-muted small">${it.snippet}</span>` : ''}
            </a>
          `).join('');
        } catch (err) {
          cmdkResults.innerHTML = `<div class="p-3 text-danger small">${esc(err.message)}</div>`;
        }
      }, 200);
    });
    cmdkInput.addEventListener('keydown', (e) => {
      if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp' && e.key !== 'Enter') { return; }
      const opts = $$('.note-cmdk-item', cmdkResults);
      if (opts.length === 0) { return; }
      const idx = opts.findIndex((o) => o.getAttribute('aria-selected') === 'true');
      if (e.key === 'Enter') {
        e.preventDefault();
        (opts[idx >= 0 ? idx : 0]).click();
        return;
      }
      e.preventDefault();
      const next = e.key === 'ArrowDown' ? (idx + 1) % opts.length : (idx <= 0 ? opts.length - 1 : idx - 1);
      opts.forEach((o, i) => o.setAttribute('aria-selected', i === next ? 'true' : 'false'));
      opts[next].scrollIntoView({ block: 'nearest' });
    });
  }

  // Global shortcuts: Cmd/Ctrl+K (palette), Cmd/Ctrl+S (save)
  document.addEventListener('keydown', (e) => {
    if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      openCmdk();
    } else if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 's') {
      if (bodyEl) { e.preventDefault(); saveNote(); }
    }
  });
}

if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
