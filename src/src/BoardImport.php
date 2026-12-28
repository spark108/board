<?php
declare(strict_types=1);

namespace App;

use ZipArchive;

final class BoardImport
{
    private People $identities;

    public function __construct(private Database $db, private Boards $boards) {}

    public function restore(int $user, ?int $target, string $path, array $options): int
    {
        $zip = BoardFile::open($path);
        try {
            $data = BoardFile::manifest($zip);
            $preview = BoardFile::preview($data);
            $flags = BoardFile::options($options);
            foreach ($flags as $key=>$enabled) {
                $flags[$key] = $enabled && $preview['included'][$key];
            }
            $selected = BoardFile::selected($options,array_column($preview['lanes'],'id'));
            return $this->db->atomic(function () use ($user,$target,$options,$zip,$data,$preview,$selected,$flags) {
                if ($target !== null) {
                    $this->boards->requireOwner($user,$target);
                    $board = $target;
                } else {
                    $board = $this->boards->create($user,[
                        'name'=>$options['name'] ?? $preview['name'],'public'=>$options['public'] ?? false,
                    ],false);
                }
                $this->identities = new People($this->db);
                $people = $flags['members'] ? $this->members($board,$preview['people']) : [];
                $tags = $this->boards->tags->restore($board,$data,$selected,$target===null);
                // Reuse the slots of matched columns in archive order. Unselected columns keep their positions.
                $slots = [];
                $next = 0;
                foreach ($this->db->all('SELECT archive_id,position FROM lanes WHERE board=? ORDER BY position,id',$board) as $existing) {
                    if (isset($selected[$existing['archive_id']])) $slots[] = $existing['position'];
                    $next = $existing['position']+1;
                }
                $index = 0;
                foreach ($data['lanes'] as $lane) {
                    if (!isset($selected[$lane['id']])) continue;
                    $position = $slots[$index++] ?? $next++;
                    $name = Input::text($lane,'name',50);
                    $color = Input::choice($lane,'color',Boards::COLORS);
                    $id = $this->db->value('SELECT id FROM lanes WHERE board=? AND archive_id=?',$board,$lane['id']);
                    if ($id) {
                        $this->db->run('UPDATE lanes SET name=?,color=?,position=? WHERE id=?',$name,$color,$position,$id);
                    } else {
                        $this->db->run('INSERT INTO lanes(board,archive_id,name,color,position) VALUES(?,?,?,?,?)',
                            $board,$lane['id'],$name,$color,$position);
                        $id = $this->db->id();
                    }
                    $this->cards($zip,$board,$id,$lane['cards'],$flags,$people,$tags,$data['version']===1);
                }
                return $board;
            });
        } finally {
            $zip->close();
        }
    }

