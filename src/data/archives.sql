ALTER TABLE users ADD COLUMN phantom INTEGER NOT NULL DEFAULT 0;

-- Portable IDs are copied into other boards. SQLite row IDs stay local.
ALTER TABLE lanes ADD COLUMN archive_id TEXT;
ALTER TABLE cards ADD COLUMN archive_id TEXT;
ALTER TABLE comments ADD COLUMN archive_id TEXT;
ALTER TABLE pictures ADD COLUMN archive_id TEXT;
UPDATE lanes SET archive_id=lower(hex(randomblob(16)));
UPDATE cards SET archive_id=lower(hex(randomblob(16)));
UPDATE comments SET archive_id=lower(hex(randomblob(16)));
UPDATE pictures SET archive_id=lower(hex(randomblob(16)));
CREATE UNIQUE INDEX lane_identity ON lanes(board,archive_id);
CREATE INDEX card_identity ON cards(archive_id);
CREATE INDEX comment_identity ON comments(archive_id);
CREATE INDEX picture_identity ON pictures(archive_id);

CREATE TRIGGER lane_identity_insert AFTER INSERT ON lanes WHEN new.archive_id IS NULL
BEGIN UPDATE lanes SET archive_id=lower(hex(randomblob(16))) WHERE id=new.id; END;
CREATE TRIGGER card_identity_insert AFTER INSERT ON cards WHEN new.archive_id IS NULL
BEGIN UPDATE cards SET archive_id=lower(hex(randomblob(16))) WHERE id=new.id; END;
CREATE TRIGGER comment_identity_insert AFTER INSERT ON comments WHEN new.archive_id IS NULL
BEGIN UPDATE comments SET archive_id=lower(hex(randomblob(16))) WHERE id=new.id; END;
CREATE TRIGGER picture_identity_insert AFTER INSERT ON pictures WHEN new.archive_id IS NULL
BEGIN UPDATE pictures SET archive_id=lower(hex(randomblob(16))) WHERE id=new.id; END;
PRAGMA user_version=6;
