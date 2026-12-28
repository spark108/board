<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;
use ZipArchive;

/** Version 2 adds board-scoped tags to the original manifest and image files. */
final class BoardFile
{
    public const MAX_BYTES = 536870912;
    public const MAX_JSON = 8388608;
    public const MAX_ENTRIES = 10000;
    public const OPTIONS = ['comments','attachments','members'];

    public static function check(bool $valid, string $message='Повреждён файл .board или его формат не поддерживается.'): void
    {
        if (!$valid) throw new HttpException(422,$message);
    }

    public static function options(array $data): array
    {
        $flags = [];
        foreach (self::OPTIONS as $key) {
            self::check(is_bool($data[$key] ?? null),'Выберите состав данных для переноса.');
            $flags[$key] = $data[$key];
        }
        return $flags;
    }

    public static function selected(array $data, array $available): array
    {
        $selected = $data['lanes'] ?? $available;
        self::check(is_array($selected) && array_is_list($selected) && ($selected || !$available),
            'Выберите хотя бы один столбец.');
        $lookup = array_flip($available);
        foreach ($selected as $id) {
            self::check((is_string($id) || is_int($id)) && isset($lookup[$id]) && $available[$lookup[$id]]===$id,
                'Выбранный столбец недоступен. Обновите список.');
        }
        return array_fill_keys($selected,true);
    }

    public static function open(string $path, bool $write=false): ZipArchive
    {
        if (!class_exists(ZipArchive::class)) {
            throw new HttpException(422,'Для работы с .board нужно включить расширение PHP zip на сервере.');
        }
        $zip = new ZipArchive();
        self::check($zip->open($path,$write ? ZipArchive::CREATE|ZipArchive::OVERWRITE : ZipArchive::RDONLY)===true,
            'Не удалось открыть ZIP-архив .board.');
        return $zip;
    }

    public static function manifest(ZipArchive $zip): array
    {
        self::check($zip->numFiles<=self::MAX_ENTRIES);
        $size = 0;
        $seen = [];
        for ($i=0;$i<$zip->numFiles;$i++) {
            $entry = $zip->statIndex($i);
            self::check($entry!==false);
            $name = $entry['name'];
            self::check(!isset($seen[$name]) && ($name==='board.json' || preg_match('~^attachments/[a-f0-9]{32}\.(?:jpg|png|webp)$~D',$name)===1));
            self::check(($entry['encryption_method'] ?? 0)===0 && $entry['size']>0
                && $entry['size']<=($name==='board.json'?self::MAX_JSON:2097152));
            $seen[$name] = true;
            $size += $entry['size'];
            self::check($size<=self::MAX_BYTES,'Распакованный архив превышает 512 МБ.');
        }
        self::check(isset($seen['board.json']));
        $raw = $zip->getFromName('board.json',self::MAX_JSON+1);
        self::check(is_string($raw) && strlen($raw)<=self::MAX_JSON);
        $data = json_decode($raw,true,20);
        self::check(is_array($data) && ($data['format'] ?? null)==='doska' && in_array($data['version'] ?? null,[1,2],true));
        self::check(is_string($data['name'] ?? null) && is_bool($data['public'] ?? null)
            && is_array($data['included'] ?? null) && is_array($data['people'] ?? null));
        self::options($data['included']);
        self::rows($data,'lanes');
        self::rows($data,'people');
        return $data;
    }

    public static function rows(array $parent, string $key): array
    {
        $rows = $parent[$key] ?? null;
        self::check(is_array($rows) && array_is_list($rows));
        foreach ($rows as $item) {
            self::check(is_array($item) && is_string($item['id'] ?? null));
            if ($key!=='people') self::check((bool)preg_match('/^[a-f0-9]{32}$/D',$item['id']));
        }
        return $rows;
    }

    public static function preview(array $data): array
    {
        $lanes = [];
        $people = [];
        $seen = [];
        $tags = $names = [];
        if ($data['version']===2) {
            foreach (self::rows($data,'tags') as $tag) {
                [, $key] = Tags::fields($tag);
                self::check(!isset($seen[$tag['id']]) && !isset($names[$key]));
                $seen[$tag['id']] = $tags[$tag['id']] = $names[$key] = true;
            }
        }
        foreach ($data['lanes'] as $lane) {
            self::check(!isset($seen[$lane['id']]));
            $seen[$lane['id']]=true;
            $cards = self::rows($lane,'cards');
            $comments = $images = 0;
            foreach ($cards as $card) {
                if ($data['version']===2) {
                    $assigned = [];
                    foreach (Tags::references($card,false) as $ref) {
                        self::check(is_string($ref) && isset($tags[$ref]) && !isset($assigned[$ref]));
                        $assigned[$ref] = true;
                    }
                }
                foreach ([$card,...self::rows($card,'comments'),...self::rows($card,'images')] as $item) {
                    self::check(!isset($seen[$item['id']]));
                    $seen[$item['id']]=true;
                }
                $comments += count($card['comments']);
                $images += count($card['images']);
            }
            $lanes[] = ['id'=>$lane['id'],'name'=>Input::text($lane,'name',50),'cards'=>count($cards),
                'comments'=>$comments,'attachments'=>$images];
        }
        foreach ($data['people'] as $person) {
            $role=$person['role'] ?? null;
            self::check((bool)preg_match('/^(?:tg:[1-9][0-9]{0,18}|demo:[0-9]{1,19}|oidc:[a-f0-9]{64})$/D',$person['id']));
            self::check(!isset($seen[$person['id']]));
            $seen[$person['id']]=true;
            self::check(in_array($role,[null,'viewer','editor'],true) && is_bool($person['canInvite'] ?? null));
            $people[] = ['id'=>$person['id'],'name'=>Input::text($person,'name',256),'role'=>$role,'canInvite'=>$person['canInvite']];
        }
        return ['name'=>Input::text($data,'name',80),'public'=>$data['public'],'included'=>self::options($data['included']),
            'lanes'=>$lanes,'people'=>$people];
    }

    public static function fileName(string $name): string
    {
        $base = trim(preg_replace('/[^\p{L}\p{N}\p{M}._-]+/u','_',$name),'._');
        return (mb_strcut($base,0,220,'UTF-8') ?: 'Доска').'.board';
    }
}