    private function members(int $board, array $rows): array
    {
        $people = [];
        foreach ($rows as $person) {
            $key = $person['id'];
            if ($person['role']===null) {
                // Resolve former authors only if one of their comments is actually imported.
                $people[$key] = $person['name'];
                continue;
            }
            $id = $this->identities->resolve($key,$person['name']);
            $people[$key] = $id;
            $this->db->run('INSERT INTO members(board,user,role,can_invite) VALUES(?,?,?,?)
                ON CONFLICT(board,user) DO NOTHING',$board,$id,$person['role'],(int)$person['canInvite']);
        }
        return $people;
    }

    private function cards(ZipArchive $zip, int $board, int $lane, array $cards, array $flags, array $people, array $tags, bool $legacy): void
    {
        // Keep local-only tasks in their relative order after the imported tasks.
        $remaining = array_column($this->db->all('SELECT id,position FROM cards WHERE lane=? ORDER BY position,id',$lane),'position','id');
        foreach ($cards as $position=>$row) {
            $old = $this->db->one('SELECT c.* FROM cards c JOIN lanes l ON c.lane=l.id
                WHERE l.board=? AND c.archive_id=?',$board,$row['id']);
            $key = $row['assignee'] ?? null;
            BoardFile::check(!$flags['members'] || $key===null || (is_string($key) && is_int($people[$key] ?? null)));
            $row['assignee'] = $flags['members'] ? ($people[$key] ?? null) : ($old['assignee'] ?? null);
            $fields = $this->boards->cardFields($board,$row);
            if ($old) {
                $id = $old['id'];
                unset($remaining[$id]);
                $this->db->run('UPDATE cards SET title=?,description=?,due=?,assignee=?,lane=?,position=?,version=version+1
                    WHERE id=?',...[...$fields,$lane,$position,$id]);
            } else {
                $this->db->run('INSERT INTO cards(title,description,due,assignee,lane,position,archive_id)
                    VALUES(?,?,?,?,?,?,?)',...[...$fields,$lane,$position,$row['id']]);
                $id = $this->db->id();
            }
            $this->boards->tags->assign($id,array_map(fn($key)=>$tags[$key],Tags::references($row,$legacy)));
            $comments = $flags['comments'] ? $this->comments($id,$row['comments'],$flags,$people) : [];
            if ($flags['attachments']) $this->images($zip,$id,$row['images'],$flags['comments'],$comments);
        }
        $position = count($cards);
        foreach ($remaining as $id=>$oldPosition) {
            if ($oldPosition!==$position) $this->db->run('UPDATE cards SET position=? WHERE id=?',$position,$id);
            $position++;
        }
    }

    private function comments(int $card, array $rows, array $flags, array $people): array
    {
        $comments = [];
        foreach ($rows as $row) {
            $body = Input::text($row,'body',4000,true);
            if (!$flags['attachments'] && $body==='') continue;
            $created = Input::id($row,'created');
            BoardFile::check($created<=253402300799);
            $old = $this->db->one('SELECT id,author FROM comments WHERE archive_id=? AND card=?',$row['id'],$card);
            $key = $row['author'] ?? null;
            if ($flags['members'] && $key!==null) {
                BoardFile::check(is_string($key) && isset($people[$key]));
                $author = is_int($people[$key]) ? $people[$key] : $this->identities->resolve($key,$people[$key]);
            } else {
                $author = $old['author'] ?? $this->identities->resolve('anonymous','Автор скрыт');
            }
            if ($old) {
                $this->db->run('UPDATE comments SET author=?,body=?,created=? WHERE id=?',$author,$body,$created,$old['id']);
                $comments[$row['id']] = $old['id'];
            } else {
                $this->db->run('INSERT INTO comments(card,author,body,created,archive_id) VALUES(?,?,?,?,?)',
                    $card,$author,$body,$created,$row['id']);
                $comments[$row['id']] = $this->db->id();
            }
        }
        return $comments;
    }

    private function images(ZipArchive $zip, int $card, array $rows, bool $withComments, array $comments): void
    {
        foreach ($rows as $row) {
            $file = $row['file'] ?? null;
            $prefix = 'attachments/'.$row['id'].'.';
            BoardFile::check(in_array($file,[$prefix.'jpg',$prefix.'png',$prefix.'webp'],true));
            $bytes = $zip->getFromName($file,2097153);
            BoardFile::check(is_string($bytes) && strlen($bytes)<=2097152,'В архиве отсутствует или повреждено изображение.');
            $mime = Pictures::mime($bytes);
            $ext = match ($mime) {'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'};
            BoardFile::check($file===$prefix.$ext);
            $old = $this->db->one('SELECT id,comment FROM pictures WHERE archive_id=? AND card=?',$row['id'],$card);
            $key = $row['comment'] ?? null;
            BoardFile::check(!$withComments || $key===null || (is_string($key) && isset($comments[$key])));
            $comment = $withComments ? ($comments[$key] ?? null) : ($old['comment'] ?? null);
            if ($old) {
                $this->db->run('UPDATE pictures SET comment=?,mime=?,content=CAST(? AS BLOB) WHERE id=?',
                    $comment,$mime,$bytes,$old['id']);
            } else {
                $this->db->run('INSERT INTO pictures(card,comment,mime,content,archive_id) VALUES(?,?,?,CAST(? AS BLOB),?)',
                    $card,$comment,$mime,$bytes,$row['id']);
            }
        }
    }
}
