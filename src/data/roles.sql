ALTER TABLE members ADD COLUMN role TEXT NOT NULL DEFAULT 'editor' CHECK(role IN ('viewer','editor'));
ALTER TABLE invites ADD COLUMN role TEXT NOT NULL DEFAULT 'viewer' CHECK(role IN ('viewer','editor'));
PRAGMA user_version=2;
