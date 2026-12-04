# Google Indexing API — đưa tin lên Google Jobs nhanh

Website tự báo Google mỗi khi tin tuyển dụng thay đổi, để không phải chờ Googlebot quét sitemap.
Tin mới thường lên tab Việc làm của Google sau vài giờ thay vì vài ngày đến vài tuần.

Code: `app/Services/GoogleIndexing.php`. Không cấu hình thì tính năng tự tắt, website chạy như cũ.

## Khi nào website báo Google

| Thao tác trong admin | Thông báo gửi đi |
|---|---|
| Tạo tin ở trạng thái *Đang đăng* | `URL_UPDATED` |
| Sửa tin đang đăng | `URL_UPDATED` |
| Chuyển sang *Đang đăng* | `URL_UPDATED` |
| Chuyển sang *Đã đóng*, *Tạm dừng*, *Bản nháp* | `URL_DELETED` |
| Xoá tin đang đăng | `URL_DELETED` |
| Tin quá hạn nộp, tự chuyển *Hết hạn* | `URL_DELETED` |
| Đổi slug của tin đang đăng | `URL_DELETED` cho URL cũ, `URL_UPDATED` cho URL mới |
| Import Excel | như tạo và sửa ở trên, theo từng dòng |

Tin không đặt hạn nộp vẫn hiện bình thường. Khi tuyển đủ người, chỉ cần chuyển tin sang
**Đã đóng**: trang trả về 404 và Google được báo gỡ tin ngay.

Website gửi thông báo sau khi đã trả trang về cho trình duyệt. Nếu Google lỗi, việc lưu tin vẫn thành công.
Mọi lần gửi được ghi vào `storage/logs/google-indexing.log`.

## Cài đặt (làm một lần)

### 1. Tạo service account trên Google Cloud

1. Vào <https://console.cloud.google.com/>, tạo một project mới (ví dụ `tex-giang-indexing`).
2. *APIs & Services → Library*: tìm **Web Search Indexing API**, bấm **Enable**.
3. *IAM & Admin → Service Accounts → Create service account*: đặt tên, không cần gán role.
4. Mở service account vừa tạo, vào tab *Keys*, chọn *Add key → Create new key → JSON*.
   Trình duyệt sẽ tải về một file `.json`.
5. Ghi lại email của service account, có dạng `ten@project.iam.gserviceaccount.com`.

### 2. Cấp quyền trong Search Console

1. Mở <https://search.google.com/search-console>, chọn property của website tuyển dụng.
2. *Settings → Users and permissions → Add user*: dán email service account,
   chọn quyền **Owner** (bắt buộc là Owner, *Full* không đủ).

### 3. Đưa khoá lên hosting

1. Upload file JSON vào `storage/keys/google-indexing.json`, ngoài thư mục `public/`.
   Thư mục `storage/keys/` đã nằm trong `.gitignore`, **không commit file này**.
2. Thêm vào `.env`:

   ```
   GOOGLE_INDEXING_KEY_FILE=storage/keys/google-indexing.json
   ```

3. `APP_URL` trong `.env` phải là domain thật dạng `https://...`.
   Khi chạy local với `http://127.0.0.1`, website không gửi gì.

### 4. Kiểm tra và gửi các tin đang có

Qua SSH, hoặc *cPanel → Terminal*:

```
php tools/google-indexing.php check
php tools/google-indexing.php publish-all
```

- `check`: đọc file khoá và lấy thử access token.
- `publish-all`: gửi `URL_UPDATED` cho mọi tin đang hiện công khai. Chạy một lần sau khi cài đặt.

## Lệnh khác

```
php tools/google-indexing.php notify https://.../jobs/slug-tin           # báo cập nhật 1 URL
php tools/google-indexing.php notify https://.../jobs/slug-tin deleted   # báo gỡ 1 URL
php tools/google-indexing.php status https://.../jobs/slug-tin           # Google đã nhận lần nào
```

## Lỗi thường gặp

| Log báo | Nguyên nhân |
|---|---|
| `HTTP 403 Permission denied. Failed to verify the URL ownership.` | Service account chưa là **Owner** trong Search Console, hoặc property không khớp domain |
| `HTTP 403 ... API has not been used in project` | Chưa bật Web Search Indexing API ở bước 1.2 |
| `HTTP 429` | Vượt hạn mức 200 thông báo/ngày. Hôm sau sẽ gửi lại được, hoặc xin tăng hạn mức trên Google Cloud |
| `Không lấy được access token` | File khoá sai, thiếu, hoặc giờ máy chủ lệch nhiều. Chạy `check` để xem |

Indexing API chỉ giúp Google **thu thập nhanh hơn**. Tin vẫn phải có JSON-LD JobPosting hợp lệ
và nội dung đầy đủ (mô tả công việc, yêu cầu) thì mới được hiện trên Google Jobs.
