<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Slip Gaji {{ $period->period }}</title>
    <style>
        body { font-family: DejaVu Sans, sans-serif; color: #1f2937; font-size: 12px; }
        .header { border-bottom: 2px solid #0f766e; padding-bottom: 12px; margin-bottom: 20px; }
        .brand { font-size: 20px; font-weight: bold; color: #0f766e; }
        .muted { color: #6b7280; }
        .meta { width: 100%; margin-bottom: 20px; }
        .meta td { padding: 3px 0; vertical-align: top; }
        .meta .label { color: #6b7280; width: 120px; }
        table.lines { width: 100%; border-collapse: collapse; margin-bottom: 16px; }
        table.lines th { text-align: left; background: #f3f4f6; padding: 6px; border-bottom: 1px solid #d1d5db; }
        table.lines td { padding: 6px; border-bottom: 1px solid #e5e7eb; }
        .amount { text-align: right; white-space: nowrap; }
        .section-title { font-size: 13px; font-weight: bold; margin: 16px 0 6px; }
        .totals { width: 100%; margin-top: 10px; }
        .totals td { padding: 5px 0; }
        .totals .label { text-align: right; padding-right: 16px; color: #6b7280; }
        .totals .amount { font-weight: bold; }
        .net { font-size: 15px; color: #0f766e; }
        .footer { margin-top: 28px; padding-top: 10px; border-top: 1px solid #e5e7eb; color: #6b7280; font-size: 10px; }
    </style>
</head>
<body>
    <div class="header">
        <div class="brand">HadirMetrik</div>
        <div class="muted">Slip Gaji Karyawan</div>
    </div>

    <table class="meta">
        <tr>
            <td class="label">Nama</td>
            <td>{{ $employee->name }}</td>
            <td class="label">Periode</td>
            <td>{{ $period->period }}</td>
        </tr>
        <tr>
            <td class="label">NIK</td>
            <td>{{ $employee->employeeNumber }}</td>
            <td class="label">Tanggal bayar</td>
            <td>{{ $period->pay_date->translatedFormat('d F Y') }}</td>
        </tr>
        <tr>
            <td class="label">Divisi</td>
            <td>{{ $employee->divisionName ?? '-' }}</td>
            <td class="label">Versi slip</td>
            <td>{{ $statement->version }}</td>
        </tr>
    </table>

    <div class="section-title">Pendapatan</div>
    <table class="lines">
        <thead>
            <tr>
                <th>Komponen</th>
                <th>Keterangan</th>
                <th class="amount">Jumlah</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($earnings as $line)
                <tr>
                    <td>{{ $line->label }}</td>
                    <td class="muted">{{ $line->explanation ?? '-' }}</td>
                    <td class="amount">Rp {{ number_format((float) $line->amount, 2, ',', '.') }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="3" class="muted">Tidak ada komponen pendapatan.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <div class="section-title">Potongan</div>
    <table class="lines">
        <thead>
            <tr>
                <th>Komponen</th>
                <th>Keterangan</th>
                <th class="amount">Jumlah</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($deductions as $line)
                <tr>
                    <td>{{ $line->label }}</td>
                    <td class="muted">{{ $line->explanation ?? '-' }}</td>
                    <td class="amount">Rp {{ number_format((float) $line->amount, 2, ',', '.') }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="3" class="muted">Tidak ada potongan.</td>
                </tr>
            @endforelse
        </tbody>
    </table>

    <table class="totals">
        <tr>
            <td class="label">Total pendapatan</td>
            <td class="amount">Rp {{ number_format((float) $statement->total_earnings, 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td class="label">Total potongan</td>
            <td class="amount">Rp {{ number_format((float) $statement->total_deductions, 2, ',', '.') }}</td>
        </tr>
        <tr>
            <td class="label net">Gaji bersih</td>
            <td class="amount net">Rp {{ number_format((float) $statement->net_salary, 2, ',', '.') }}</td>
        </tr>
    </table>

    <div class="footer">
        Dokumen ini dibuat otomatis oleh HadirMetrik pada {{ now()->translatedFormat('d F Y H:i') }}.
        Slip yang sudah dipublikasikan bersifat final; perubahan hanya dapat dilakukan melalui versi pengganti.
    </div>
</body>
</html>
