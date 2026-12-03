# ADR 0018 — Potongan otomatis dari presensi

- Status: Accepted
- Date: 2026-12-03
- Deciders: product + backend team
- Related: `docs/architecture.md` §4.13, §7.4; `docs/roadmap.md` Phase 7; `docs/adr/0012-payroll-periods-and-frozen-statements.md`

## Context

Generate slip gaji sudah mengambil kompensasi aktif dan lembur `approved`,
tetapi belum memakai data presensi. HR masih menambah potongan
keterlambatan dan absen secara manual. Aturan yang disepakati:

- Keterlambatan dipotong nominal tetap per hari.
- Absen dipotong proporsional terhadap gaji pokok.
- Cuti/izin yang sudah `approved` tidak boleh dihitung absen.
- Slip tetap dokumen beku; perubahan setelah publish lewat versi pengganti.

## Decision

1. **Keterlambatan:** satu komponen `late_penalty` per slip sebesar
   `payroll.late_penalty_amount` (default Rp 25.000) × jumlah hari dengan
   check-in lebih dari `payroll.late_grace_minutes` (default 5 menit)
   setelah jam mulai shift. Perbandingan dilakukan di timezone shift.
2. **Absen:** satu komponen `absence` per slip sebesar
   `gaji pokok ÷ jumlah hari kerja periode` × jumlah hari absen. Hari kerja
   dibaca dari `payroll.working_days` (default Senin–Jumat).
3. **Pengecualian absen:** tanggal cuti/izin `approved`, tanggal sebelum
   `employment_start`, tanggal tanpa shift assignment, dan karyawan tanpa
   akun tidak dihitung absen.
4. **Batas modul:** Payroll membaca presensi lewat kontrak
   `Attendance\Contracts\LateArrivalDirectory` dan
   `Attendance\Contracts\AbsenceDirectory`. Attendance membaca jadwal lewat
   `Employees\Contracts\EmployeeScheduleDirectory` dan cuti lewat
   `Leave\Contracts\ApprovedLeaveDirectory`.
5. **Flag:** slip diberi `late_deduction` dan/atau `absence_deduction`;
   `negative_net_salary` ditambahkan bila total potongan melebihi pendapatan.
6. **Perubahan setelah publish:** potongan tidak dihitung ulang pada slip
   `published`; HR memakai `supersede` untuk membuat versi baru.

## Alternatives

- **Potongan absen flat:** ditolak — tidak adil untuk gaji pokok berbeda dan
  tidak mencerminkan nilai hari kerja.
- **Semua hari kalender dianggap hari kerja:** ditolak — akhir pekan akan
  dihitung absen.
- **Cuti pending dianggap absen:** ditolak — karyawan sudah mengajukan dan
  menunggu keputusan; saat ini cuti pending tetap dihitung absen agar HR
  menindaklanjuti, tetapi keputusan ini dapat ditinjau ulang.
- **Hitung ulang slip published:** ditolak — melanggar sifat dokumen beku
  (ADR 0012).

## Consequences

- Positive: potongan konsisten dan dapat diaudit dari data presensi; HR tidak
  perlu menghitung manual.
- Negative: hari libur nasional/cuti bersama belum masuk perhitungan, dan
  perubahan status cuti setelah generate tidak otomatis menghitung ulang.
- Operasional: nilai tarif, grace period, dan hari kerja dapat diubah lewat
  environment tanpa deploy ulang.
