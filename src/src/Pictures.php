<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Pictures
{
    private const TYPES = [IMAGETYPE_JPEG=>'image/jpeg', IMAGETYPE_PNG=>'image/png', IMAGETYPE_WEBP=>'image/webp'];

    public static function save(Database $db, int $card, ?int $comment, array $data): void
    {
        $files = $data['uploads'] ?? [];
        $kept = 0;
        if ($comment === null) {
            $existing = $db->all('SELECT id FROM pictures WHERE card=? AND comment IS NULL', $card);
            if (isset($data['images']) && !is_array($data['images'])) {
                throw new HttpException(422, 'Некорректный список изображений.');
            }
            foreach ($existing as $row) {
                if (isset($data['images']) && !in_array($row['id'], $data['images'], true)) {
                    $db->run('DELETE FROM pictures WHERE id=?', $row['id']);
                } else {
                    $kept++;
                }
            }
        }
        if ($files && $kept+count($files)>6) {
            throw new HttpException(422, 'Можно прикрепить до шести изображений.');
        }
        $total = 0;
        foreach ($files as $file) {
            if (!$file instanceof UploadedFile || !$file->isValid() || $file->getSize()>2*1024*1024) {
                throw new HttpException(422, 'Не удалось загрузить изображение. Максимальный размер — 2 МБ.');
            }
            $total += $file->getSize();
            if ($total>6*1024*1024) {
                throw new HttpException(422, 'За один раз можно загрузить до 6 МБ.');
            }
            $bytes = $file->getContent();
            $db->run('INSERT INTO pictures(card,comment,mime,content) VALUES(?,?,?,CAST(? AS BLOB))',
                $card, $comment, self::mime($bytes), $bytes);
        }
    }

    public static function mime(string $bytes): string
    {
        $info = @getimagesizefromstring($bytes);
        if (strlen($bytes)>2097152 || !$info || !isset(self::TYPES[$info[2]]) || $info[0]*$info[1]>24000000 || max($info[0],$info[1])>8192) {
            throw new HttpException(422, 'Выберите изображение JPEG, PNG или WebP размером до 24 Мп.');
        }
        return self::TYPES[$info[2]];
    }
}
