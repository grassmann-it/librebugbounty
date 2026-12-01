CREATE TABLE task (key TEXT PRIMARY KEY, owner TEXT, state TEXT, updated_at TEXT);
CREATE TABLE resource (host TEXT PRIMARY KEY, task_key TEXT);
INSERT INTO task VALUES ('synthetic-operator', 'synthetic-worker', 'active', '2026-01-01T00:00:00Z');
INSERT INTO resource VALUES ('busy.example.test', 'synthetic-operator'), ('alias.example.test', 'synthetic-operator');
