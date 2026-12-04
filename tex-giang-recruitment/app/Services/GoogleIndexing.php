<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Seo;

/**
 * Google Indexing API: báo Google ngay khi tin tuyển dụng được đăng, sửa hoặc gỡ,
 * thay vì chờ Googlebot tự quét sitemap (có thể mất nhiều ngày).
 *
 * Google chỉ nhận API này cho trang có JobPosting (hoặc BroadcastEvent) —
 * đúng với trang chi tiết /jobs/{slug}.
 *
 * Cấu hình (.env):
 *   GOOGLE_INDEXING_KEY_FILE=storage/keys/google-indexing.json
 * File JSON là khoá của service account trên Google Cloud; email của service account
 * phải được thêm làm "Chủ sở hữu" (Owner) của property trong Search Console.
 * Không cấu hình thì mọi hàm ở đây không làm gì — website vẫn chạy bình thường.
 *
 * Gọi API sau khi đã trả trang cho người dùng (hàm shutdown), lỗi chỉ ghi log:
 * lưu tin trong admin không bao giờ bị chậm hay hỏng vì Google.
 * Nhật ký: storage/logs/google-indexing.log
 */
final class GoogleIndexing
{
    public const UPDATED = 'URL_UPDATED';
    public const DELETED = 'URL_DELETED';

    private const SCOPE = 'https://www.googleapis.com/auth/indexing';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const PUBLISH_URL = 'https://indexing.googleapis.com/v3/urlNotifications:publish';
    private const METADATA_URL = 'https://indexing.googleapis.com/v3/urlNotifications/metadata';
    private const TIMEOUT = 8;

    /** @var array<string, string> url => URL_UPDATED|URL_DELETED, chờ gửi cuối request. */
    private static array $queue = [];
    private static bool $shutdownRegistered = false;
    private static ?array $credentials = null;
    private static ?string $token = null;
    private static int $tokenExpires = 0;

    // -----------------------------------------------------------------------
    // Cấu hình
    // -----------------------------------------------------------------------

    public static function keyFile(): string
    {
        $path = trim((string) env('GOOGLE_INDEXING_KEY_FILE', ''));
        if ($path === '') {
            return '';
        }
        // Đường dẫn tương đối tính từ thư mục gốc dự án.
        if (preg_match('#^([a-zA-Z]:[\\\\/]|/)#', $path) !== 1) {
            $path = BASE_PATH . '/' . ltrim($path, '/\\');
        }
        return $path;
    }

    /** Đã có file khoá service account hợp lệ chưa. */
    public static function isConfigured(): bool
    {
        return self::credentials() !== null;
    }

    /**
     * Chỉ gửi khi APP_URL là domain thật (https, không phải localhost) —
     * tránh báo Google các URL 127.0.0.1 khi chạy thử trên máy.
     */
    public static function isEnabled(): bool
    {
        if (!self::isConfigured()) {
            return false;
        }
        $base = Seo::base();
        $host = strtolower((string) parse_url($base, PHP_URL_HOST));

        return str_starts_with($base, 'https://')
            && $host !== ''
            && $host !== 'localhost'
            && !str_ends_with($host, '.localhost')
            && !str_ends_with($host, '.test')
            && filter_var($host, FILTER_VALIDATE_IP) === false;
    }

    // -----------------------------------------------------------------------
    // Tin tuyển dụng
    // -----------------------------------------------------------------------

    /** URL công khai của tin — phải trùng với url trong JobPosting. */
    public static function jobUrl(string $slug): string
    {
        return Seo::absolute(url('jobs/' . $slug));
    }

    /** Tin có đang hiện công khai không (cùng điều kiện với Job::publicWhere). */
    public static function isPublic(?array $job): bool
    {
        if ($job === null || ($job['status'] ?? '') !== 'published' || !empty($job['deleted_at'])) {
            return false;
        }
        $deadline = trim((string) ($job['deadline'] ?? ''));

        return $deadline === '' || substr($deadline, 0, 10) >= date('Y-m-d');
    }

