CREATE TABLE pictures (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    card INTEGER NOT NULL REFERENCES cards(id) ON DELETE CASCADE,
    comment INTEGER REFERENCES comments(id) ON DELETE CASCADE,
    mime TEXT NOT NULL,
    content BLOB NOT NULL
);
CREATE INDEX pictures_card ON pictures(card,comment);
CREATE INDEX pictures_comment ON pictures(comment);
PRAGMA user_version=4;
