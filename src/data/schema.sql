CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    subject TEXT NOT NULL UNIQUE,
    telegram_id TEXT UNIQUE,
    name TEXT NOT NULL,
    username TEXT,
    photo TEXT
);
CREATE TABLE IF NOT EXISTS boards (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    public INTEGER NOT NULL DEFAULT 0,
    owner INTEGER NOT NULL REFERENCES users(id)
);
CREATE TABLE IF NOT EXISTS members (
    board INTEGER NOT NULL REFERENCES boards(id) ON DELETE CASCADE,
    user INTEGER NOT NULL REFERENCES users(id),
    PRIMARY KEY (board, user)
);
CREATE INDEX IF NOT EXISTS member_boards ON members(user);
CREATE TABLE IF NOT EXISTS favorites (
    board INTEGER NOT NULL REFERENCES boards(id) ON DELETE CASCADE,
    user INTEGER NOT NULL REFERENCES users(id),
    PRIMARY KEY (board, user)
);
CREATE TABLE IF NOT EXISTS invites (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    board INTEGER NOT NULL REFERENCES boards(id) ON DELETE CASCADE,
    recipient INTEGER REFERENCES users(id),
    token_hash TEXT UNIQUE,
    expires INTEGER NOT NULL,
    UNIQUE (board, recipient),
    CHECK ((recipient IS NULL) != (token_hash IS NULL))
);
CREATE TABLE IF NOT EXISTS lanes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    board INTEGER NOT NULL REFERENCES boards(id) ON DELETE CASCADE,
    name TEXT NOT NULL,
    color TEXT NOT NULL,
    position INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS board_lanes ON lanes(board, position);
CREATE TABLE IF NOT EXISTS cards (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    lane INTEGER NOT NULL REFERENCES lanes(id) ON DELETE CASCADE,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    label TEXT NOT NULL DEFAULT '',
    cover TEXT NOT NULL DEFAULT '',
    due TEXT,
    assignee INTEGER REFERENCES users(id),
    position INTEGER NOT NULL,
    version INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS lane_cards ON cards(lane, position);
CREATE TABLE IF NOT EXISTS comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    card INTEGER NOT NULL REFERENCES cards(id) ON DELETE CASCADE,
    author INTEGER NOT NULL REFERENCES users(id),
    body TEXT NOT NULL,
    created INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS card_comments ON comments(card, id);
PRAGMA user_version=1;