    /**
     * So trạng thái tin trước/sau khi lưu rồi xếp hàng thông báo phù hợp:
     *  - đang hiện công khai            -> URL_UPDATED (tin mới hoặc nội dung đổi)
     *  - trước hiện, giờ không hiện     -> URL_DELETED (đóng, tạm dừng, hết hạn, xoá)
     *  - đổi slug khi đang hiện          -> URL_DELETED cho URL cũ
     * $before = null khi tạo mới; $after = null khi xoá.
     */
    public static function jobChanged(?array $before, ?array $after): void
    {
        if (!self::isEnabled()) {
            return;
        }

        $wasPublic = self::isPublic($before);
        $isPublic = self::isPublic($after);
        $oldSlug = (string) ($before['slug'] ?? '');
        $newSlug = (string) ($after['slug'] ?? '');

        if ($wasPublic && $oldSlug !== '' && (!$isPublic || $oldSlug !== $newSlug)) {
            self::queue(self::jobUrl($oldSlug), self::DELETED);
        }
        if ($isPublic && $newSlug !== '') {
            self::queue(self::jobUrl($newSlug), self::UPDATED);
        }
    }

    /** Các tin vừa bị chuyển sang "Hết hạn" tự động. @param list<string> $slugs */
    public static function jobsRemoved(array $slugs): void
    {
        if (!self::isEnabled()) {
            return;
        }
        foreach ($slugs as $slug) {
            if ($slug !== '') {
                self::queue(self::jobUrl($slug), self::DELETED);
            }
        }
    }

    // -----------------------------------------------------------------------
    // Hàng đợi: gửi sau khi đã trả response
    // -----------------------------------------------------------------------

