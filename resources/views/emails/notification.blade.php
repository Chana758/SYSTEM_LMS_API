<!doctype html>
<html lang="km">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width"></head>
<body style="margin:0;background:#f1f5f9;font-family:'Kantumruy Pro','Noto Sans Khmer',Arial,sans-serif;color:#0f172a">
  <table width="100%" cellpadding="0" cellspacing="0" style="padding:24px 12px">
    <tr><td align="center">
      <table width="560" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:16px;overflow:hidden;border:1px solid #e2e8f0">
        <tr><td style="background:#14532d;color:#fff;padding:18px 24px;font-weight:800;font-size:18px">{{ $site }}</td></tr>
        <tr><td style="padding:24px">
          <p style="margin:0 0 8px;color:#64748b">សួស្តី {{ $name }},</p>
          <h2 style="margin:0 0 12px;font-size:20px">{{ $title }}</h2>
          <p style="margin:0 0 20px;line-height:1.7;font-size:15px">{{ $body }}</p>
          @if ($url)
            <a href="{{ $url }}" style="display:inline-block;background:#15803d;color:#fff;text-decoration:none;padding:12px 20px;border-radius:10px;font-weight:700">បើកក្នុង App</a>
          @endif
        </td></tr>
        <tr><td style="padding:14px 24px;background:#f8fafc;color:#94a3b8;font-size:12px">អ្នកអាចបិទ Email ពីបណ្ណាល័យនៅក្នុង App → ការកំណត់។</td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
