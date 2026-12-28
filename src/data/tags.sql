CREATE TABLE default_tags (
    name TEXT PRIMARY KEY,
    name_key TEXT NOT NULL UNIQUE,
    color TEXT NOT NULL
);
INSERT INTO default_tags VALUES
    ('Дизайн','дизайн','#8652c9'),
    ('Разработка','разработка','#3672cb'),
    ('Маркетинг','маркетинг','#cb5c29'),
    ('Контент','контент','#c54e80'),
    ('Аналитика','аналитика','#14846b'),
    ('Команда','команда','#a77500'),
    ('Исследование','исследование','#505d7e');

CREATE TABLE tags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    board INTEGER NOT NULL REFERENCES boards(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    name_key TEXT NOT NULL,
    color TEXT NOT NULL,
    archive_id TEXT NOT NULL DEFAULT (lower(hex(randomblob(16)))),
    UNIQUE (board,name_key),
    UNIQUE (board,archive_id)
);
CREATE TABLE card_tags (
    card INTEGER NOT NULL REFERENCES cards(id) ON DELETE CASCADE,
    tag INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
    PRIMARY KEY (card,tag)
);
CREATE INDEX tags_cards ON card_tags(tag,card);

INSERT INTO tags(board,name,name_key,color)
    SELECT b.id,t.name,t.name_key,t.color FROM boards b CROSS JOIN default_tags t ORDER BY b.id,t.rowid;
INSERT INTO card_tags(card,tag)
    SELECT c.id,t.id FROM cards c JOIN lanes l ON l.id=c.lane JOIN tags t ON t.board=l.board AND t.name=c.label;
ALTER TABLE cards DROP COLUMN label;
PRAGMA user_version=7;
