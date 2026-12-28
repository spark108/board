<?php
declare(strict_types=1);

use App\Boards;
use App\Database;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

$port = (int)($argv[1] ?? 8081);
$prefix = rtrim($argv[2] ?? '', '/');
if ($port < 1024 || $port > 65535 || !preg_match('~^(?:/[a-zA-Z0-9_-]+)*$~D', $prefix)) {
    exit("Usage: php bin/demo.php [port] [/base/path]\n");
}
$db = new Database(Database::demoPath());
$db->atomic(function () use ($db) {
    if ($db->value('SELECT COUNT(*) FROM users')) {
        return;
    }
    $boards = new Boards($db);
    $photos = [32,44,46,68,11,25];
    foreach (['Алексей Орлов','Анна Ким','Иван Смирнов','Мария Соколова','Олег Миронов','Лиза Петрова'] as $i => $name) {
        $photo = 'assets/people/'.$photos[$i].'.jpg';
        $db->run('INSERT INTO users(subject,telegram_id,name,photo) VALUES(?,?,?,?)',
            'demo-'.($i+1), (string)(10001+$i), $name, is_file(dirname(__DIR__,2).'/'.$photo) ? $photo : null);
    }
    $id = $boards->create(1, ['name'=>'Запуск продукта','public'=>false]);
    foreach ([2,3,4,5] as $u) {
        $db->run('INSERT INTO members(board,user) VALUES(1,?)', $u);
    }

    $tasks = [
        [1,'Подготовить концепцию лендинга','Дизайн','sun',2,2,'',['Давайте начнём с первого экрана.','Добавлю два варианта к встрече.','Отлично, жду!']],
        [1,'Исследование конкурентов','Аналитика','',4,4,'Сравнить тарифы и возможности пяти похожих сервисов.',['Добавила список в описание.']],
        [1,'Настроить сборку проекта','Разработка','',3,6,'',[]],
        [2,'Разработать API авторизации','Разработка','',3,-1,'Вход через Telegram и управление сессиями.',['Схему согласовали.','Проверьте повторный вход.','Добавил проверку токена.','Нужны тесты на выход.','Сделаю сегодня.']],
        [2,'Собрать UI-кит','Дизайн','wave',2,1,'',['Начала с кнопок и полей.','Добавь тёмный вариант иконок.']],
        [2,'Написать тексты для сайта','Контент','',4,3,'Первый экран, преимущества и ответы на вопросы.',[]],
        [3,'План продвижения продукта','Маркетинг','',4,1,'Согласовать каналы, бюджет и сроки запуска кампании.',['Оставим два канала.','Я за рассылку.','Сроки подходят.','Ждём ответ от партнёров.']],
        [3,'Проверить мобильную версию','Дизайн','',1,2,'',['Готовы версии для двух размеров.','Проверю сегодня.']],
        [3,'Настроить события аналитики','Аналитика','',5,4,'Проверить цели и конверсии на тестовых данных.',[]],
        [4,'Создать фирменный стиль','Дизайн','forest',2,-3,'',['Цвета согласованы.','Отличная палитра!','Готово.']],
        [4,'Подключить домен и SSL','Разработка','',5,-4,'',[]],
        [4,'Определить целевую аудиторию','Маркетинг','',1,-5,'',['Выделили три сегмента.']],
    ];
    foreach (array_reverse($tasks) as [$lane,$title,$label,$cover,$assignee,$days,$description,$comments]) {
        $due = date('Y-m-d', strtotime("$days days"));
        $card = $boards->change(1, $id, 'add-card', compact('lane','title','label','cover','assignee','due','description'))['id'];
        foreach ($comments as $i => $body) {
            $boards->change(1+$i%4, $id, 'comment', compact('card','body'));
        }
    }
    $boards->create(1, ['name'=>'Личные задачи','public'=>false]);
    $boards->create(2, ['name'=>'Идеи команды','public'=>true]);
    $invite = $boards->create(2, ['name'=>'Редакция','public'=>false]);
    $boards->change(2, $invite, 'invite', ['telegram'=>'10001','role'=>'viewer']);
});
if (getenv('DOSKA_TEST_RUN')) exit;
$key = bin2hex(random_bytes(24));
putenv("DOSKA_DEMO_KEY=$key");
putenv("DOSKA_BASE=$prefix");
echo "http://127.0.0.1:$port$prefix/#demo=$key\n";
$args = [PHP_BINARY];
if (!extension_loaded('openssl')) {
    $args = [...$args, '-d', 'extension=openssl'];
}
$args = [...$args, '-S', "127.0.0.1:$port", '-t', dirname(__DIR__,2), __DIR__.'/router.php'];
$process = proc_open($args, [STDIN,STDOUT,STDERR], $pipes);
exit(proc_close($process));
