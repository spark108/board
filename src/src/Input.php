<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpKernel\Exception\HttpException;

final class Input
{
    public static function text(array $data, string $key, int $limit, bool $optional = false): string
    {
        $value = $data[$key] ?? '';
        if (!is_string($value) || (!$optional && trim($value) === '') || mb_strlen($value) > $limit) {
            throw new HttpException(422, 'Проверьте текст поля. Максимум символов — '.$limit.'.');
        }
        return trim($value);
    }

    public static function id(array $data, string $key): int
    {
        $id = $data[$key] ?? null;
        if (!is_int($id) || $id <= 0) {
            throw new HttpException(422, 'Некорректный идентификатор.');
        }
        return $id;
    }

    public static function choice(array $data, string $key, array $choices): string
    {
        if (!in_array($data[$key] ?? '', $choices, true)) {
            throw new HttpException(422, 'Недопустимое значение.');
        }
        return $data[$key] ?? '';
    }

    public static function visibility(array $data): int
    {
        if (!is_bool($data['public'] ?? null)) {
            throw new HttpException(422, 'Выберите видимость доски.');
        }
        return (int)$data['public'];
    }
}
