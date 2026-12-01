CREATE TABLE metadata (key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE finding (
    finding_id TEXT PRIMARY KEY, host TEXT NOT NULL, group_key TEXT NOT NULL, status TEXT NOT NULL,
    source_date TEXT NOT NULL, owner TEXT, claim_key TEXT, case_id TEXT, version INTEGER, draft_id TEXT,
    updated_at TEXT NOT NULL, data TEXT NOT NULL
);
CREATE TABLE event (id INTEGER PRIMARY KEY, at TEXT NOT NULL, group_key TEXT, kind TEXT NOT NULL, owner TEXT, data TEXT NOT NULL);
INSERT INTO metadata VALUES ('all_source_rows_in_range', '2'), ('open_source_rows', '1'), ('baseline_drafts', '1');
INSERT INTO finding (finding_id, host, group_key, status, source_date, updated_at, data) VALUES
    ('synthetic-open', 'open.example.test', 'host:open.example.test', 'queued', '2026-10-20', '2026-10-21T00:00:00Z', '{}'),
    ('synthetic-missing', 'orphan.example.test', 'host:orphan.example.test', 'drafted', '2026-10-19', '2026-10-21T00:00:00Z', '{"draft_ids":["synthetic-draft"]}');
INSERT INTO event VALUES (1, '2026-10-21T00:00:00Z', NULL, 'initial_snapshot', NULL, '{}');
