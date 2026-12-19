// Sanctum Notes - Inbox, Agents & Import/Export UI controller (ES module).

const $ = (sel, root = document) => root.querySelector(sel);
const $$ = (sel, root = document) => Array.from(root.querySelectorAll(sel));

function csrfToken() {
  const m = $('meta[name="csrf-token"]');
  return m ? m.getAttribute('content') || '' : '';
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
  if (formData) { payload = formData; }
  else if (body !== null) { headers['Content-Type'] = 'application/json'; payload = JSON.stringify(body); }
  const res = await fetch(url, { method, headers, credentials: 'same-origin', body: payload });
  let json = null;
  try { json = await res.json(); } catch { json = null; }
  if (!res.ok || !json || json.success === false) {
    const err = new Error((json && json.error) || `HTTP ${res.status}`);
    err.status = res.status;
    err.payload = json;
    throw err;
  }
  return json.data || json;
}

async function refreshBadges() {
  try {
    const d = await apiFetch('/api/inbox-count.php');
    const total = Number(d.pending ?? d.total ?? d.count ?? 0);
    $$('[data-inbox-badge]').forEach((b) => {
      if (total > 0) { b.textContent = String(total); b.hidden = false; }
      else { b.textContent = ''; b.hidden = true; }
    });
    const cap = $('#tab-count-captures');
    if (cap && typeof d.captures === 'number') { cap.textContent = String(d.captures); }
    const ed = $('#tab-count-edits');
    if (ed && typeof d.edits === 'number') { ed.textContent = String(d.edits); }
  } catch {}
}

