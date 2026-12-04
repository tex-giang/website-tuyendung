<?php
/**
 * Công cụ dòng lệnh cho Google Indexing API.
 *
 *   php tools/google-indexing.php check                 Kiểm tra cấu hình + lấy thử access token
 *   php tools/google-indexing.php publish-all           Báo Google mọi tin đang hiện công khai (URL_UPDATED)
 *   php tools/google-indexing.php notify <url> [deleted] Gửi thông báo cho một URL
 *   php tools/google-indexing.php status <url>          Xem lần thông báo gần nhất Google ghi nhận
 *
 * Dùng "publish-all" một lần sau khi cấu hình xong để gửi các tin đang đăng sẵn.
 * Hạn mức mặc định của Google: 200 thông báo/ngày.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Seo;
use App\Models\Job;
use App\Services\GoogleIndexing;

$command = $argv[1] ?? '';

$print = static function (string $label, array $result): void {
    echo sprintf("%-5s HTTP %-3d %s  %s\n", $result['ok'] ? 'OK' : 'LỖI', $result['status'], $label, $result['ok'] ? '' : $result['message']);
};

if (!GoogleIndexing::isConfigured()) {
    $file = GoogleIndexing::keyFile();
    fwrite(STDERR, $file === ''
        ? "Chưa đặt GOOGLE_INDEXING_KEY_FILE trong .env.\n"
        : "Không đọc được file khoá service account: {$file}\n");
    exit(1);
}

switch ($command) {
    case 'check':
        echo 'APP_URL: ' . Seo::base() . "\n";
        echo 'Tự gửi khi lưu tin: ' . (GoogleIndexing::isEnabled() ? 'CÓ' : 'KHÔNG (APP_URL phải là https://domain-thật)') . "\n";
        $token = GoogleIndexing::accessToken();
        echo $token !== null
            ? "Lấy access token: OK — file khoá hợp lệ.\n"
            : "Lấy access token: THẤT BẠI — xem log lỗi PHP.\n";
        exit($token !== null ? 0 : 1);

    case 'publish-all':
        if (!GoogleIndexing::isEnabled()) {
            fwrite(STDERR, 'APP_URL đang là ' . Seo::base() . " — chỉ gửi khi APP_URL là https://domain-thật.\n");
            exit(1);
        }
        Job::syncExpired();
        $jobs = Job::paginate(['sort' => 'newest'], 1, 500)['items'];
        $failed = 0;
        foreach ($jobs as $job) {
            $url = GoogleIndexing::jobUrl((string) $job['slug']);
            $result = GoogleIndexing::notify($url, GoogleIndexing::UPDATED);
            $print($url, $result);
            $failed += $result['ok'] ? 0 : 1;
        }
        echo 'Đã gửi ' . count($jobs) . ' tin, lỗi ' . $failed . ".\n";
        exit($failed > 0 ? 1 : 0);

    case 'notify':
        $url = (string) ($argv[2] ?? '');
        if (preg_match('#^https://#', $url) !== 1) {
            fwrite(STDERR, "Cần URL đầy đủ, ví dụ: https://tuyendung.tex-giang.com.vn/jobs/slug-tin\n");
            exit(1);
        }
        $type = in_array(strtolower((string) ($argv[3] ?? '')), ['deleted', 'delete', 'url_deleted'], true)
            ? GoogleIndexing::DELETED
            : GoogleIndexing::UPDATED;
        $result = GoogleIndexing::notify($url, $type);
        $print($type . ' ' . $url, $result);
        exit($result['ok'] ? 0 : 1);

    case 'status':
        $url = (string) ($argv[2] ?? '');
        $result = GoogleIndexing::metadata($url);
        echo ($result['ok'] ? '' : 'LỖI HTTP ' . $result['status'] . ': ') . $result['message'] . "\n";
        exit($result['ok'] ? 0 : 1);

    default:
        echo "Cách dùng:\n"
            . "  php tools/google-indexing.php check\n"
            . "  php tools/google-indexing.php publish-all\n"
            . "  php tools/google-indexing.php notify <url> [deleted]\n"
            . "  php tools/google-indexing.php status <url>\n";
        exit($command === '' ? 0 : 1);
}
