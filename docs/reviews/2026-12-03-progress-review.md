# Review Progress HadirMetrik — 2026-12-03

**Repo:** `hadirmetrik-backend` (+ spot-check `HadirMetrik`)
**Cakupan:** `docs/roadmap.md`, `docs/architecture.md`, `docs/adr/`, `docs/openapi/`, `docs/pr/`, `docs/superpowers/plans/`, kode `app/Modules`, route, dan test.
**Metode:** review dokumen + spot-check ke kode. Bukan audit ulang seluruh implementasi.
**HEAD backend saat review:** `578b5e9` (`main`), branch PR #46 `feature/payroll-absence-deduction`.
**HEAD Flutter saat review:** `a1b5234` (`main`), branch PR #29 `feature/salary-pdf-download`.

---

## 1. Ringkasan status per fase

| Phase | Status dokumen | Kenyataan di repo | Catatan |
|---|---|---|---|
| 0 — Fondasi | Selesai | Selesai | Kontrak gabungan `docs/openapi/app.yaml`. |
| 1 — M1 Auth | Selesai | Selesai | Login, undangan, secure storage, session restore, token 7 hari. |
| 2 — M2 Identitas | Selesai | Selesai | Profil karyawan + HR create employee. |
| 3 — M3 Presensi | Selesai (MVP) | Selesai | Presensi online/offline, koreksi, geofence; geofence server dan kalender libur belum. |
| 4 — M4 Wajah & Offline | Backend + sync selesai | Sync selesai; face belum produksi | Enrollment tetap `pending`; model/liveness belum ada. |
| 5 — M5 Tugas | Backend + Flutter selesai | Selesai | Notifikasi event tugas belum dibuat. |
| 6 — M6 Cuti/Izin/Lembur | Backend + Flutter selesai | Selesai | Lampiran pengajuan dan push FCM belum. |
| 7 — M7 Gaji | Backend + Flutter selesai | Inti selesai; potongan absen di PR #46 | Potongan telat, PDF signed URL, supersede, notifikasi `gaji` sudah di `main`; potongan absen + tombol PDF masih PR. |
| 8 — M8 Dashboard HR | Belum mulai | Belum ada modul `Reports` | Slice berikutnya. |
| 9 — M9 Production | Belum mulai | Belum | Uji beban, restore, monitoring, DPIA. |

**Angka repo backend:** 8 modul (`Identity`, `Employees`, `Attendance`, `Leave`, `Tasks`, `Payroll`, `Notification`, `Audit`), 75 route `/api/v1`, 26 migrasi, 47 path OpenAPI, **231 test / 961 assertion lulus di `main`; 237 test / 978 assertion di branch PR #46** (SQLite in-memory).
**Angka repo Flutter:** **100 test lulus** di branch PR #29, `flutter analyze` bersih.

---

## 2. Yang sudah kuat

- **Batas modul nyata dan diuji.** `ModuleBoundaryTest` menjaga impor lintas modul; kontrak baru (`EmployeeScheduleDirectory`, `ApprovedLeaveDirectory`, `LateArrivalDirectory`, `AbsenceDirectory`) memisahkan Payroll/Attendance/Leave tanpa mengimpor model internal.
- **Payroll sebagai dokumen beku.** Total ditulis server, partial unique menjaga satu slip hidup, supersede membuat versi baru, dan publikasi menulis audit + notifikasi.
- **Kejujuran status.** Phase 4 tetap ditandai belum produksi; roadmap memisahkan yang selesai dari yang ditunda.
- **Kontrak API terpusat.** `app.yaml` mencakup auth sampai payroll/PDF; envelope error konsisten.
- **TDD dan verifikasi.** Setiap slice baru punya feature test; total test tumbuh dari 147 (2026-11-19) ke 231 di `main` dan 237 di branch PR #46.

---

## 3. Gap paling berdampak

1. **Phase 8 belum punya backend.** Dashboard HR butuh endpoint ringkasan, tren, live, antrean approval, dan export. Belum ada modul `Reports`.
2. **Face verification belum produksi.** Tidak ada model/liveness; enrollment hanya `pending`. Ini blocker klaim produksi Phase 4.
3. **Notifikasi event tugas belum ada.** Modul inbox siap, tetapi assignment/revisi tugas tidak mengirim notifikasi.
4. **Lampiran pengajuan cuti/izin belum ada.** Butuh tabel `request_attachments` + upload privat.
5. **Push FCM belum ada.** Status push disimpan, pengiriman belum.
6. **Kalender hari libur belum masuk potongan absen.** Potongan memakai hari kerja mingguan; libur nasional/cuti bersama bisa salah dihitung.
7. **Hardening produksi belum.** Uji beban, backup/restore, monitoring, retensi biometrik, dan review UU PDP masih Phase 9.

---

## 4. Inkonsistensi dokumen yang dibereskan di PR ini

| Lokasi | Masalah | Perbaikan |
|---|---|---|
| `docs/adr/0004-division-master-table.md` | Isinya prompt tugas, bukan ADR | Ditulis ulang sebagai ADR divisi master table |
| `docs/architecture.md` | Versi 1.2.0, modul masih nama kandidat | v1.3.0: modul aktual, kontrak baru, potongan/PDF/supersede, status fase |
| `docs/openapi/README.md` | `app.yaml` belum menyebut payroll/PDF; aturan hanya `auth.yaml` | Cakupan `app.yaml` + aturan pemeliharaan diperbarui |
| `docs/roadmap.md` | Backlog masih AUTH/DEV; Phase 5 klaim "tidak ada" yang terbuka | Backlog Phase 8/9 + gap; status tugas/notifikasi dikoreksi |
| `docs/superpowers/plans/*` | Semua checkbox terbuka meski sudah dieksekusi | Banner status selesai + referensi PR |
| `docs/pr/email-verification-flow.md` | Alur lama tanpa endpoint aktif | Ditandai arsip dan diganti alur undangan |
| ADR potongan otomatis | Belum ada | ADR 0018 ditambahkan |

---

## 5. Rekomendasi urutan berikutnya

1. **Merge PR #46 (backend) dan #29 (Flutter)** setelah CI hijau, lalu retarget PR dokumen ini ke `main`.
2. **Phase 8 backend** — mulai dari `DASH-01` summary + `DASH-02` trend + `DASH-04` approval queue; tambahkan `Reports` module dan test scope HR.
3. **Notifikasi event tugas** — murah, menutup gap Phase 5, memakai `NotificationDispatcher` yang sudah ada.
4. **Lampiran pengajuan** — tabel + endpoint upload privat, mengikuti pola lampiran tugas.
5. **Face verification** — keputusan model/liveness adalah blocker; jangan klaim Phase 4 selesai sebelum uji perangkat.
6. **Phase 9 hardening** — beban, restore, monitoring, retensi, DPIA.

---

## 6. Kesimpulan

Phase 1–7 inti sudah end-to-end di backend dan Flutter, dengan batas modul yang dijaga dan test yang tumbuh; potongan absen dan tombol PDF menunggu merge PR #46/#29. Fokus berikutnya bukan menambah fitur acak, tetapi **Phase 8 dashboard HR** dan menutup gap yang sudah diketahui: notifikasi tugas, lampiran pengajuan, face verification, dan hardening produksi.