function initInbox() {
  const page = $('#note-inbox-page');
  if (!page) { return; }

  function removeCard(id) {
    const card = $(`[data-proposal-id="${id}"]`, page);
    if (card) { card.remove(); }
    refreshBadges();
  }

  // One-by-one Accept
  page.addEventListener('click', async (e) => {
    const acc = e.target.closest('[data-action-accept]');
    if (acc) {
      const id = Number(acc.dataset.actionAccept);
      const nbSel = $(`[data-accept-notebook="${id}"]`, page);
      const body = { id };
      if (nbSel && nbSel.value) { body.notebook_id = Number(nbSel.value); }
      if (acc.dataset.expectedVersion) { body.expected_version = Number(acc.dataset.expectedVersion); }
      acc.disabled = true;
      try {
        await apiFetch('/api/accept-proposal.php', { method: 'POST', body });
        toast('Accepted.');
        removeCard(id);
      } catch (err) {
        acc.disabled = false;
        if (err.status === 409) {
          toast('Note changed since this proposal was made. Reload or use Edit & accept.', true);
        } else {
          toast(err.message, true);
        }
      }
      return;
    }

    // One-by-one Dismiss
    const dis = e.target.closest('[data-action-dismiss]');
    if (dis) {
      const id = Number(dis.dataset.actionDismiss);
      dis.disabled = true;
      try {
        await apiFetch('/api/dismiss-proposal.php', { method: 'POST', body: { id } });
        toast('Dismissed.');
        removeCard(id);
      } catch (err) {
        dis.disabled = false;
        toast(err.message, true);
      }
      return;
    }

    // Edit & accept modal open
    const ed = e.target.closest('[data-action-edit]');
    if (ed) {
      $('#pe-id').value = ed.dataset.actionEdit;
      $('#pe-title').value = ed.dataset.editTitle || '';
      $('#pe-body').value = ed.dataset.editBody || '';
      $('#pe-expected-version').value = ed.dataset.editBase || '';
      $('#pe-note').value = '';
      const modal = $('#proposal-edit-modal');
      if (modal && window.bootstrap) { window.bootstrap.Modal.getOrCreateInstance(modal).show(); }
    }
  });

  // Edit & accept submit
  const editForm = $('#proposal-edit-form');
  if (editForm) {
    editForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const id = Number($('#pe-id').value);
      const body = {
        id,
        title: $('#pe-title').value,
        body_md: $('#pe-body').value,
        review_note: $('#pe-note').value,
      };
      const nbSel = $(`[data-accept-notebook="${id}"]`, page);
      if (nbSel && nbSel.value) { body.notebook_id = Number(nbSel.value); }
      const ev = $('#pe-expected-version').value;
      if (ev) { body.expected_version = Number(ev); }
      try {
        await apiFetch('/api/accept-proposal.php', { method: 'POST', body });
        const modal = $('#proposal-edit-modal');
        if (modal && window.bootstrap) { window.bootstrap.Modal.getOrCreateInstance(modal).hide(); }
        toast('Edited and accepted.');
        removeCard(id);
      } catch (err) {
        toast(err.message, true);
      }
    });
  }

  // Two-step Bulk Dismiss (capture cards ONLY)
  const bar = $('#inbox-bulk-bar');
  if (bar) {
    const btnStart = $('#btn-bulk-start');
    const btnAll = $('#btn-bulk-all');
    const btnReview = $('#btn-bulk-review');
    const btnConfirm = $('#btn-bulk-confirm');
    const btnCancel = $('#btn-bulk-cancel');
    const selCount = $('#bulk-selected-count');
    const confCount = $('#bulk-confirm-count');

    const checkedIds = () => $$('.note-bulk-check:checked', page).map((c) => Number(c.value));

    function setStep(step) {
      bar.dataset.step = step;
      $$('[data-bulk-msg]', bar).forEach((m) => { m.hidden = m.dataset.bulkMsg !== step; });
      const selecting = step === 'select' || step === 'confirm';
      $$('[data-bulk-check-wrap]', page).forEach((w) => { w.hidden = !selecting; });
      const idleRow = $('#inbox-bulk-idle-row');
      if (idleRow) { idleRow.hidden = step !== 'idle'; }
      btnStart.hidden = step !== 'idle';
      btnAll.hidden = step !== 'select';
      btnReview.hidden = step !== 'select';
      btnConfirm.hidden = step !== 'confirm';
      btnCancel.hidden = step === 'idle';
      if (step === 'idle') {
        $$('.note-bulk-check', page).forEach((c) => { c.checked = false; });
      }
      const n = checkedIds().length;
      if (selCount) { selCount.textContent = String(n); }
      if (confCount) { confCount.textContent = String(n); }
      btnReview.disabled = n === 0;
    }

    btnStart.addEventListener('click', () => setStep('select'));
    btnCancel.addEventListener('click', () => setStep('idle'));
    btnAll.addEventListener('click', () => {
      const boxes = $$('.note-bulk-check', page);
      const allOn = boxes.every((c) => c.checked);
      boxes.forEach((c) => { c.checked = !allOn; });
      setStep('select');
    });
    page.addEventListener('change', (e) => {
      if (e.target.classList.contains('note-bulk-check')) { setStep('select'); }
    });
    btnReview.addEventListener('click', () => {
      if (checkedIds().length > 0) { setStep('confirm'); }
    });
    btnConfirm.addEventListener('click', async () => {
      const ids = checkedIds();
      if (ids.length === 0) { setStep('idle'); return; }
      btnConfirm.disabled = true;
      try {
        await apiFetch('/api/bulk-dismiss-captures.php', { method: 'POST', body: { ids } });
        ids.forEach((id) => removeCard(id));
        toast(`Dismissed ${ids.length} capture(s).`);
        setStep('idle');
      } catch (err) {
        toast(err.message, true);
      } finally {
        btnConfirm.disabled = false;
      }
    });
  }
}

