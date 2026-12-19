-- Sanctum Notes - initial schema (idempotent).

CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE,
    email TEXT NOT NULL UNIQUE,
    display_name TEXT NOT NULL DEFAULT '',
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'member' CHECK (role IN ('admin','member')),
    account_type TEXT NOT NULL DEFAULT 'human' CHECK (account_type IN ('human','agent')),
    status TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','disabled')),
    must_change_password INTEGER NOT NULL DEFAULT 0,
    timezone TEXT NOT NULL DEFAULT 'UTC',
    skin_slug TEXT DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS api_keys (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    key_prefix TEXT NOT NULL,
    key_hash TEXT NOT NULL UNIQUE,
    key_kind TEXT NOT NULL DEFAULT 'standard' CHECK (key_kind IN ('standard','companion_bridge')),
    scopes_json TEXT NOT NULL DEFAULT '[]',
    last_used_at TEXT DEFAULT NULL,
    revoked_at TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS notebooks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    owner_user_id INTEGER NOT NULL REFERENCES users(id),
    slug TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    icon TEXT NOT NULL DEFAULT '',
    color_token TEXT NOT NULL DEFAULT 'note-1',
    is_default INTEGER NOT NULL DEFAULT 0,
    is_daily INTEGER NOT NULL DEFAULT 0,
    sort_order INTEGER NOT NULL DEFAULT 0,
    archived_at TEXT DEFAULT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS notes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    notebook_id INTEGER NOT NULL REFERENCES notebooks(id),
    slug TEXT NOT NULL,
    title TEXT NOT NULL,
    body_md TEXT NOT NULL DEFAULT '',
    note_type TEXT NOT NULL DEFAULT 'note' CHECK (note_type IN ('note','daily','clipping','template')),
    daily_date TEXT DEFAULT NULL,
    is_pinned INTEGER NOT NULL DEFAULT 0,
    is_archived INTEGER NOT NULL DEFAULT 0,
    trashed_at TEXT DEFAULT NULL,
    version INTEGER NOT NULL DEFAULT 1,
    source_type TEXT NOT NULL DEFAULT 'human' CHECK (source_type IN ('human','agent','omi','web_clip','import','api')),
    source_ref TEXT DEFAULT NULL,
    source_url TEXT DEFAULT NULL,
    share_token TEXT DEFAULT NULL UNIQUE,
    share_expires_at TEXT DEFAULT NULL,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    updated_by_user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_notes_daily_date
    ON notes(daily_date) WHERE daily_date IS NOT NULL AND trashed_at IS NULL;
CREATE INDEX IF NOT EXISTS idx_notes_notebook_pinned_updated
    ON notes(notebook_id, is_pinned, updated_at);

CREATE TABLE IF NOT EXISTS note_revisions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    note_id INTEGER NOT NULL REFERENCES notes(id) ON DELETE CASCADE,
    version INTEGER NOT NULL,
    title TEXT NOT NULL,
    body_md TEXT NOT NULL DEFAULT '',
    change_summary TEXT NOT NULL DEFAULT '',
    source_type TEXT NOT NULL DEFAULT 'human',
    source_ref TEXT DEFAULT NULL,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS note_links (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_note_id INTEGER NOT NULL REFERENCES notes(id) ON DELETE CASCADE,
    target_note_id INTEGER DEFAULT NULL REFERENCES notes(id) ON DELETE SET NULL,
    target_title TEXT NOT NULL,
    normalized_target TEXT NOT NULL,
    link_text TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_note_links_source ON note_links(source_note_id);
CREATE INDEX IF NOT EXISTS idx_note_links_target ON note_links(target_note_id);
CREATE INDEX IF NOT EXISTS idx_note_links_normalized ON note_links(normalized_target);

CREATE TABLE IF NOT EXISTS note_tags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    note_id INTEGER NOT NULL REFERENCES notes(id) ON DELETE CASCADE,
    tag TEXT NOT NULL,
    normalized_tag TEXT NOT NULL,
    created_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_note_tags_note_tag ON note_tags(note_id, normalized_tag);
CREATE INDEX IF NOT EXISTS idx_note_tags_normalized ON note_tags(normalized_tag);

CREATE VIRTUAL TABLE IF NOT EXISTS notes_fts USING fts5(
    note_id UNINDEXED,
    title,
    body_md,
    tags_text,
    tokenize = 'unicode61 remove_diacritics 2'
);

CREATE TABLE IF NOT EXISTS note_attachments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    note_id INTEGER NOT NULL REFERENCES notes(id) ON DELETE CASCADE,
    uploaded_by_user_id INTEGER NOT NULL REFERENCES users(id),
    file_name TEXT NOT NULL,
    stored_name TEXT NOT NULL UNIQUE,
    mime_type TEXT NOT NULL,
    size_bytes INTEGER NOT NULL,
    sha256 TEXT NOT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS note_templates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug TEXT NOT NULL UNIQUE,
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    body_md TEXT NOT NULL DEFAULT '',
    default_notebook_id INTEGER DEFAULT NULL REFERENCES notebooks(id) ON DELETE SET NULL,
    is_daily_default INTEGER NOT NULL DEFAULT 0,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS agent_policies (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    agent_user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    notebook_id INTEGER DEFAULT NULL REFERENCES notebooks(id) ON DELETE CASCADE,
    level TEXT NOT NULL DEFAULT 'inbox_capture'
        CHECK (level IN ('search_snippets_only','read_full','inbox_capture','append_and_create','full_manage')),
    max_captures_per_hour INTEGER NOT NULL DEFAULT 60,
    allow_public_share INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS idx_agent_policies_agent_notebook
    ON agent_policies(agent_user_id, COALESCE(notebook_id, 0));

CREATE TABLE IF NOT EXISTS proposals (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    proposal_type TEXT NOT NULL CHECK (proposal_type IN ('capture','append','patch','summarize')),
    status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','accepted','dismissed','withdrawn')),
    target_note_id INTEGER DEFAULT NULL REFERENCES notes(id) ON DELETE SET NULL,
    target_notebook_id INTEGER DEFAULT NULL REFERENCES notebooks(id) ON DELETE SET NULL,
    base_version INTEGER DEFAULT NULL,
    proposed_title TEXT NOT NULL DEFAULT '',
    proposed_body_md TEXT NOT NULL DEFAULT '',
    rationale TEXT NOT NULL DEFAULT '',
    suggested_tags_json TEXT NOT NULL DEFAULT '[]',
    source_type TEXT NOT NULL DEFAULT 'agent',
    source_ref TEXT DEFAULT NULL,
    source_url TEXT DEFAULT NULL,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    reviewed_by_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    review_note TEXT NOT NULL DEFAULT '',
    applied_note_id INTEGER DEFAULT NULL REFERENCES notes(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    reviewed_at TEXT DEFAULT NULL
);

CREATE TABLE IF NOT EXISTS outbox_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER NOT NULL,
    payload_json TEXT NOT NULL DEFAULT '{}',
    actor_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    acked_at TEXT DEFAULT NULL,
    acked_by_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS webhooks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    url TEXT NOT NULL,
    secret TEXT NOT NULL,
    events_json TEXT NOT NULL DEFAULT '["*"]',
    is_active INTEGER NOT NULL DEFAULT 1,
    last_status_code INTEGER DEFAULT NULL,
    last_delivered_at TEXT DEFAULT NULL,
    last_error TEXT DEFAULT NULL,
    created_by_user_id INTEGER NOT NULL REFERENCES users(id),
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    actor_user_id INTEGER DEFAULT NULL REFERENCES users(id) ON DELETE SET NULL,
    action TEXT NOT NULL,
    entity_type TEXT NOT NULL,
    entity_id INTEGER DEFAULT NULL,
    details_json TEXT NOT NULL DEFAULT '{}',
    ip_address TEXT DEFAULT NULL,
    created_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS app_settings (
    key TEXT PRIMARY KEY,
    value TEXT,
    updated_at TEXT NOT NULL
);
