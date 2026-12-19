// Sanctum Notes - boots the companion chat in the drawer's companion tab AND on /admin/companion.php.
// Talks to /companion-bridge/api/v1/{threads,messages}.php with the browser session (+ CSRF); it never sees a key.
import { createMessageView, escapeText } from '/assets/vendor/sanctum-companion-shell/js/chat/message-view.js';

const API = '/companion-bridge/api/v1/';
const POLL_MS = 2500;
const MAX_BYTES = 16384;

function csrf() {
  const m = document.querySelector('meta[name="csrf-token"]');
  return m ? m.getAttribute('content') : '';
}

async function api(path, { method = 'GET', body = null, params = null } = {}) {
  let url = API + path;
  if (params) { url += '?' + new URLSearchParams(params).toString(); }
  const headers = { Accept: 'application/json' };
  if (body) { headers['Content-Type'] = 'application/json'; }
  if (method !== 'GET') { headers['X-CSRF-Token'] = csrf(); }
  const res = await fetch(url, { method, headers, credentials: 'same-origin', body: body ? JSON.stringify(body) : null });
  let data = null;
  try { data = await res.json(); } catch (e) { data = null; }
  if (!res.ok || !data || data.success === false) {
    const err = new Error((data && data.error) || ('HTTP ' + res.status));
    err.status = res.status;
    throw err;
  }
  return data.data || {};
}

/** The context handed to the companion: the open note (window.NotesActiveNote) and any text selection. */
export function currentContext() {
  const out = {};
  const active = window.NotesActiveNote || null;
  let main = {};
  try { main = JSON.parse((document.getElementById('note-main') || {}).getAttribute('data-companion-context') || '{}') || {}; } catch (e) { main = {}; }
  const id = (active && (active.id || active.note_id)) || main.note_id || null;
  if (id) {
    out.note_id = Number(id);
    if (active && (active.title || active.note_title)) { out.note_title = active.title || active.note_title; }
  }
  let sel = (active && (active.selection_text || active.selection)) || '';
  if (!sel) {
    const ta = document.getElementById('note-body');
    if (ta && typeof ta.selectionStart === 'number' && ta.selectionEnd > ta.selectionStart) {
      sel = ta.value.slice(ta.selectionStart, ta.selectionEnd);
    } else if (window.getSelection) {
      sel = String(window.getSelection() || '');
    }
  }
  if (sel && sel.trim()) { out.selection_text = sel.slice(0, 4000); }
  if (main.page) { out.page = main.page; }
  return out;
}

