<?php
declare(strict_types=1);

namespace App;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class Telegram
{
    public function __construct(
        public readonly string $clientId,
        private HttpClientInterface $http,
        private CacheInterface $cache
    ) {}

    public function verify(string $token, string $nonce): array
    {
        if (!preg_match('/^[1-9]\d+$/D', $this->clientId) || !$nonce || substr_count($token, '.') !== 2) {
            throw new HttpException(401, 'Не удалось войти через Telegram.');
        }
        $keys = $this->cache->get('telegram.jwks', function (ItemInterface $item): array {
            $item->expiresAfter(900);
            $set = $this->http->request('GET', 'https://oauth.telegram.org/.well-known/jwks.json', [
                'timeout' => 8, 'max_redirects' => 0,
            ])->toArray();
            return array_filter($set['keys'], static fn($key) => $key['kty'] === 'RSA' && $key['alg'] === 'RS256');
        });
        try {
            $claims = JWT::decode($token, JWK::parseKeySet(['keys' => $keys]));
        } catch (\Throwable) {
            throw new HttpException(401, 'Неверная подпись или истёк срок входа.');
        }
        if (($claims->iss ?? '') !== 'https://oauth.telegram.org'
            || ($claims->aud ?? '') !== $this->clientId
            || !is_int($claims->exp ?? null) || $claims->exp <= time()
            || !is_int($claims->iat ?? null) || $claims->iat < time()-600
            || !is_string($claims->nonce ?? null) || !hash_equals($nonce, $claims->nonce)
            || !is_string($claims->sub ?? null) || $claims->sub === '') {
            throw new HttpException(401, 'Недействительное подтверждение Telegram.');
        }
        $photo = $claims->picture ?? null;
        return [
            $claims->sub, isset($claims->id) ? (string)$claims->id : null,
            trim((string)($claims->name ?? '')) ?: 'Пользователь Telegram',
            $claims->preferred_username ?? null,
            is_string($photo) && str_starts_with($photo, 'https://') ? $photo : null,
        ];
    }
}
