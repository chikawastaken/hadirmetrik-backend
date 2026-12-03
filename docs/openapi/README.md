# HadirMetrik API — OpenAPI

Folder ini memuat kontrak API yang disepakati bersama oleh developer backend
(Laravel) dan mobile (Flutter).

| File | Isi |
|------|-----|
| `auth.yaml` | Kontrak minimum untuk health check + autentikasi (login, `/me`, logout). |
| `app.yaml` | Kontrak gabungan terimplementasi: auth + profil + presensi + tugas + HR + cuti/izin/lembur + notifikasi + payroll + PDF slip (OpenAPI 3.1). |

`app.yaml` adalah sumber kebenaran untuk endpoint aplikasi yang sudah berjalan.
`auth.yaml` dipertahankan sebagai subset auth untuk alat yang hanya membutuhkan
health/login/me/logout.

## Cakupan `app.yaml`

- **Auth & profil:** login, change-password, `/me`, profil karyawan.
- **Presensi:** today, events, riwayat, sync batch, koreksi, face enrollment.
- **Tugas:** daftar/detail, progress, submission, komentar, lampiran, review HR.
- **Cuti/izin/lembur:** pengajuan, pembatalan, resubmit, antrean approval.
- **Notifikasi:** inbox, tandai dibaca, tandai semua.
- **Payroll:** periode, generate, review, approval, publikasi massal, penyesuaian, supersede, publikasi per slip.
- **PDF slip:** `GET /salary-statements/{id}/pdf` mengembalikan signed URL 10 menit; `GET /salary-statements/{id}/pdf/download` mengembalikan `application/pdf` tanpa bearer token.

## Cara membuka

- **VS Code / editor:** pasang ekstensi OpenAPI/Swagger untuk preview `auth.yaml`.
- **Swagger Editor:** buka <https://editor.swagger.io> lalu import `auth.yaml`.
- **CLI (opsional):** `npx @redocly/cli lint docs/openapi/auth.yaml`.

Untuk **Try it out**, pilih server `http://localhost:8000` dan pastikan backend
berjalan (`php artisan serve`). Origin localhost/127.0.0.1 dengan port apa pun
serta VS Code Webview diizinkan CORS hanya pada `APP_ENV=local`. Jika konfigurasi
Laravel di-cache, jalankan `php artisan config:clear` lalu mulai ulang server.
Tambahkan URL server production ke `auth.yaml` hanya setelah alamat production
tersedia.

## Ringkasan kontrak

Base path: `/api/v1`. Semua request/response JSON.

| Method | Path | Auth | Fungsi |
|--------|------|------|--------|
| GET | `/api/v1/health` | — | Cek service + koneksi database (`200` sehat, `503` degraded) |
| POST | `/api/v1/login` | — | Login, mengembalikan Sanctum token |
| GET | `/api/v1/me` | Bearer | Profil pengguna terautentikasi |
| POST | `/api/v1/auth/change-password` | Bearer | Ganti password / keluar dari status wajib ganti password |
| POST | `/api/v1/logout` | Bearer | Cabut token yang sedang dipakai |

### Format response

Sukses:

```json
{ "success": true, "data": { }, "message": "opsional" }
```

Error:

```json
{ "success": false, "message": "Kredensial tidak valid.", "errors": { "email": ["..."] } }
```

`errors` hanya ada saat ada detail validasi/kegagalan. Error tingkat framework
(401, 403, 404, 405, 422, 429) memakai envelope error yang sama, sehingga Flutter
cukup menangani satu bentuk error.

### Alur token

1. Flutter memanggil `/login`.
2. Backend mengembalikan `data.token` (Sanctum personal access token) dan `data.expires_at` (default 7 hari, diatur `SANCTUM_EXPIRATION` dalam menit).
3. Flutter menyimpan token di secure storage (**bukan** SharedPreferences).
4. Setiap request terproteksi mengirim `Authorization: Bearer <token>` dan `Accept: application/json`.
5. `/me` dipakai untuk memulihkan sesi saat aplikasi dibuka kembali.
6. `/logout` mencabut token; Flutter menghapus token lokal.

## Smoke test lokal

Jalankan backend (`php artisan serve`), lalu:

```bash
curl -s http://localhost:8000/api/v1/health | jq

curl -s -X POST http://localhost:8000/api/v1/login \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -d '{"identifier":"HM-0001","password":"password"}' | jq

curl -s http://localhost:8000/api/v1/me \
  -H 'Accept: application/json' -H "Authorization: Bearer <TOKEN>" | jq
```

## Aturan pemeliharaan

- `app.yaml` adalah sumber kebenaran untuk endpoint aplikasi yang sudah
  diimplementasikan. Setiap perubahan route/response di `routes/api/v1/*`
  wajib disertai pembaruan `app.yaml` pada PR yang sama.
- `auth.yaml` adalah sumber kebenaran kontrak auth minimum. Setiap perubahan
  pada `routes/api/v1/auth.php` wajib disertai pembaruan file ini (dan
  sebaliknya), lalu diselaraskan ke `app.yaml`.
- Endpoint PDF memakai signed URL, bukan bearer token; jangan menambahkan
  `security` bearer ke route download.
- Contoh nilai di kedua file bersifat fiktif. Jangan pernah menaruh token,
  password, credential asli, atau nominal gaji nyata di dokumentasi.
- Perubahan kontrak yang memutus kompatibilitas harus dibahas bersama tim
  mobile sebelum di-merge.