    public static function queue(string $url, string $type): void
    {
        self::$queue[$url] = $type;

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'flush']);
        }
    }

    /** Gửi mọi thông báo đang chờ. Tự gọi khi kết thúc request. */
    public static function flush(): void
    {
        if (self::$queue === []) {
            return;
        }
        $pending = self::$queue;
        self::$queue = [];

        if (PHP_SAPI !== 'cli') {
            // Ghi session trước rồi trả trang cho trình duyệt, sau đó mới gọi Google.
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            ignore_user_abort(true);
        }

        foreach ($pending as $url => $type) {
            self::notify($url, $type);
        }
    }

    // -----------------------------------------------------------------------
    // Gọi API
    // -----------------------------------------------------------------------

    /**
     * Gửi một thông báo ngay. Không ném lỗi.
     * @return array{ok: bool, status: int, message: string}
     */
    public static function notify(string $url, string $type = self::UPDATED): array
    {
        if (!in_array($type, [self::UPDATED, self::DELETED], true)) {
            return self::log($url, $type, ['ok' => false, 'status' => 0, 'message' => 'Loại thông báo không hợp lệ.']);
        }

        $token = self::accessToken();
        if ($token === null) {
            return self::log($url, $type, ['ok' => false, 'status' => 0, 'message' => 'Không lấy được access token (xem log lỗi PHP).']);
        }

        $response = self::http('POST', self::PUBLISH_URL, json_encode(['url' => $url, 'type' => $type]) ?: '', [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $token,
        ]);

        return self::log($url, $type, self::result($response));
    }

    /**
     * Lần thông báo gần nhất Google ghi nhận cho URL.
     * @return array{ok: bool, status: int, message: string}
     */
    public static function metadata(string $url): array
    {
        $token = self::accessToken();
        if ($token === null) {
            return ['ok' => false, 'status' => 0, 'message' => 'Không lấy được access token.'];
        }

        $response = self::http('GET', self::METADATA_URL . '?url=' . rawurlencode($url), null, [
            'Authorization: Bearer ' . $token,
        ]);

        return self::result($response);
    }

    /** Access token OAuth2 của service account (JWT RS256), dùng lại tới khi gần hết hạn. */
    public static function accessToken(): ?string
    {
        if (self::$token !== null && time() < self::$tokenExpires) {
            return self::$token;
        }

        $credentials = self::credentials();
        if ($credentials === null) {
            return null;
        }

        $now = time();
        $header = ['alg' => 'RS256', 'typ' => 'JWT'];
        if (!empty($credentials['private_key_id'])) {
            $header['kid'] = $credentials['private_key_id'];
        }
        $claims = [
            'iss'   => $credentials['client_email'],
            'scope' => self::SCOPE,
            'aud'   => self::TOKEN_URL,
            'iat'   => $now,
            'exp'   => $now + 3600,
        ];

        $unsigned = self::base64Url((string) json_encode($header)) . '.' . self::base64Url((string) json_encode($claims));
        $key = openssl_pkey_get_private((string) $credentials['private_key']);
        if ($key === false || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            error_log('[GOOGLE-INDEXING] Không ký được JWT — private_key trong file khoá không hợp lệ.');
            return null;
        }
        $jwt = $unsigned . '.' . self::base64Url($signature);

        $response = self::http('POST', self::TOKEN_URL, http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]), ['Content-Type: application/x-www-form-urlencoded']);

        $data = json_decode($response['body'], true);
        if ($response['status'] !== 200 || !is_array($data) || empty($data['access_token'])) {
            error_log('[GOOGLE-INDEXING] Lấy token thất bại (HTTP ' . $response['status'] . '): '
                . ($response['error'] !== '' ? $response['error'] : mb_substr($response['body'], 0, 300)));
            return null;
        }

        self::$token = (string) $data['access_token'];
        self::$tokenExpires = $now + max(60, (int) ($data['expires_in'] ?? 3600)) - 60;

        return self::$token;
    }

    // -----------------------------------------------------------------------
    // Nội bộ
    // -----------------------------------------------------------------------

    /** @return array{client_email: string, private_key: string, private_key_id?: string}|null */
    private static function credentials(): ?array
    {
        if (self::$credentials !== null) {
            return self::$credentials;
        }

        $file = self::keyFile();
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || empty($data['client_email']) || empty($data['private_key'])) {
            error_log('[GOOGLE-INDEXING] File khoá thiếu client_email/private_key: ' . $file);
            return null;
        }

        return self::$credentials = $data;
    }

    /**
     * @param list<string> $headers
     * @return array{status: int, body: string, error: string}
     */
    private static function http(string $method, string $url, ?string $body, array $headers): array
    {
        if (!function_exists('curl_init')) {
            return ['status' => 0, 'body' => '', 'error' => 'PHP chưa bật extension curl.'];
        }

        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);

        $responseBody = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);

        return [
            'status' => $status,
            'body'   => is_string($responseBody) ? $responseBody : '',
            'error'  => $error,
        ];
    }

    /**
     * @param array{status: int, body: string, error: string} $response
     * @return array{ok: bool, status: int, message: string}
     */
    private static function result(array $response): array
    {
        $ok = $response['status'] === 200;
        $message = $response['error'];
        if ($message === '') {
            $data = json_decode($response['body'], true);
            $message = $ok
                ? (string) json_encode($data['urlNotificationMetadata'] ?? $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                : (string) ($data['error']['message'] ?? mb_substr($response['body'], 0, 300));
        }

        return ['ok' => $ok, 'status' => $response['status'], 'message' => $message];
    }

    /**
     * @param array{ok: bool, status: int, message: string} $result
     * @return array{ok: bool, status: int, message: string}
     */
    private static function log(string $url, string $type, array $result): array
    {
        $line = sprintf(
            "[%s] %s %s %s HTTP %d %s\n",
            date('Y-m-d H:i:s'),
            $result['ok'] ? 'OK  ' : 'FAIL',
            $type,
            $url,
            $result['status'],
            $result['ok'] ? '' : $result['message']
        );
        $dir = BASE_PATH . '/storage/logs';
        if (is_dir($dir) && is_writable($dir)) {
            @file_put_contents($dir . '/google-indexing.log', $line, FILE_APPEND | LOCK_EX);
        } elseif (!$result['ok']) {
            error_log('[GOOGLE-INDEXING] ' . trim($line));
        }

        return $result;
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
