<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class Guard implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['guard', 8],
            KernelEvents::EXCEPTION => ['error', 5],
            KernelEvents::RESPONSE => 'headers',
        ];
    }

    public function guard(RequestEvent $event): void
    {
        $r = $event->getRequest();
        if ($r->attributes->get('_route') === 'home') {
            return;
        }
        $session = $r->getSession();
        $scope = hash('sha256', __DIR__.'|'.$r->getBasePath().'|'.Database::demoKey().'|'.($_ENV['TELEGRAM_CLIENT_ID'] ?? ''));
        if ($scope !== $session->get('scope')) {
            $session->clear();
            $session->set('scope', $scope);
            $session->set('csrf', bin2hex(random_bytes(24)));
            $session->set('nonce', bin2hex(random_bytes(24)));
        }
        if (!$session->has('uid') && !in_array($r->attributes->get('_route'), ['session', 'login'], true)) {
            throw new HttpException(401, 'Войдите в систему.');
        }
        if (!$r->isMethodSafe()) {
            if (!hash_equals($session->get('csrf'), (string)$r->headers->get('X-CSRF-Token'))) {
                throw new HttpException(403, 'Сессия устарела. Войдите снова.');
            }
            if ($r->attributes->get('_route')==='archive_part') {
                if ($r->headers->get('Content-Type')!=='application/octet-stream'
                    || (int)$r->headers->get('Content-Length')>786432 || strlen($r->getContent())>786432) {
                    throw new HttpException(400, 'Неверный формат части архива.');
                }
            } elseif (str_starts_with((string)$r->headers->get('Content-Type'), 'multipart/form-data')) {
                $payload = $r->request->get('payload');
                if (!is_string($payload) || strlen($payload)>65536 || !is_array($data=json_decode($payload,true,16))) {
                    throw new HttpException(400, 'Не удалось прочитать данные. Проверьте размер файлов.');
                }
                $files = $r->files->all('pictures');
                if (!$files || count($files)!==($data['fileCount'] ?? null)) {
                    throw new HttpException(422, 'Часть изображений не загружена.');
                }
                $data['uploads'] = $files;
                $r->attributes->set('data', $data);
            } elseif ($r->getContentTypeFormat() !== 'json' || strlen($r->getContent()) > 65536) {
                throw new HttpException(400, 'Ожидается JSON до 64 КБ.');
            } else {
                $data = $r->toArray();
                unset($data['uploads']);
                $r->attributes->set('data', $data);
            }
        }
        $r->attributes->set('user', $session->get('uid'));
    }

    public function error(ExceptionEvent $event): void
    {
        $e = $event->getThrowable();
        $code = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
        if ($code >= 500) {
            error_log($e::class.' '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine());
        }
        $message = match (true) {
            $code === 404 => 'Страница или доска недоступна.',
            $code >= 500 => 'Ошибка сервера. Повторите попытку позже.',
            default => $e->getMessage(),
        };
        $event->setResponse(new JsonResponse(['error' => $message], $code));
    }

    public function headers(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'no-store, private');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'no-referrer');
        $headers->set('Cross-Origin-Opener-Policy', 'same-origin-allow-popups');
        $headers->set('Content-Security-Policy', "default-src 'self'; base-uri 'self'; script-src 'self' https://oauth.telegram.org; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; frame-ancestors 'none'; object-src 'none'; connect-src 'self' https://oauth.telegram.org; frame-src https://oauth.telegram.org");
    }
}
