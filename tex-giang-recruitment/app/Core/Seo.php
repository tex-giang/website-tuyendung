<?php
declare(strict_types=1);

namespace App\Core;

use App\Models\Branch;

/**
 * SEO: URL tuyệt đối, canonical và dữ liệu có cấu trúc schema.org.
 *
 * Vì sao cần:
 *  - <link rel="canonical"> gộp các URL trùng (?page=, utm_source=...) về một địa chỉ,
 *    tránh Google chia nhỏ tín hiệu trên nhiều bản sao của cùng một trang.
 *  - robots.txt + sitemap.xml cho Google biết đường vào và trang nào còn mới.
 *  - JobPosting JSON-LD giúp tin tuyển dụng đủ điều kiện xuất hiện trong Google Việc làm.
 *
 * URL trong JSON-LD và sitemap phải tuyệt đối, lấy theo APP_URL trong .env
 * chứ không theo $_SERVER['HTTP_HOST'] — Host do client gửi nên có thể bị giả.
 */
final class Seo
{
    private const SCHEMA = 'https://schema.org';
    private const LOGO_PATH = 'assets/images/favicons/icon-512.png';

    // Mã bưu chính các xã có nhà máy tại Đồng Tháp, theo Quyết định 2334/QĐ-BKHCN.
    private const DONG_THAP_POSTAL_CODES = [
        'Tân Hương' => '84608',
        'Bình Phú'  => '84806',
        'Bình Ninh' => '84515',
    ];

    // 34 tỉnh, thành phố sau sắp xếp đơn vị hành chính 2025.
    private const PROVINCES = [
        'Hà Nội', 'Huế', 'Hải Phòng', 'Đà Nẵng', 'Hồ Chí Minh', 'Cần Thơ',
        'Lai Châu', 'Điện Biên', 'Sơn La', 'Lạng Sơn', 'Quảng Ninh', 'Thanh Hóa', 'Nghệ An', 'Hà Tĩnh',
        'Cao Bằng', 'Tuyên Quang', 'Lào Cai', 'Thái Nguyên', 'Phú Thọ', 'Bắc Ninh', 'Hưng Yên', 'Ninh Bình',
        'Quảng Trị', 'Quảng Ngãi', 'Gia Lai', 'Khánh Hòa', 'Lâm Đồng', 'Đắk Lắk', 'Đồng Nai', 'Tây Ninh',
        'Vĩnh Long', 'Đồng Tháp', 'Cà Mau', 'An Giang',
    ];

