<?php

namespace App\Services;

use Google\Auth\Credentials\ServiceAccountCredentials;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class FcmService
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public static function androidNotification(?string $category): array
    {
        $sound = match ($category) {
            'chat' => 'pkg_chat',
            'task', 'submission' => 'pkg_task',
            'verification', 'achievement' => 'pkg_success',
            'attendance', 'reminder' => 'pkg_reminder',
            'announcement', 'material' => 'pkg_info',
            default => null,
        };
        return $sound ? ['channel_id' => $sound.'_v1', 'sound' => $sound]
            : ['channel_id' => 'pkg_aktivitas', 'sound' => 'default'];
    }

    /** @var array<string, array{token: string, expires_at: int}> */
    private static array $accessTokenCache = [];

    /**
     * Send one notification through FCM HTTP v1.
     * Returns false for an invalid/unregistered token so the caller can revoke it.
     */
    public function send(string $token, string $title, string $body, array $data = []): bool
    {
        if (! config('fcm.enabled') || app()->environment('testing') || app()->runningUnitTests()) {
            throw new RuntimeException('FCM disabled.');
        }

        $projectId = (string) config('fcm.project_id');
        $credentialsPath = (string) config('fcm.credentials');
        if ($projectId === '' || $credentialsPath === '' || ! is_readable($credentialsPath)) {
            throw new RuntimeException('Konfigurasi FCM server belum lengkap.');
        }

        $accessToken = $this->accessToken($credentialsPath);
        $http = Http::withToken($accessToken)->acceptJson();
        $caBundle = (string) config('fcm.ca_bundle');
        if ($caBundle !== '' && is_readable($caBundle)) {
            $http = $http->withOptions([
                'curl' => [CURLOPT_CAINFO => $caBundle],
                'verify' => $caBundle,
            ]);
        }

        $response = $http
            ->connectTimeout(3)->timeout(10)->withoutRedirecting()
            ->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'message' => [
                    'token' => $token,
                    'notification' => [
                        'title' => $title,
                        'body' => $body,
                    ],
                    'data' => collect($data)->map(fn ($value) => (string) $value)->all(),
                    'android' => [
                        'priority' => 'high',
                        'notification' => self::androidNotification($data['category'] ?? null),
                    ],
                ],
            ]);

        if ($response->successful()) {
            return true;
        }

        $status = $response->status();
        foreach ((array) $response->json('error.details') as $detail) {
            if ($status === 404 && ($detail['@type'] ?? '') === 'type.googleapis.com/google.firebase.fcm.v1.FcmError'
                && ($detail['errorCode'] ?? '') === 'UNREGISTERED') {
                return false;
            }
        }

        throw new RuntimeException("FCM mengembalikan HTTP {$status}.");
    }

    private function accessToken(string $credentialsPath): string
    {
        $cacheKey = hash('sha256', $credentialsPath);
        $cached = self::$accessTokenCache[$cacheKey] ?? null;
        if ($cached && $cached['expires_at'] > time() + 60) {
            return $cached['token'];
        }

        $credentials = new ServiceAccountCredentials([self::SCOPE], $credentialsPath);
        $client = new \GuzzleHttp\Client(['connect_timeout' => 3, 'timeout' => 10]);
        $auth = $credentials->fetchAuthToken(\Google\Auth\HttpHandler\HttpHandlerFactory::build($client));
        $token = $auth['access_token'] ?? null;
        $expiresIn = (int) ($auth['expires_in'] ?? 3600);
        if (! is_string($token) || $token === '') {
            throw new RuntimeException('Token akses FCM tidak dapat dibuat.');
        }

        self::$accessTokenCache[$cacheKey] = [
            'token' => $token,
            'expires_at' => time() + max(60, $expiresIn),
        ];

        return $token;
    }
}