export function createCompanionChat(mount, { name = 'Archivist', mode = 'page' } = {}) {
  mount.innerHTML = `
    <div class="companion-shell companion-shell--${mode}">
      <div class="companion-toolbar"><span class="companion-brand">${escapeText(name)}</span>
        <button type="button" data-companion-new>New conversation</button></div>
      <div class="companion-status" role="status" aria-live="polite"></div>
      <div class="companion-messages" role="log" aria-relevant="additions" aria-label="Conversation with ${escapeText(name)}"></div>
      <form class="companion-composer">
        <div class="companion-context sanctum-hidden"><label><input type="checkbox" checked data-companion-ctx>
          <span data-companion-ctx-label></span></label></div>
        <label class="visually-hidden" for="companion-input-${mode}">Message</label>
        <textarea id="companion-input-${mode}" rows="1" maxlength="${MAX_BYTES}" placeholder="Message ${escapeText(name)}…"></textarea>
        <button type="submit" disabled>Send</button>
      </form>
    </div>`;
  const statusEl = mount.querySelector('.companion-status');
  const messagesEl = mount.querySelector('.companion-messages');
  const form = mount.querySelector('form');
  const input = form.querySelector('textarea');
  const send = form.querySelector('button[type="submit"]');
  const ctxBox = mount.querySelector('.companion-context');
  const ctxCheck = mount.querySelector('[data-companion-ctx]');
  const view = createMessageView({ messagesEl, useMarkdown: true });
  const state = { threadId: null, lastId: 0, timer: null, waiting: false, seen: new Set(), failures: 0 };

  function status(text, cls) { statusEl.textContent = text || ''; statusEl.className = 'companion-status' + (cls ? ' ' + cls : ''); }

  function refreshContext() {
    const c = currentContext();
    const label = ctxBox.querySelector('[data-companion-ctx-label]');
    if (c.note_id) {
      label.textContent = 'Include open note' + (c.note_title ? ': ' + c.note_title : '') + (c.selection_text ? ' + selection' : '');
      ctxBox.classList.remove('sanctum-hidden');
    } else {
      ctxBox.classList.add('sanctum-hidden');
    }
    return c;
  }

  function render(m) {
    if (state.seen.has(m.id)) { return; }
    state.seen.add(m.id);
    state.lastId = Math.max(state.lastId, m.id);
    const el = view.append({ role: m.direction === 'in' ? 'user' : 'assistant', text: m.body, id: m.id });
    if (m.direction === 'in' && m.note) {
      const chip = document.createElement('span');
      chip.className = 'companion-msg-chip';
      chip.textContent = '◆ ' + (m.note.title || ('Note #' + m.note.id)) + (m.has_selection ? ' · selection' : '');
      el.appendChild(chip);
    }
    if (m.direction === 'out') { state.waiting = false; status(''); }
  }

  async function poll() {
    clearTimeout(state.timer);
    state.timer = null;
    if (!state.threadId || document.hidden) { schedule(); return; }
    try {
      const d = await api('messages.php', { params: { thread_id: state.threadId, after_id: String(state.lastId) } });
      state.failures = 0;
      (d.messages || []).forEach(render);
      if (state.waiting) { status(name + ' is thinking…', 'is-busy'); }
    } catch (e) {
      state.failures++;
      status('Connection problem — retrying…', 'is-offline');
    }
    schedule();
  }
  function schedule() {
    const base = state.waiting ? POLL_MS : 8000;
    state.timer = setTimeout(poll, Math.min(30000, base * (1 + state.failures)));
  }

  async function load() {
    try {
      const t = await api('threads.php');
      if ((t.threads || []).length) {
        state.threadId = t.threads[0].id;
        const d = await api('messages.php', { params: { thread_id: state.threadId } });
        (d.messages || []).forEach(render);
      } else {
        view.append({ role: 'system', text: 'Ask ' + name + ' about this note, or anything in your notebooks.' });
      }
      send.disabled = input.value.trim() === '';
      refreshContext();
      schedule();
    } catch (e) {
      status(e.status === 503 ? name + ' is not enabled yet.' : 'Could not reach ' + name + '.', 'is-offline');
    }
  }

  input.addEventListener('input', () => { send.disabled = input.value.trim() === ''; });
  input.addEventListener('focus', refreshContext);
  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && (e.metaKey || e.ctrlKey)) { e.preventDefault(); form.requestSubmit(); }
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const text = input.value.trim();
    if (!text) { return; }
    if (new Blob([text]).size > MAX_BYTES) { status('Message is too long (max 16 KB).', 'is-offline'); return; }
    send.disabled = true;
    const body = { body: text };
    if (state.threadId) { body.thread_id = state.threadId; }
    const ctx = refreshContext();
    if (ctxCheck.checked && (ctx.note_id || ctx.selection_text)) { body.context = ctx; } else { body.context = { page: ctx.page }; }
    try {
      const d = await api('messages.php', { method: 'POST', body });
      state.threadId = d.thread_id;
      input.value = '';
      state.waiting = true;
      render(d.message);
      status(name + ' is thinking…', 'is-busy');
      schedule();
    } catch (err) {
      status(err.message || 'Send failed.', 'is-offline');
      send.disabled = false;
    }
  });
  mount.querySelector('[data-companion-new]').addEventListener('click', async () => {
    try {
      const d = await api('threads.php', { method: 'POST', body: {} });
      state.threadId = d.thread.id; state.lastId = 0; state.seen.clear(); state.waiting = false;
      view.clear(); status('');
    } catch (err) { status(err.message, 'is-offline'); }
  });
  document.addEventListener('visibilitychange', () => { if (!document.hidden && state.threadId) { poll(); } });
  load();
  return { state, poll };
}

function boot() {
  const bodyEl = document.body;
  const page = document.getElementById('companion-app');
  const make = (el, mode) => {
    if (!el || el.dataset.companionBooted === '1') { return; }
    el.dataset.companionBooted = '1';
    if (el.getAttribute('data-companion-enabled') === '0') {
      el.innerHTML = '<p class="companion-offline">' + escapeText(el.getAttribute('data-companion-name') || 'The companion') + ' is not connected yet.</p>';
      return;
    }
    createCompanionChat(el, { name: el.getAttribute('data-companion-name') || 'Archivist', mode });
  };
  if (page) { make(page, 'page'); }

  // Drawer tab: only off the standalone page (which already is the full chat).
  const bubble = document.querySelector('.note-companion-bubble');
  const panel = bodyEl.getAttribute('data-note-page') === 'companion' ? null : document.querySelector('#note-drawer [data-panel="archivist"]');
  if (panel && bubble) {
    const host = document.createElement('div');
    host.className = 'companion-drawer-mount';
    host.setAttribute('data-companion-enabled', bubble.getAttribute('data-companion-enabled') || '1');
    host.setAttribute('data-companion-name', bubble.getAttribute('data-companion-name') || 'Archivist');
    panel.replaceChildren(host);
    make(host, 'drawer');
  }
  if (bubble) {
    bubble.addEventListener('click', () => {
      if (window.NotesShell && typeof window.NotesShell.openDrawer === 'function') { window.NotesShell.openDrawer('archivist'); }
      else { window.location.href = '/admin/companion.php'; }
    });
    // §10: the floating bubble hides whenever a drawer or modal is open (CSS does it; keep it out of the a11y tree too).
    const sync = () => { bubble.hidden = bodyEl.getAttribute('data-note-overlay') === 'open'; };
    new MutationObserver(sync).observe(bodyEl, { attributes: true, attributeFilter: ['data-note-overlay'] });
    sync();
  }
}

if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
