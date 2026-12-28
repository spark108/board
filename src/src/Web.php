<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;

final class Web
{
    public function __construct(private Database $db, private Boards $boards, private Telegram $telegram) {}

    #[Route('/', name: 'home', methods: ['GET'])]
    public function home(Request $request, \Twig\Environment $twig): Response
    {
        $base = rtrim($request->getBasePath(), '/').'/';
        $build = __DIR__.'/../../assets/build/app.';
        $revision = max(@filemtime($build.'js'), @filemtime($build.'css'));
        return new Response($twig->render('index.html.twig', compact('base', 'revision')));
    }

    #[Route('/api/session', name: 'session', methods: ['GET'])]
    public function session(Request $request): JsonResponse
    {
        $session = $request->getSession();
        $me = $this->db->one('SELECT id,name,username,photo,telegram_id FROM users WHERE id=?', $session->get('uid'));
        return new JsonResponse([
            'me' => $me, 'csrf' => $session->get('csrf'),
            'nonce' => $me ? null : $session->get('nonce'),
            'clientId' => $this->telegram->clientId, 'demo' => (bool)Database::demoKey(),
        ]);
    }

    #[Route('/api/login', name: 'login', methods: ['POST'])]
    public function login(Request $request, array $data): JsonResponse
    {
        $session = $request->getSession();
        if ($key = Database::demoKey()) {
            if (!$session->has('uid') && (!is_string($data['key'] ?? null) || !hash_equals($key, $data['key']))) {
                throw new HttpException(401, 'Неверный ключ деморежима.');
            }
            $id = $this->db->value('SELECT id FROM users WHERE subject=?', 'demo-'.Input::id($data, 'account'));
            if (!$id) {
                throw new HttpException(401, 'Нет такого демопользователя.');
            }
        } else {
            $profile = $this->telegram->verify(Input::text($data, 'token', 16000), $session->get('nonce'));
            $id = $this->db->value('INSERT INTO users(subject,telegram_id,name,username,photo) VALUES(?,?,?,?,?)
                ON CONFLICT(subject) DO UPDATE SET telegram_id=excluded.telegram_id,name=excluded.name,
                username=excluded.username,photo=excluded.photo RETURNING id', ...$profile);
        }
        $session->migrate(true);
        $session->set('uid', $id);
        $session->set('nonce', bin2hex(random_bytes(24)));
        $session->set('csrf', bin2hex(random_bytes(24)));
        return $this->session($request);
    }

    #[Route('/api/logout', name: 'logout', methods: ['POST'])]
    public function logout(Request $request): JsonResponse
    {
        $request->getSession()->invalidate();
        return new JsonResponse(['ok'=>true]);
    }

    #[Route('/api/boards', methods: ['GET'])]
    public function boards(int $user): JsonResponse
    {
        return new JsonResponse($this->db->atomic(fn() => $this->boards->index($user), false));
    }

    #[Route('/api/boards', methods: ['POST'])]
    public function create(int $user, array $data): JsonResponse
    {
        return new JsonResponse(['id' => $this->db->atomic(fn() => $this->boards->create($user, $data))], 201);
    }

    #[Route('/api/boards/{id<\d+>}', methods: ['GET'])]
    public function view(int $user, int $id): JsonResponse
    {
        return new JsonResponse($this->db->atomic(fn() => $this->boards->view($user, $id), false));
    }

    #[Route('/api/boards/{id<\d+>}/images/{image<\d+>}', methods: ['GET'])]
    public function image(int $user, int $id, int $image): Response
    {
        $file = $this->db->atomic(fn() => $this->boards->picture($user, $id, $image), false);
        return new Response($file['content'], 200, [
            'Content-Type'=>$file['mime'], 'Content-Disposition'=>'inline',
            'Cross-Origin-Resource-Policy'=>'same-origin',
        ]);
    }

    #[Route('/api/boards/{id<\d+>}/{action}', methods: ['POST'])]
    public function change(int $user, int $id, string $action, array $data): JsonResponse
    {
        return new JsonResponse($this->db->atomic(fn() => $this->boards->change($user, $id, $action, $data)));
    }

    #[Route('/api/invitations/{action}', methods: ['POST'])]
    public function respond(int $user, string $action, array $data): JsonResponse
    {
        return new JsonResponse($this->db->atomic(fn() => $this->boards->respond($user, $action, $data)));
    }
}