function initAgents() {
  const page = $('#note-agents-page');
  if (!page) { return; }

  const createForm = $('#create-agent-form');
  if (createForm) {
    createForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const fd = new FormData(createForm);
      try {
        await apiFetch('/api/create-user.php', {
          method: 'POST',
          body: {
            username: fd.get('username'),
            display_name: fd.get('display_name'),
            email: fd.get('email'),
            account_type: 'agent',
            role: 'member',
          },
        });
        toast('Agent created.');
        window.location.reload();
      } catch (err) { toast(err.message, true); }
    });
  }

  $$('[data-policy-form]', page).forEach((form) => {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const aid = Number(form.dataset.policyForm);
      const level = form.querySelector(`input[name="level_${aid}"]:checked`)?.value;
      const maxCap = Number(form.querySelector('input[name="max_captures_per_hour"]')?.value || 60);
      const allowShare = Boolean(form.querySelector('input[name="allow_public_share"]')?.checked);
      try {
        await apiFetch('/api/set-agent-policy.php', {
          method: 'POST',
          body: {
            agent_user_id: aid,
            level,
            max_captures_per_hour: maxCap,
            allow_public_share: allowShare,
          },
        });
        toast('Policy saved.');
        window.location.reload();
      } catch (err) { toast(err.message, true); }
    });
  });

  $$('[data-override-form]', page).forEach((form) => {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const aid = Number(form.dataset.overrideForm);
      const fd = new FormData(form);
      try {
        await apiFetch('/api/set-agent-policy.php', {
          method: 'POST',
          body: {
            agent_user_id: aid,
            notebook_id: Number(fd.get('notebook_id')),
            level: fd.get('level'),
          },
        });
        toast('Notebook override added.');
        window.location.reload();
      } catch (err) { toast(err.message, true); }
    });
  });

  page.addEventListener('click', async (e) => {
    const del = e.target.closest('[data-delete-override]');
    if (del) {
      try {
        await apiFetch('/api/delete-agent-policy.php', {
          method: 'POST',
          body: { agent_user_id: Number(del.dataset.deleteOverride), notebook_id: Number(del.dataset.notebookId) },
        });
        toast('Override removed.');
        window.location.reload();
      } catch (err) { toast(err.message, true); }
      return;
    }

    const rev = e.target.closest('[data-revoke-key]');
    if (rev) {
      if (!window.confirm('Revoke this API key? Agents using it will immediately lose access.')) { return; }
      try {
        await apiFetch('/api/revoke-api-key.php', { method: 'POST', body: { id: Number(rev.dataset.revokeKey) } });
        toast('Key revoked.');
        window.location.reload();
      } catch (err) { toast(err.message, true); }
      return;
    }

    const copy = e.target.closest('[data-copy-minted]');
    if (copy) {
      const inp = $(`[data-minted-value="${copy.dataset.copyMinted}"]`, page);
      if (inp) {
        try { await navigator.clipboard.writeText(inp.value); toast('API key copied.'); }
        catch { inp.select(); document.execCommand('copy'); toast('API key copied.'); }
      }
    }
  });

  $$('[data-mint-key-form]', page).forEach((form) => {
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const aid = Number(form.dataset.mintKeyForm);
      const fd = new FormData(form);
      try {
        const d = await apiFetch('/api/create-api-key.php', {
          method: 'POST',
          body: { user_id: aid, name: fd.get('name'), key_kind: fd.get('key_kind') },
        });
        const box = $(`[data-minted-box="${aid}"]`, page);
        const inp = $(`[data-minted-value="${aid}"]`, page);
        const rawKey = d.api_key && typeof d.api_key === 'object' ? d.api_key.api_key : d.api_key;
        if (inp) { inp.value = rawKey || ''; }
        if (box) { box.hidden = false; }
        form.reset();
        toast('API key minted.');
      } catch (err) { toast(err.message, true); }
    });
  });
}

function initImportExport() {
  const form = $('#import-md-form');
  if (!form) { return; }
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const btn = $('#btn-import-run');
    const out = $('#import-result');
    const fd = new FormData(form);
    btn.disabled = true;
    try {
      const d = await apiFetch('/api/import-markdown.php', { method: 'POST', formData: fd });
      const created = (d.result && d.result.imported_count) ?? d.imported ?? d.created_count ?? (d.notes ? d.notes.length : 0);
      if (out) {
        out.textContent = `Import complete: ${created} note(s) imported.`;
        out.hidden = false;
      }
      form.reset();
      toast('Import complete.');
    } catch (err) {
      toast(err.message, true);
    } finally {
      btn.disabled = false;
    }
  });
}

function init() {
  initInbox();
  initAgents();
  initImportExport();
}

if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', init); } else { init(); }
