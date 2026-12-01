CREATE TABLE cases (case_id TEXT PRIMARY KEY, source_id TEXT, host TEXT NOT NULL, latest_version INTEGER, status TEXT);
CREATE TABLE index_errors (case_id TEXT PRIMARY KEY, reason TEXT NOT NULL);
INSERT INTO cases VALUES ('stale-index', 'synthetic-current', 'current.example.test', 1, 'sent');
INSERT INTO index_errors VALUES ('broken-index', 'Synthetic private diagnostic');
