<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class Boards
{
    public const COLORS = ['slate','blue','orange','green','violet','pink'];
    public readonly Tags $tags;

    public function __construct(private Database $db) { $this->tags = new Tags($db); }

    private function accessible(int $user, ?int $id = null): array
    {
        $sql = 'SELECT b.*, m.role, m.can_invite, m.user IS NOT NULL AS member, f.user IS NOT NULL AS favorite
                FROM boards b
                LEFT JOIN members m ON m.board=b.id AND m.user=?
                LEFT JOIN favorites f ON f.board=b.id AND f.user=?
                WHERE (m.user IS NOT NULL OR b.public=1)';
        if ($id === null) {
            return $this->db->all($sql.' ORDER BY favorite DESC, member DESC, b.id DESC', $user, $user);
        }
        return $this->db->one($sql.' AND b.id=?', $user, $user, $id) ?? throw new HttpException(404);
    }

    public function index(int $user): array
    {
        return [
            'boards' => $this->accessible($user),
            'invitations' => $this->db->all('SELECT i.id, i.role, b.name, u.name AS sender FROM invites i
                JOIN boards b ON b.id=i.board JOIN users u ON u.id=i.creator
                WHERE i.recipient=? AND i.expires>? ORDER BY i.id DESC', $user, time()),
        ];
    }

    public function requireOwner(int $user, int $id): array
    {
        $board = $this->accessible($user, $id);
        if ($board['owner'] !== $user) {
            throw new HttpException(403, 'Импорт и экспорт доступны владельцу доски.');
        }
        return $board;
    }

    public function create(int $user, array $data, bool $withDefaults = true): int
    {
        $this->db->run('INSERT INTO boards(owner,name,public) VALUES(?,?,?)',
            $user, Input::text($data, 'name', 80), Input::visibility($data));
        $id = $this->db->id();
        $this->db->run('INSERT INTO members(board,user) VALUES(?,?)', $id, $user);
        if (!$withDefaults) return $id;
        $this->tags->seed($id);
        foreach (['К выполнению', 'В работе', 'На проверке', 'Готово'] as $pos => $name) {
            $this->db->run('INSERT INTO lanes(board,name,color,position) VALUES(?,?,?,?)', $id, $name, self::COLORS[$pos], $pos);
        }
        return $id;
    }

    public function view(int $user, int $id): array
    {
        $board = $this->accessible($user, $id);
        $board['members'] = $this->db->all('SELECT u.id,u.name,u.photo,u.phantom,m.role,m.can_invite FROM users u JOIN members m ON m.user=u.id
            WHERE m.board=? ORDER BY u.id=? DESC, m.rowid', $id, $board['owner']);
        $board['lanes'] = $this->db->all('SELECT id,name,color FROM lanes WHERE board=? ORDER BY position,id', $id);
        $board['cards'] = $this->db->all('SELECT c.id,c.title,c.description,c.lane,c.assignee,c.position,c.version,c.due FROM cards c JOIN lanes l ON c.lane=l.id
            WHERE l.board=? ORDER BY c.position,c.id', $id);
        $board['tags'] = $this->tags->load($id,$board['cards']);
        $board['comments'] = $this->db->all('SELECT t.id,t.card,t.author,t.body,t.created,u.name,u.photo,
            CASE WHEN u.subject=\'archive:anonymous\' THEN 0 ELSE u.phantom END AS phantom FROM comments t JOIN users u ON u.id=t.author
            JOIN cards c ON c.id=t.card JOIN lanes l ON c.lane=l.id WHERE l.board=? ORDER BY t.id', $id);
        $images = $this->db->all('SELECT p.id,p.card,p.comment FROM pictures p JOIN cards c ON c.id=p.card
            JOIN lanes l ON c.lane=l.id WHERE l.board=? ORDER BY p.id', $id);
        $byParent = [];
        foreach ($images as $image) {
            $group = $image['comment'] === null ? 'cards' : 'comments';
            $byParent[$group][$image['comment'] ?? $image['card']][] = $image['id'];
        }
        foreach (['cards','comments'] as $group) {
            foreach ($board[$group] as $i=>$row) {
                $board[$group][$i]['images'] = $byParent[$group][$row['id']] ?? [];
            }
        }
        $board['invites'] = $this->db->all('SELECT i.id,i.role,i.expires,u.name,s.name AS sender FROM invites i
            JOIN users s ON s.id=i.creator LEFT JOIN users u ON u.id=i.recipient
            WHERE i.board=? AND i.expires>? AND (i.creator=? OR CAST(? AS INTEGER)=1) ORDER BY i.id DESC',
            $id, time(), $user, (int)($board['owner'] === $user));
        return $board;
    }

    public function picture(int $user, int $id, int $image): array
    {
        $this->accessible($user, $id);
        return $this->db->one('SELECT p.mime,p.content FROM pictures p JOIN cards c ON c.id=p.card
            JOIN lanes l ON c.lane=l.id WHERE l.board=? AND p.id=?', $id, $image) ?? throw new HttpException(404);
    }

    public function change(int $user, int $id, string $action, array $data): array
    {
        $b = $this->accessible($user, $id);
        if ($action === 'favorite') {
            $this->db->run($b['favorite'] ? 'DELETE FROM favorites WHERE board=? AND user=?'
                : 'INSERT INTO favorites(board,user) VALUES(?,?)', $id, $user);
            return ['ok' => true];
        }
        if (in_array($action, ['invite','link','revoke'], true)) {
            if ($b['owner'] !== $user) {
                if (!$b['can_invite'] || ($b['role'] === 'viewer' && ($data['role'] ?? '') === 'editor')) {
                    throw new HttpException(403, 'Недостаточно прав для этого приглашения.');
                }
                if ($action === 'revoke' && !$this->db->value('SELECT 1 FROM invites WHERE board=? AND id=? AND creator=?',
                    $id, Input::id($data, 'invite'), $user)) {
                    throw new HttpException(403, 'Можно отзывать только свои приглашения.');
                }
            }
            return $this->manage($user, $id, $action, $data);
        }
        if ($b['role'] !== 'editor') {
            throw new HttpException(403, 'Доска доступна только для просмотра.');
        }
        if (in_array($action, ['settings','delete-board','role','remove','delegate'], true)) {
            if ($b['owner'] !== $user) {
                throw new HttpException(403, 'Только владелец может управлять доской.');
            }
            return $this->manage($user, $id, $action, $data);
        }
        switch ($action) {
            case 'add-tag':
            case 'edit-tag':
            case 'delete-tag':
                return $this->tags->change($id,$action,$data);
            case 'add-lane':
            case 'edit-lane':
                $name = Input::text($data, 'name', 50);
                $color = Input::choice($data, 'color', self::COLORS);
                if ($action === 'add-lane') {
                    $this->db->run('INSERT INTO lanes(board,name,color,position)
                        SELECT ?,?,?,COALESCE(MAX(position),-1)+1 FROM lanes WHERE board=?', $id, $name, $color, $id);
                } else {
                    $lane = $this->lane($id, $data);
                    if (isset($data['target'])) {
                        $this->moveLane($id, $lane, Input::id($data, 'target'));
                    }
                    $this->db->run('UPDATE lanes SET name=?,color=? WHERE id=?', $name, $color, $lane);
                }
                break;
            case 'move-lane':
                $this->moveLane($id, $this->lane($id, $data), Input::id($data, 'target'));
                break;
            case 'delete-lane':
                $lane = $this->lane($id, $data);
                if ($this->db->value('SELECT COUNT(*) FROM cards WHERE lane=?', $lane)) {
                    throw new HttpException(409, 'Сначала перенесите или удалите задачи из столбца.');
                }
                $this->db->run('DELETE FROM lanes WHERE id=?', $lane);
                break;
            case 'add-card':
            case 'edit-card':
                $lane = $this->lane($id, $data);
                $fields = $this->cardFields($id, $data);
                $tags = $this->tags->selection($id,$data);
                if ($action === 'add-card') {
                    $this->db->run('INSERT INTO cards(title,description,due,assignee,lane,position)
                        VALUES(?,?,?,?,?,?)', ...[...$fields, $lane, $this->first($lane)]);
                    $cid = $this->db->id();
                    $this->tags->assign($cid,$tags);
                    Pictures::save($this->db, $cid, null, $data);
                    return ['id' => $cid];
                }
                $card = $this->card($id, $data);
                if (!isset($data['tags']) && isset($data['label']) &&
                    $this->db->value('SELECT COUNT(*) FROM card_tags WHERE card=?',$card['id'])>1) {
                    throw new HttpException(409,'У задачи несколько тегов. Обновите страницу перед редактированием.');
                }
                $position = $card['lane'] === $lane ? $card['position'] : $this->first($lane);
                $this->db->run('UPDATE cards SET title=?,description=?,due=?,assignee=?,
                    lane=?,position=?,version=version+1 WHERE id=?', ...[...$fields, $lane, $position, $card['id']]);
                $this->tags->assign($card['id'],$tags);
                Pictures::save($this->db, $card['id'], null, $data);
                break;
            case 'move':
                $card = $this->card($id, $data);
                $lane = $this->lane($id, $data);
                $ids = array_column($this->db->all('SELECT id FROM cards WHERE lane=? AND id<>? ORDER BY position,id',
                    $lane, $card['id']), 'id');
                $before = isset($data['before']) ? array_search(Input::id($data, 'before'), $ids, true) : count($ids);
                if ($before === false) {
                    throw new HttpException(409, 'Порядок карточек изменился. Повторите перенос.');
                }
                array_splice($ids, $before, 0, [$card['id']]);
                foreach ($ids as $pos => $cid) {
                    $this->db->run('UPDATE cards SET position=?,lane=?,version=version+? WHERE id=?',
                        $pos, $lane, (int)($cid === $card['id']), $cid);
                }
                break;
            case 'delete-card':
                $this->db->run('DELETE FROM cards WHERE id=?', $this->card($id, $data)['id']);
                break;
            case 'comment':
                $cid = $this->card($id, $data, false)['id'];
                $this->db->run('INSERT INTO comments(card,author,body,created) VALUES(?,?,?,?)',
                    $cid, $user, Input::text($data, 'body', 4000, !empty($data['uploads'])), time());
                Pictures::save($this->db, $cid, $this->db->id(), $data);
                break;
            default:
                throw new HttpException(404);
        }
        return ['ok'=>true];
    }

    private function lane(int $id, array $data): int
    {
        $lane = Input::id($data, 'lane');
        if (!$this->db->value('SELECT 1 FROM lanes WHERE board=? AND id=?', $id, $lane)) {
            throw new HttpException(404);
        }
        return $lane;
    }

    private function moveLane(int $board, int $lane, int $target): void
    {
        $positions = array_column($this->db->all(
            'SELECT id,position FROM lanes WHERE board=? AND id IN (?,?)', $board, $lane, $target
        ), 'position', 'id');
        if (!isset($positions[$target])) {
            throw new HttpException(409, 'Столбец назначения недоступен. Повторите перенос.');
        }
        $from = $positions[$lane];
        $to = $positions[$target];
        if ($from === $to) {
            return;
        }
        // Only shift the intervening lanes. Deleted lanes can leave gaps in position.
        $this->db->run('UPDATE lanes SET position=CASE WHEN id=? THEN ? ELSE position+? END
            WHERE board=? AND position BETWEEN ? AND ?',
            $lane, $to, $from <=> $to, $board, min($from, $to), max($from, $to));
    }

    private function card(int $id, array $data, bool $checkVersion = true): array
    {
        $card = $this->db->one('SELECT c.* FROM cards c JOIN lanes l ON c.lane=l.id
            WHERE l.board=? AND c.id=?', $id, Input::id($data, 'card')) ?? throw new HttpException(404);
        if ($checkVersion && $card['version'] !== Input::id($data, 'version')) {
            throw new HttpException(409, 'Задача уже изменена. Откройте её заново.');
        }
        return $card;
    }

    private function first(int $lane): int
    {
        return (int)$this->db->value('SELECT COALESCE(MIN(position),0)-1 FROM cards WHERE lane=?', $lane);
    }

    public function cardFields(int $id, array $data): array
    {
        $due = Input::text($data, 'due', 10, true) ?: null;
        if ($due && (!($date = \DateTimeImmutable::createFromFormat('!Y-m-d', $due)) || $date->format('Y-m-d') !== $due)) {
            throw new HttpException(422, 'Укажите дату в формате ГГГГ-ММ-ДД.');
        }
        $person = isset($data['assignee']) ? Input::id($data, 'assignee') : null;
        if ($person && !$this->db->value('SELECT 1 FROM members WHERE board=? AND user=?', $id, $person)) {
            throw new HttpException(422, 'Исполнитель должен быть участником доски.');
        }
        return [
            Input::text($data, 'title', 160), Input::text($data, 'description', 6000, true),
            $due, $person,
        ];
    }

    private function manage(int $user, int $id, string $action, array $data): array
    {
        $expires = time()+7*86400;
        if (in_array($action, ['role','link','invite'], true)) {
            $role = Input::choice($data, 'role', ['viewer','editor']);
        }
        switch ($action) {
            case 'settings':
                $this->db->run('UPDATE boards SET name=?, public=? WHERE id=?',
                    Input::text($data, 'name', 80), Input::visibility($data), $id);
                break;
            case 'delete-board':
                $this->db->run('DELETE FROM boards WHERE id=?', $id);
                break;
            case 'delegate':
                $person = Input::id($data, 'user');
                if ($person === $user || !is_bool($data['allow'] ?? null)) {
                    throw new HttpException(422, 'Неверные параметры доступа.');
                }
                $this->db->run('UPDATE members SET can_invite=? WHERE board=? AND user=?', (int)$data['allow'], $id, $person);
                if (!$data['allow']) {
                    $this->db->run('DELETE FROM invites WHERE board=? AND creator=?', $id, $person);
                }
                break;
            case 'role':
                $person = Input::id($data, 'user');
                if ($person === $user) {
                    throw new HttpException(422, 'Нельзя изменить права владельца.');
                }
                $this->db->run('UPDATE members SET role=? WHERE board=? AND user=?', $role, $id, $person);
                if ($role === 'viewer') {
                    $this->db->run("DELETE FROM invites WHERE board=? AND creator=? AND role='editor'", $id, $person);
                }
                break;
            case 'remove':
                $person = Input::id($data, 'user');
                if ($person === $user) {
                    throw new HttpException(422, 'Нельзя исключить владельца.');
                }
                $this->db->run('UPDATE cards SET assignee=NULL,version=version+1
                    WHERE assignee=? AND lane IN (SELECT id FROM lanes WHERE board=?)', $person, $id);
                $this->db->run('DELETE FROM members WHERE board=? AND user=?', $id, $person);
                $this->db->run('DELETE FROM invites WHERE board=? AND creator=?', $id, $person);
                break;
            case 'invite':
                $tg = Input::text($data, 'telegram', 32);
                $recipient = $this->db->value('SELECT id FROM users WHERE telegram_id=?', $tg);
                if (!$recipient) {
                    throw new HttpException(422, 'Пользователь ещё не входил на сайт. Отправьте ему ссылку.');
                }
                if ($this->db->value('SELECT 1 FROM members WHERE board=? AND user=?', $id, $recipient)) {
                    throw new HttpException(409, 'Пользователь уже участвует в доске.');
                }
                $this->db->run('DELETE FROM invites WHERE board=? AND recipient=? AND expires<=?', $id, $recipient, time());
                if ($this->db->value('SELECT 1 FROM invites WHERE board=? AND recipient=?', $id, $recipient)) {
                    throw new HttpException(409, 'Пользователю уже отправлено приглашение.');
                }
                $this->db->run('INSERT INTO invites(board,recipient,expires,role,creator) VALUES(?,?,?,?,?)', $id, $recipient, $expires, $role, $user);
                break;
            case 'link':
                $token = bin2hex(random_bytes(32));
                $this->db->run('INSERT INTO invites(board,token_hash,expires,role,creator) VALUES(?,?,?,?,?)', $id, hash('sha256', $token), $expires, $role, $user);
                return ['token'=>$token];
            case 'revoke':
                $this->db->run('DELETE FROM invites WHERE board=? AND id=?', $id, Input::id($data, 'invite'));
                break;
        }
        return ['ok'=>true];
    }

    public function respond(int $user, string $action, array $data): array
    {
        if (!in_array($action, ['join','decline'], true)) {
            throw new HttpException(404);
        }
        $byLink = isset($data['token']) && $action === 'join';
        $invitation = $byLink
            ? $this->db->one('SELECT * FROM invites WHERE token_hash=? AND expires>?',
                hash('sha256', Input::text($data, 'token', 64)), time())
            : $this->db->one('SELECT * FROM invites WHERE id=? AND recipient=? AND expires>?',
                Input::id($data, 'invite'), $user, time());
        if (!$invitation) {
            throw new HttpException(410, 'Приглашение недействительно или истекло.');
        }
        $id = $invitation['board'];
        if ($action === 'join') {
            $this->db->run('INSERT OR IGNORE INTO members(board,user,role) VALUES(?,?,?)', $id, $user, $invitation['role']);
        }
        $this->db->run('DELETE FROM invites WHERE board=? AND recipient=?', $id, $user);
        return ['id' => $id];
    }
}
