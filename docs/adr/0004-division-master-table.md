# ADR 0004 — Divisi sebagai master table

- Status: Accepted
- Date: 2026-10-24
- Deciders: backend team
- Related: `docs/architecture.md` §3.3, §6.4; `docs/roadmap.md` Phase 2

## Context

Form "Tambah Karyawan" membutuhkan pilihan divisi, dan HR memfilter
karyawan serta menghitung bentrok cuti per divisi. Awalnya divisi hanya
berupa teks bebas pada data contoh. Teks bebas membuat penulisan tidak
konsisten (`Operasional` vs `Operation`), menyulitkan filter laporan, dan
membuat validasi bentrok cuti bergantung pada pencocokan string.

## Decision

1. Divisi disimpan di tabel master `divisions` dengan `name` unik, `code`
   unik, dan `is_active`.
2. `employees.division_id` adalah foreign key nullable ke `divisions`
   dengan `ON DELETE RESTRICT`; menghapus divisi yang masih dipakai
   karyawan ditolak.
3. Endpoint opsi form HR membaca divisi aktif dari tabel ini, bukan dari
   daftar hard-coded di klien.
4. Divisi yang tidak dipakai lagi dinonaktifkan (`is_active = false`),
   bukan dihapus, agar riwayat karyawan tetap utuh.
5. Perubahan nama/kode divisi adalah operasi HR; karyawan tidak dapat
   mengubah `division_id` miliknya sendiri.

## Alternatives

- **Kolom teks `division` di `employees`:** ditolak — tidak ada konsistensi,
  filter, atau validasi terpusat.
- **Enum di kode:** ditolak — menambah divisi berarti deploy ulang dan
  tidak bisa dikelola HR.
- **Tabel divisi tanpa FK:** ditolak — data yatim dan penghapusan diam-diam
  merusak laporan.

## Consequences

- Positive: filter dan laporan per divisi konsisten; form HR punya sumber
  opsi tunggal; penghapusan data historis dicegah.
- Negative: perlu seed divisi awal dan operasi nonaktifkan; `division_id`
  nullable sampai HR melengkapi profil karyawan.
