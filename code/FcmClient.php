<?php

namespace App\Push;

use App\Models\PushDevice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Firebase Cloud Messaging (HTTP v1) for the school's Android app, without the Google SDK:
 * a JWT signed with the service account's private key (RS256, openssl) is swapped for an
 * OAuth access token, which is cached for up to 55 minutes.
 */
class FcmClient
{
    public const CACHE_KEY = 'push.fcm_access_token';

    /** Requests to Firebase in flight at once. */
    public const CONCURRENCY = 50;

    public const TIMEOUT = 8;

    public const CONNECT_TIMEOUT = 3;

    /** Exception code for "try again later" problems while signing in to Google. */
    public const TRANSIENT = 503;

    /**
     * @param  array<string, mixed>  $httpOptions  extra Guzzle options for the Firebase requests (the load test passes a simulated network)
     */
    public function __construct(protected array $httpOptions = []) {}

    /**
     * The signed JWT that asks Google for an access token.
     *
     * @param  array{client_email: string, private_key: string, token_uri: string}  $account
     */
    public static function buildJwt(array $account, ?int $now = null): string
    {
        $now ??= time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        $claims = [
            'iss' => $account['client_email'],
            'scope' => PushConfig::FCM_SCOPE,
            'aud' => $account['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ];
        $input = self::b64((string) json_encode($header, JSON_UNESCAPED_SLASHES)).'.'.self::b64((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
        $key = openssl_pkey_get_private($account['private_key']);
        $signature = '';
        if ($key === false || ! openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The Firebase private key could not sign the request.');
        }

        return $input.'.'.self::b64((string) $signature);
    }

    public static function b64(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @param  array{client_email: string, private_key: string, token_uri: string}  $account
     */
    public function accessToken(array $account): string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached) && ($cached['for'] ?? null) === $account['client_email'] && is_string($cached['token'] ?? null)) {
            return $cached['token'];
        }
        try {
            $response = Http::withOptions($this->httpOptions)->asForm()->timeout(10)->connectTimeout(5)->post($account['token_uri'], [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => self::buildJwt($account),
            ]);
        } catch (ConnectionException) {
            throw new RuntimeException('Could not reach Google to sign in to Firebase.', self::TRANSIENT);
        }
        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            $error = $response->json('error_description') ?? $response->json('error');

            throw new RuntimeException('Google refused the Firebase service account: '.(is_string($error) ? $error : 'HTTP '.$response->status()),
                in_array($response->status(), PushOutcome::TRANSIENT_STATUSES, true) ? self::TRANSIENT : 0);
        }
        // Google's tokens last an hour; keep it a little less.
        $ttl = max(60, min(3300, (int) $response->json('expires_in', 3600) - 300));
        Cache::put(self::CACHE_KEY, ['for' => $account['client_email'], 'token' => $token], $ttl);

        return $token;
    }

    public static function forgetAccessToken(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * The FCM v1 message for one phone.
     *
     * @param  array{title: string, body: string, url: string, urgent?: bool}  $payload
     * @return array<string, mixed>
     */
    public static function message(string $token, array $payload): array
    {
        $urgent = (bool) ($payload['urgent'] ?? false);

        return [
            'message' => [
                'token' => $token,
                'notification' => ['title' => $payload['title'], 'body' => $payload['body']],
                'data' => ['url' => $payload['url'], 'urgent' => $urgent ? '1' : '0'],
                'android' => [
                    'priority' => $urgent ? 'HIGH' : 'NORMAL',
                    'ttl' => '86400s',
                    'notification' => ['channel_id' => 'school', 'sound' => 'default'],
                ],
            ],
        ];
    }

    /**
     * Send to many Android phones at once: requests run side by side (CONCURRENCY at a time)
     * with one access token. Returns item key => outcome. A 401 (token stopped working early)
     * gets a fresh token and one more try for those phones.
     *
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $account
     * @param  array<int, array{device: PushDevice, payload: array{title: string, body: string, url: string, urgent?: bool}}>  $items
     * @return array<int, PushOutcome>
     */
    public function sendMany(array $account, array $items): array
    {
        if ($items === []) {
            return [];
        }
        $outcomes = [];
        foreach ([false, true] as $retried) {
            try {
                $token = $this->accessToken($account);
            } catch (RuntimeException $e) {
                $outcome = $e->getCode() === self::TRANSIENT ? PushOutcome::retry($e->getMessage()) : PushOutcome::failed($e->getMessage());

                return $outcomes + array_map(fn () => $outcome, $items);
            }
            $results = $this->pool($account['project_id'], $token, $items);
            $unauthorised = array_keys(array_filter($results, fn ($r) => $r === null));
            $outcomes = array_filter($results) + $outcomes;
            if ($unauthorised === []) {
                break;
            }
            self::forgetAccessToken();
            $items = array_intersect_key($items, array_flip($unauthorised));
            if ($retried) {
                foreach ($unauthorised as $key) {
                    $outcomes[$key] = PushOutcome::failed('Firebase error 401: the access token was refused');
                }
            }
        }

        return $outcomes;
    }

    /**
     * One round of concurrent requests. null = 401 (try again with a new token).
     *
     * @param  array<int, array{device: PushDevice, payload: array{title: string, body: string, url: string, urgent?: bool}}>  $items
     * @return array<int, PushOutcome|null>
     */
    protected function pool(string $projectId, string $token, array $items): array
    {
        $url = 'https://fcm.googleapis.com/v1/projects/'.$projectId.'/messages:send';
        try {
            $responses = Http::pool(function (Pool $pool) use ($items, $token, $url) {
                foreach ($items as $key => $item) {
                    $pool->as((string) $key)->withOptions($this->httpOptions)->withToken($token)->acceptJson()
                        ->timeout(self::TIMEOUT)->connectTimeout(self::CONNECT_TIMEOUT)
                        ->post($url, self::message($item['device']->token, $item['payload']));
                }
            }, self::CONCURRENCY);
        } catch (Throwable $e) {
            report($e);

            return array_map(fn () => PushOutcome::retry('Could not reach Firebase'), $items);
        }

        $results = [];
        foreach (array_keys($items) as $key) {
            $response = $responses[$key] ?? $responses[(string) $key] ?? null;
            $results[$key] = $response instanceof Response ? self::classify($response) : PushOutcome::retry('Could not reach Firebase');
        }

        return $results;
    }

    /**
     * SENT, DEAD (the app was removed or the token expired: delete it), RETRY (busy / rate
     * limited), FAILED (will never work, e.g. a bad request or another project's token) or
     * null for 401.
     */
    public static function classify(Response $response): ?PushOutcome
    {
        if ($response->successful()) {
            return PushOutcome::sent();
        }
        $status = $response->status();
        if ($status === 401) {
            return null;
        }
        $codes = collect((array) $response->json('error.details', []))->pluck('errorCode')->filter()->all();
        $message = (string) $response->json('error.message');
        if ($status === 404 || in_array('UNREGISTERED', $codes, true)
            || ($status === 400 && str_contains(strtolower($message), 'registration token'))) {
            return PushOutcome::dead();
        }
        $error = 'Firebase error '.$status.': '.($message !== '' ? mb_substr($message, 0, 200) : (string) $response->json('error.status'));
        if (in_array($status, PushOutcome::TRANSIENT_STATUSES, true)) {
            return PushOutcome::retry($error, PushOutcome::parseRetryAfter($response->header('Retry-After')));
        }

        return PushOutcome::failed($error);
    }
}