    /** Gốc website (không có dấu / ở cuối). */
    public static function base(): string
    {
        $configured = rtrim((string) env('APP_URL', ''), '/');
        if ($configured !== '') {
            return $configured;
        }

        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');

        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /** Đường dẫn nội bộ -> URL tuyệt đối. Bỏ query string (?v=mtime của asset()). */
    public static function absolute(string $path = ''): string
    {
        if (preg_match('#^https?://#i', $path) === 1) {
            return $path;
        }

        $clean = (string) (parse_url('/' . ltrim($path, '/'), PHP_URL_PATH) ?: '/');
        $clean = '/' . trim($clean, '/');

        return self::base() . ($clean === '/' ? '/' : $clean);
    }

    /** Canonical của trang hiện tại: bỏ toàn bộ query (bộ lọc, utm, page). */
    public static function canonical(): string
    {
        return self::absolute(url(ltrim(current_path(), '/')));
    }

    /** Gộp nhiều node vào một khối @graph — ít thẻ <script> hơn. */
    public static function tag(array $nodes): string
    {
        $nodes = array_values(array_filter($nodes, static fn(mixed $n): bool => is_array($n) && $n !== []));
        if ($nodes === []) {
            return '';
        }

        $json = json_encode(
            ['@context' => self::SCHEMA, '@graph' => $nodes],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        if ($json === false) {
            return '';
        }

        return '<script type="application/ld+json">' . $json . '</script>';
    }

    // -----------------------------------------------------------------------
    // Node dùng chung
    // -----------------------------------------------------------------------

    /** Tổ chức tuyển dụng. $branch = khu đang hoạt động (lấy địa chỉ trụ sở). */
    public static function organization(?array $branch = null): array
    {
        $node = [
            '@type' => 'Organization',
            '@id'   => self::base() . '/#organization',
            'name'  => settings('legal_name', settings('site_name', 'TEX-GIANG')),
            'url'   => settings('website', self::base()),
            'logo'  => [
                '@type'  => 'ImageObject',
                'url'    => self::absolute(self::LOGO_PATH),
                'width'  => 512,
                'height' => 512,
            ],
        ];

        $email = settings('email');
        if ($email !== '') {
            $node['email'] = $email;
        }

        if ($branch !== null) {
            $node['address'] = self::postalAddress(
                (string) ($branch['address'] ?? ''),
                (string) ($branch['name'] ?? '')
            );
            $phone = trim((string) ($branch['phone'] ?? ''));
            if ($phone !== '') {
                $node['telephone'] = $phone;
            }
        }

        $facebook = settings('facebook');
        if ($facebook !== '' && $facebook !== 'https://www.facebook.com/') {
            $node['sameAs'] = [$facebook];
        }

        return $node;
    }

    public static function website(): array
    {
        return [
            '@type'      => 'WebSite',
            '@id'        => self::base() . '/#website',
            'url'        => self::base() . '/',
            'name'       => settings('site_name', 'Tuyển dụng TEX-GIANG'),
            'inLanguage' => 'vi-VN',
            'publisher'  => ['@id' => self::base() . '/#organization'],
        ];
    }

    /**
     * BreadcrumbList. Mỗi phần tử: [tên, đường dẫn|'' cho trang chủ|null cho trang hiện tại].
     * @param array<int, array{0:string, 1?:string|null}> $items
     */
    public static function breadcrumbs(array $items): array
    {
        $list = [];
        $position = 1;

        foreach ($items as $item) {
            $node = [
                '@type'    => 'ListItem',
                'position' => $position++,
                'name'     => self::plain((string) $item[0]),
            ];

            $path = $item[1] ?? null;
            if ($path !== null) {
                $node['item'] = self::absolute((string) $path);
            }

            $list[] = $node;
        }

        return ['@type' => 'BreadcrumbList', 'itemListElement' => $list];
    }

    /**
     * ItemList cho trang danh sách.
     * @param array<int, array{url:string, name:string}> $entries
     */
    public static function itemList(array $entries, string $name): array
    {
        $list = [];
        $position = 1;

        foreach ($entries as $entry) {
            if (($entry['url'] ?? '') === '') {
                continue;
            }
            $list[] = [
                '@type'    => 'ListItem',
                'position' => $position++,
                'url'      => self::absolute((string) $entry['url']),
                'name'     => self::plain((string) ($entry['name'] ?? '')),
            ];
        }

        if ($list === []) {
            return [];
        }

        return [
            '@type'           => 'ItemList',
            'name'            => self::plain($name),
            'numberOfItems'   => count($list),
            'itemListElement' => $list,
        ];
    }

    // -----------------------------------------------------------------------
    // JobPosting — nguồn của Google Jobs
    // -----------------------------------------------------------------------

    public static function jobPosting(array $job): array
    {
        $url = self::absolute(url('jobs/' . $job['slug']));
        // Tiêu đề trong DB có tiền tố số lượng ("300 Công nhân..."), bỏ khi đưa vào schema.
        $title = self::plain((string) preg_replace('/^\d+\s+/', '', (string) $job['title']));

        $node = [
            '@type'              => 'JobPosting',
            '@id'                => $url . '#jobposting',
            'title'              => $title,
            'description'        => self::descriptionHtml((string) ($job['description'] ?? '')),
            'datePosted'         => self::isoDateTime($job['posted_at'] ?: $job['created_at'] ?? null),
            'hiringOrganization' => [
                '@type'  => 'Organization',
                'name'   => settings('legal_name', settings('site_name', 'TEX-GIANG')),
                'sameAs' => settings('website', self::base()),
                'logo'   => self::absolute(self::LOGO_PATH),
            ],
            'jobLocation'        => self::jobLocation($job),
            'employmentType'     => self::employmentType(
                (string) ($job['employment_type'] ?? ''),
                $title
            ),
            'identifier'         => [
                '@type' => 'PropertyValue',
                'name'  => settings('legal_name', 'TEX-GIANG'),
                'value' => (string) ($job['code'] ?? '') !== '' ? (string) $job['code'] : (string) $job['id'],
            ],
            'directApply'        => true,
            'url'                => $url,
        ];

        $quantity = (int) ($job['quantity'] ?? 0);
        if ($quantity > 0) {
            $node['totalJobOpenings'] = $quantity;
        }

        if (!empty($job['deadline'])) {
            $ts = strtotime((string) $job['deadline'] . ' 23:59:59');
            if ($ts !== false) {
                $node['validThrough'] = date('c', $ts);
            }
        }

        $salary = self::baseSalary($job);
        if ($salary !== []) {
            $node['baseSalary'] = $salary;
        }

        $requirements = self::descriptionHtml((string) ($job['requirements'] ?? ''));
        if ($requirements !== '') {
            $node['qualifications'] = $requirements;
            $node['description'] .= '<p><strong>Yêu cầu ứng viên</strong></p>' . $requirements;
        }

        $experience = self::plain((string) ($job['experience'] ?? ''));
        if ($experience !== '') {
            $node['experienceRequirements'] = $experience;

            // Google cần thấy yêu cầu kinh nghiệm trong description.
            $descriptionText = self::plain((string) preg_replace(
                '~</?(?:p|br|li)\b[^>]*>~i',
                ' ',
                $node['description']
            ));
            $experiencePattern = '/(?<![\p{L}\p{N}])' . preg_quote($experience, '/') . '(?![\p{L}\p{N}])/iu';
            if (preg_match($experiencePattern, $descriptionText) !== 1) {
                $node['description'] .= '<p><strong>Kinh nghiệm:</strong> ' . e($experience) . '</p>';
            }
        }

        $benefits = self::descriptionHtml((string) ($job['benefits'] ?? ''));
        if ($benefits !== '') {
            $node['jobBenefits'] = $benefits;
            $node['description'] .= '<p><strong>Quyền lợi</strong></p>' . $benefits;
        }

        return $node;
    }

    /**
     * Nơi làm việc. Ưu tiên "Địa điểm làm việc" của tin (đúng chữ hiển thị trên trang,
     * ví dụ lô cụ thể trong KCN), thiếu thì lấy địa chỉ nhà máy.
     * "Nhà máy X – địa chỉ" được tách: phần trước dấu gạch thành Place.name.
     * @return array<string, mixed>
     */
    private static function jobLocation(array $job): array
    {
        $location = trim((string) ($job['location'] ?? ''));
        $branchAddress = trim((string) ($job['branch_address'] ?? ''));
        $branchName = trim((string) ($job['branch_name'] ?? ''));

        [$name, $address] = self::splitPlaceName($location);
        // Địa điểm của tin chỉ là tên ngắn (không có dấu phẩy) thì dùng địa chỉ nhà máy.
        if (!str_contains($address, ',') && $branchAddress !== '') {
            if ($name === '' && preg_match('/^(Nhà máy|Xí nghiệp|Văn phòng|Chi nhánh)\s/iu', $address) === 1) {
                $name = $address;
            }
            [, $address] = self::splitPlaceName($branchAddress);
        }
        if ($name === '' && $branchName !== '') {
            $name = preg_match('/^(Nhà máy|Xí nghiệp|Văn phòng|Chi nhánh)\s/iu', $branchName) === 1
                ? $branchName
                : 'Nhà máy ' . $branchName;
        }

        $place = ['@type' => 'Place'];
        if ($name !== '') {
            $place['name'] = self::plain($name);
        }
        $place['address'] = self::postalAddress($address, $branchName);

        return $place;
    }

    /**
     * "Nhà máy Tân Hương – Lô BI-8, đường D3, …" -> ['Nhà máy Tân Hương', 'Lô BI-8, đường D3, …'].
     * Chỉ tách khi phần đầu là tên cơ sở và không chứa dấu phẩy.
     * @return array{0: string, 1: string}
     */
    private static function splitPlaceName(string $text): array
    {
        $text = trim($text);
        if (preg_match('/^([^,]{2,80}?)\s+[–—-]\s+(.+)$/u', $text, $m) === 1
            && preg_match('/^(Nhà máy|Xí nghiệp|Văn phòng|Chi nhánh|Trụ sở|Kho|Xưởng)\s/iu', $m[1]) === 1) {
            return [trim($m[1]), trim($m[2])];
        }

        return ['', $text];
    }

    /**
     * Tách địa chỉ một dòng thành các trường của PostalAddress:
     *   "Lô BI-8, đường D3, KCN Tân Hương, Xã Tân Hương, Tỉnh Đồng Tháp[, Việt Nam]"
     *   -> streetAddress "Lô BI-8, đường D3, KCN Tân Hương", addressLocality "Tân Hương",
     *      addressRegion "Đồng Tháp", postalCode "84608", addressCountry "VN".
     * Có hay không có "Việt Nam" ở cuối đều được; xã/tỉnh/quốc gia không lặp lại trong streetAddress.
     * @return array<string, mixed>
     */
    private static function postalAddress(string $address, string $fallbackLocality = ''): array
    {
        $node = ['@type' => 'PostalAddress'];

        $parts = array_values(array_filter(
            array_map(static fn(string $p): string => trim($p, " \t\n\r\0\x0B."), explode(',', $address)),
            static fn(string $p): bool => $p !== ''
        ));

        // Quốc gia ở cuối (có hoặc không) — luôn ghi addressCountry = VN.
        if ($parts !== [] && preg_match('/^(?:Việt\s*Nam|Viet\s*Nam|Vietnam|VN)$/iu', (string) end($parts)) === 1) {
            array_pop($parts);
        }

        // Tỉnh / thành phố.
        $region = '';
        if ($parts !== []) {
            $region = self::regionName((string) end($parts));
            if ($region !== '') {
                array_pop($parts);
            }
        }

        // Xã / phường / đặc khu ngay trước tỉnh.
        $locality = '';
        if ($parts !== [] && $region !== '') {
            $candidate = (string) end($parts);
            if (preg_match('/^(?:Xã|Phường|Thị trấn|Đặc khu)\s+(.+)$/iu', $candidate, $m) === 1) {
                $locality = trim($m[1]);
                array_pop($parts);
            } elseif (isset(self::DONG_THAP_POSTAL_CODES[self::titleCase($candidate)])) {
                // Địa chỉ cũ chỉ ghi tên xã không có chữ "Xã".
                $locality = self::titleCase($candidate);
                array_pop($parts);
            }
        }

        $street = implode(', ', $parts);
        if ($street !== '') {
            $node['streetAddress'] = $street;
        }

        if ($locality === '' && $fallbackLocality !== '') {
            $locality = $fallbackLocality;
        }
        if ($locality !== '') {
            $node['addressLocality'] = $locality;
        }
        if ($region !== '') {
            $node['addressRegion'] = $region;
        }

        $commune = self::titleCase($locality);
        if ($region === 'Đồng Tháp' && isset(self::DONG_THAP_POSTAL_CODES[$commune])) {
            $node['postalCode'] = self::DONG_THAP_POSTAL_CODES[$commune];
        }

        $node['addressCountry'] = 'VN';

        return $node;
    }

    /** "Tỉnh Đồng Tháp" / "Đồng Tháp" / "TP. Hồ Chí Minh" -> tên tỉnh; không phải tỉnh -> ''. */
    private static function regionName(string $part): string
    {
        $name = trim((string) preg_replace('/^(?:Tỉnh|Thành phố|TP\.?)\s*/iu', '', $part));
        $hasPrefix = $name !== $part;

        foreach (self::PROVINCES as $province) {
            if (self::sameName($name, $province)) {
                return $province;
            }
        }

        return $hasPrefix ? $name : '';
    }

    private static function sameName(string $a, string $b): bool
    {
        // So không phân biệt hoa thường và kiểu bỏ dấu "Hoá"/"Hóa".
        $normalize = static fn(string $s): string => str_replace(
            ['oá', 'oà', 'oả', 'oã', 'oạ', 'uý', 'uỳ', 'uỷ', 'uỹ', 'uỵ'],
            ['óa', 'òa', 'ỏa', 'õa', 'ọa', 'úy', 'ùy', 'ủy', 'ũy', 'ụy'],
            mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)), 'UTF-8')
        );

