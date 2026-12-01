CREATE TABLE requests (
    id TEXT PRIMARY KEY, domain TEXT NOT NULL, operation TEXT NOT NULL, fingerprint TEXT NOT NULL,
    reserved INTEGER NOT NULL, charged INTEGER, cost_evidence TEXT, created_at TEXT NOT NULL
);
CREATE TABLE hunter_domains (host TEXT PRIMARY KEY, operator TEXT NOT NULL);
INSERT INTO requests VALUES ('synthetic-budget', 'lead.example.test', 'email_verifier',
    'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', 100, NULL,
    'synthetic-field-to-ignore', '2026-10-21T00:00:00Z');
INSERT INTO hunter_domains VALUES ('lead.example.test', 'lead.example.test');
