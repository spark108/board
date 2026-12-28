<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;
use ZipArchive;

final class BoardExport
{
    public function __construct(private Database $db, private Boards $boards) {}

    /** Caller owns the resulting temporary file. */
    public function save(int $user,int $id,array $options,string $path): string
    {
        $board = $this->boards->requireOwner($user,$id);
        $flags = BoardFile::options($options);
        $all = $this->db->all('SELECT * FROM lanes WHERE board=? ORDER BY position,id',$id);
        $selected = BoardFile::selected($options,array_column($all,'id'));
        $lanes = $cards = $people = $comments = [];
        foreach ($all as $lane) {
            if (!isset($selected[$lane['id']])) continue;
            $lanes[$lane['id']]=['id'=>$lane['archive_id'],'name'=>$lane['name'],'color'=>$lane['color'],'cards'=>[]];
        }
        if ($flags['members']) {
            foreach ($this->db->all('SELECT u.*,m.role,m.can_invite FROM users u JOIN members m ON m.user=u.id WHERE m.board=?',$id) as $p) {
                $people[$p['id']] = self::person($p);
            }
        }
        foreach ($this->db->all('SELECT c.* FROM cards c JOIN lanes l ON l.id=c.lane WHERE l.board=? ORDER BY c.position,c.id',$id) as $c) {
            if (!isset($lanes[$c['lane']])) continue;
            $cards[$c['id']] = ['id'=>$c['archive_id'],'lane'=>$c['lane'],'title'=>$c['title'],'description'=>$c['description'],
                'due'=>$c['due'],'tags'=>[],'assignee'=>$people[$c['assignee']]['id'] ?? null,'comments'=>[],'images'=>[]];
        }
        $used = [];
        foreach ($this->db->all('SELECT ct.card,t.archive_id FROM card_tags ct JOIN tags t ON ct.tag=t.id
            WHERE t.board=? ORDER BY t.id',$id) as $link) {
            if (!isset($cards[$link['card']])) continue;
            $cards[$link['card']]['tags'][] = $link['archive_id'];
            $used[$link['archive_id']] = true;
        }
        $tags = [];
        foreach ($this->db->all('SELECT archive_id AS id,name,color FROM tags WHERE board=? ORDER BY tags.id',$id) as $tag) {
            if (count($selected)===count($all) || isset($used[$tag['id']])) $tags[] = $tag;
        }
        if ($flags['comments']) {
            foreach ($this->db->all('SELECT t.*,u.name,u.subject,u.telegram_id FROM comments t JOIN users u ON u.id=t.author
                JOIN cards c ON c.id=t.card JOIN lanes l ON l.id=c.lane WHERE l.board=? ORDER BY t.id',$id) as $t) {
                if (!isset($cards[$t['card']]) || (!$flags['attachments'] && $t['body']==='')) continue;
                if ($flags['members'] && $t['subject']!=='archive:anonymous') {
                    $people[$t['author']] ??= self::person($t);
                }
                $comments[$t['id']]=$t['archive_id'];
                $cards[$t['card']]['comments'][]=['id'=>$t['archive_id'],'author'=>$people[$t['author']]['id'] ?? null,
                    'body'=>$t['body'],'created'=>$t['created']];
            }
        }

        $temp = [];
        $size = 0;
        $zip = BoardFile::open($path,true);
        try {
            if ($flags['attachments']) {
                $rows = $this->db->all('SELECT p.id,p.archive_id,p.card,p.comment,p.mime FROM pictures p
                    JOIN cards c ON c.id=p.card JOIN lanes l ON l.id=c.lane WHERE l.board=? ORDER BY p.comment IS NOT NULL,p.id',$id);
                foreach ($rows as $img) {
                    if (!isset($cards[$img['card']])) continue;
                    $ext = match ($img['mime']) {'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'};
                    $name = 'attachments/'.$img['archive_id'].'.'.$ext;
                    $bytes = $this->db->value('SELECT content FROM pictures WHERE id=?',$img['id']);
                    $size += strlen($bytes);
                    BoardFile::check($size<=BoardFile::MAX_BYTES && count($temp)<BoardFile::MAX_ENTRIES-1,
                        'Архив слишком большой. Экспортируйте столбцы по отдельности.');
                    // ZipArchive reads files on close. Stage one blob at a time to keep memory bounded.
                    $file = tempnam(sys_get_temp_dir(),'doska-img-');
                    if (!$file) throw new HttpException(500);
                    $temp[]=$file;
                    if (file_put_contents($file,$bytes)!==strlen($bytes) || !$zip->addFile($file,$name)) throw new HttpException(500);
                    $zip->setCompressionName($name,ZipArchive::CM_STORE);
                    $cards[$img['card']]['images'][]=['id'=>$img['archive_id'],'file'=>$name,'comment'=>$comments[$img['comment']] ?? null];
                }
            }
            foreach ($cards as $card) {
                $lane=$card['lane'];
                unset($card['lane']);
                $lanes[$lane]['cards'][]=$card;
            }
            $json = json_encode(['format'=>'doska','version'=>2,'name'=>$board['name'],'public'=>(bool)$board['public'],'tags'=>$tags,
                'included'=>$flags,'people'=>array_values($people),'lanes'=>array_values($lanes)],
                JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            BoardFile::check(strlen($json)<=BoardFile::MAX_JSON && $size+strlen($json)<=BoardFile::MAX_BYTES,
                'Архив слишком большой. Экспортируйте столбцы по отдельности.');
            if (!$zip->addFromString('board.json',$json) || !$zip->close()) throw new HttpException(500);
        } finally {
            unset($zip);
            foreach ($temp as $file) @unlink($file);
        }
        return BoardFile::fileName($board['name']);
    }

    private static function person(array $row): array
    {
        return ['id'=>People::identity($row),'name'=>$row['name'],'role'=>$row['role'] ?? null,
            'canInvite'=>(bool)($row['can_invite'] ?? false)];
    }
}