        return $normalize($a) === $normalize($b);
    }

    private static function titleCase(string $value): string
    {
        return mb_convert_case(trim($value), MB_CASE_TITLE, 'UTF-8');
    }

    /** @return array<string, mixed> */
    private static function baseSalary(array $job): array
    {
        $min = (int) ($job['salary_min'] ?? 0);
        $max = (int) ($job['salary_max'] ?? 0);

        if ($min <= 0 && $max <= 0) {
            return [];
        }

        $value = ['@type' => 'QuantitativeValue', 'unitText' => 'MONTH'];

        if ($min > 0 && $max > 0 && $min !== $max) {
            $value['minValue'] = $min;
            $value['maxValue'] = $max;
        } else {
            $value['value'] = $min > 0 ? $min : $max;
        }

        return [
            '@type'    => 'MonetaryAmount',
            'currency' => 'VND',
            'value'    => $value,
        ];
    }

    /** Nhãn tiếng Việt trong DB -> employmentType của schema.org. */
    private static function employmentType(string $label, string $title = ''): string
    {
        $hay = mb_strtolower($label . ' ' . $title, 'UTF-8');

        return match (true) {
            str_contains($hay, 'thực tập'),
            str_contains($hay, 'học nghề'),
            str_contains($hay, 'học việc') => 'INTERN',
            str_contains($hay, 'bán thời gian'),
            str_contains($hay, 'part-time') => 'PART_TIME',
            str_contains($hay, 'thời vụ'),
            str_contains($hay, 'tạm thời') => 'TEMPORARY',
            str_contains($hay, 'cộng tác'),
            str_contains($hay, 'freelance') => 'CONTRACTOR',
            default => 'FULL_TIME',
        };
    }

    // -----------------------------------------------------------------------
    // NewsArticle — bài tin tức
    // -----------------------------------------------------------------------

    public static function article(array $post): array
    {
        $url = self::absolute(url('news/' . $post['slug']));

        $node = [
            '@type'            => 'NewsArticle',
            '@id'              => $url . '#article',
            'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => $url],
            'headline'         => self::plain((string) $post['title']),
            'datePublished'    => self::isoDateTime($post['published_at'] ?: $post['created_at'] ?? null),
            'dateModified'     => self::isoDateTime($post['updated_at'] ?? null),
            'inLanguage'       => 'vi-VN',
            'url'              => $url,
            'author'           => [
                '@type' => 'Organization',
                'name'  => settings('legal_name', settings('site_name', 'TEX-GIANG')),
                'url'   => self::base() . '/',
            ],
            'publisher'        => ['@id' => self::base() . '/#organization'],
        ];

        $excerpt = self::plain((string) ($post['excerpt'] ?? ''));
        if ($excerpt !== '') {
            $node['description'] = $excerpt;
        }

        $image = trim((string) ($post['image_path'] ?? ''));
        if ($image !== '') {
            $node['image'] = [self::absolute(asset(ltrim($image, '/')))];
        }

        $section = self::plain((string) ($post['category_name'] ?? ''));
        if ($section !== '') {
            $node['articleSection'] = $section;
        }

        return $node;
    }

    // -----------------------------------------------------------------------
    // Tiện ích
    // -----------------------------------------------------------------------

    /** Bỏ thẻ HTML, gộp khoảng trắng — dùng cho các trường chỉ nhận text. */
    public static function plain(string $value): string
    {
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * Mô tả dạng HTML cho JobPosting: giữ HTML nếu nội dung là HTML (CKEditor),
     * còn text thuần thì tách đoạn thành <p>.
     */
    private static function descriptionHtml(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }

        if ($text !== strip_tags($text)) {
            return sanitize_html($text);
        }

        $html = '';
        foreach (preg_split('/\R{2,}/u', $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            $html .= '<p>' . nl2br(htmlspecialchars($paragraph, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
        }

        return $html;
    }

    private static function isoDateTime(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return date('c');
        }

        $ts = strtotime($value);

        return $ts === false ? date('c') : date('c', $ts);
    }
}
