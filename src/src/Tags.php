<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class Tags
{
    public function __construct(private Database $db) {}

    public function seed(int $board): void
    {
        $this->db->run('INSERT INTO tags(board,name,name_key,color)
            SELECT ?,name,name_key,color FROM default_tags ORDER BY rowid',$board);
    }

    /** Validate both the editor input and imported definitions. */
    public static function fields(array $data): array
    {
        $name = trim(preg_replace('/\s+/u',' ',Input::text($data,'name',40)));
        $color = Input::text($data,'color',7);
        if ($name==='' || preg_match('/[\p{Cc}]/u',$name)) {
            throw new HttpException(422,'Введите название тега.');
        }
        if (!preg_match('/^#[a-f0-9]{6}$/iD',$color)) {
            throw new HttpException(422,'Выберите цвет тега.');
        }
        return [$name,mb_strtolower($name,'UTF-8'),strtolower($color)];
    }

    public function change(int $board, string $action, array $data): array
    {
        $id = $action==='add-tag' ? null : Input::id($data,'tag');
        if ($id && !$this->db->value('SELECT 1 FROM tags WHERE board=? AND id=?',$board,$id)) {
            throw new HttpException(404);
        }
        if ($action==='delete-tag') {
            $this->db->run('UPDATE cards SET version=version+1 WHERE id IN (SELECT card FROM card_tags WHERE tag=?)',$id);
            $this->db->run('DELETE FROM tags WHERE board=? AND id=?',$board,$id);
            return ['ok'=>true];
        }
        [$name,$key,$color] = self::fields($data);
        $duplicate = $this->db->value('SELECT id FROM tags WHERE board=? AND name_key=?',$board,$key);
        if ($duplicate && $duplicate!==$id) {
            throw new HttpException(409,'Тег с таким названием уже есть на доске.');
        }
        if ($id) {
            $this->db->run('UPDATE tags SET name=?,name_key=?,color=? WHERE board=? AND id=?',$name,$key,$color,$board,$id);
        } else {
            $this->db->run('INSERT INTO tags(board,name,name_key,color) VALUES(?,?,?,?)',$board,$name,$key,$color);
            $id = $this->db->id();
        }
        return ['id'=>$id];
    }

    public function load(int $board, array &$cards): array
    {
        $tags = $this->db->all('SELECT id,name,color FROM tags WHERE board=? ORDER BY id',$board);
        $names = array_column($tags,'name','id');
        $links = [];
        foreach ($this->db->all('SELECT ct.card,ct.tag FROM card_tags ct JOIN tags t ON t.id=ct.tag
            WHERE t.board=? ORDER BY ct.tag',$board) as $row) {
            $links[$row['card']][] = $row['tag'];
        }
        foreach ($cards as &$card) {
            $card['tags'] = $links[$card['id']] ?? [];
            // Clients opened before the migration still display one label.
            $card['label'] = $names[$card['tags'][0] ?? 0] ?? '';
        }
        return $tags;
    }

    public function selection(int $board, array $data): ?array
    {
        if (!array_key_exists('tags',$data)) {
            if (!array_key_exists('label',$data)) return null;
            $name = Input::text($data,'label',40,true);
            if ($name==='') return [];
            $id = $this->db->value('SELECT id FROM tags WHERE board=? AND name=?',$board,$name);
            if (!$id) throw new HttpException(422,'Такого тега нет на доске.');
            return [$id];
        }
        $ids = $data['tags'];
        if (!is_array($ids) || !array_is_list($ids)) throw new HttpException(422,'Неверный список тегов.');
        $allowed = array_flip(array_column($this->db->all('SELECT id FROM tags WHERE board=?',$board),'id'));
        foreach ($ids as $id) {
            if (!is_int($id) || !isset($allowed[$id])) {
                throw new HttpException(422,'Проверьте выбранные теги. Один из них недоступен или указан дважды.');
            }
            unset($allowed[$id]);
        }
        return $ids;
    }

    public function assign(int $card, ?array $ids): void
    {
        if ($ids===null) return;
        $this->db->run('DELETE FROM card_tags WHERE card=?',$card);
        foreach ($ids as $id) $this->db->run('INSERT INTO card_tags(card,tag) VALUES(?,?)',$card,$id);
    }

    /** Return the local IDs for the portable tag IDs or single labels in a v1 file. */
    public function restore(int $board, array $data, array $selected, bool $new): array
    {
        $legacy = $data['version']===1;
        $used = [];
        foreach ($data['lanes'] as $lane) {
            if (!isset($selected[$lane['id']])) continue;
            foreach ($lane['cards'] as $card) {
                foreach (self::references($card,$legacy) as $key) $used[$key]=true;
            }
        }
        if ($legacy) {
            if ($new) $this->seed($board);
            $defaults = array_column($this->db->all('SELECT * FROM default_tags'),null,'name');
            $map = [];
            foreach ($used as $name=>$_) {
                BoardFile::check(isset($defaults[$name]));
                $tag = $defaults[$name];
                $this->db->run('INSERT INTO tags(board,name,name_key,color) VALUES(?,?,?,?)
                    ON CONFLICT(board,name_key) DO NOTHING',$board,$name,$tag['name_key'],$tag['color']);
                $map[$name] = $this->db->value('SELECT id FROM tags WHERE board=? AND name_key=?',$board,$tag['name_key']);
            }
            return $map;
        }
        $full = count($selected)===count($data['lanes']);
        $map = [];
        foreach ($data['tags'] as $tag) {
            $key = $tag['id'];
            if (!$full && !isset($used[$key])) continue;
            [$name,$normalized,$color] = self::fields($tag);
            $id = $this->db->value('SELECT id FROM tags WHERE board=? AND archive_id=?',$board,$key);
            $same = $this->db->value('SELECT id FROM tags WHERE board=? AND name_key=?',$board,$normalized);
            if ($id) {
                if ($same && $id!==$same) throw new HttpException(409,'Переименуйте совпадающий тег «'.$name.'» перед импортом.');
                $this->db->run('UPDATE tags SET name=?,name_key=?,color=? WHERE id=?',$name,$normalized,$color,$id);
            } elseif ($same) {
                // A different board can have a tag of the same name. Preserve its local color.
                $id = $same;
            } else {
                $this->db->run('INSERT INTO tags(board,name,name_key,color,archive_id) VALUES(?,?,?,?,?)',$board,$name,$normalized,$color,$key);
                $id = $this->db->id();
            }
            $map[$key] = $id;
        }
        return $map;
    }

    public static function references(array $card, bool $legacy): array
    {
        if ($legacy) {
            $name = Input::text($card,'label',40,true);
            return $name==='' ? [] : [$name];
        }
        $refs = $card['tags'] ?? null;
        BoardFile::check(is_array($refs) && array_is_list($refs));
        return $refs;
    }
}
