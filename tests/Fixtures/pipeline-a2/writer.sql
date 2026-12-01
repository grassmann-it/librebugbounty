CREATE TABLE writer_queue (
    case_id TEXT PRIMARY KEY, account TEXT NOT NULL, operator_key TEXT NOT NULL,
    handoff_sha256 TEXT NOT NULL, state TEXT NOT NULL, updated_at TEXT NOT NULL, claim_token TEXT
);
INSERT INTO writer_queue VALUES ('lead', 'test', 'synthetic-operator', 'not-a-hash', 'writer_started',
    '2026-10-21T01:00:00Z', 'synthetic-field-to-ignore');
