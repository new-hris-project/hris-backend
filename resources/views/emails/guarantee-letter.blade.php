<!DOCTYPE html>
<html lang="id">
<head><meta charset="UTF-8"><title>Guarantee Letter {{ $letter['no_gl'] }}</title></head>
<body style="margin:0; padding:24px; font-family:Arial, Helvetica, sans-serif; font-size:14px; line-height:22px; color:#222222;">
<p style="margin:0 0 14px;">Kepada Yth.<br><strong>{{ $letter['hotel'] }}</strong><br>Bagian Reservasi</p>
<p style="margin:0 0 14px;">Bersama email ini kami kirimkan Guarantee Letter nomor <strong>{{ $letter['no_gl'] }}</strong>@if ($letter['revisi'] > 0) (Revisi {{ $letter['revisi'] }}, menggantikan surat sebelumnya)@endif. Mohon menyediakan kamar sesuai surat terlampir dan membalas email ini sebagai konfirmasi reservasi.</p>
<table cellpadding="0" cellspacing="0" border="0" style="margin:0 0 14px; font-size:14px; line-height:22px;">
@foreach ($rows as $label => $value)
<tr><td valign="top" style="padding:0 14px 0 0; color:#555555;">{{ $label }}</td><td valign="top">: {{ $value }}</td></tr>
@endforeach
</table>
<p style="margin:0 0 14px;">Atas perhatian dan kerja samanya kami ucapkan terima kasih.</p>
<p style="margin:0;">Hormat kami,<br><strong>{{ $letter['nama'] }}</strong>@if ($letter['jabatan'] !== '')<br>{{ $letter['jabatan'] }}@endif<br>{{ $letter['perusahaan'] }}<br>{{ $letter['no_hp'] }}</p>
</body>
</html>
