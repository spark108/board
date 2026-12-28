ALTER TABLE members ADD COLUMN can_invite INTEGER NOT NULL DEFAULT 0 CHECK(can_invite IN (0,1));
ALTER TABLE invites ADD COLUMN creator INTEGER REFERENCES users(id);
UPDATE invites SET creator=(SELECT owner FROM boards WHERE boards.id=invites.board);
PRAGMA user_version=3;
