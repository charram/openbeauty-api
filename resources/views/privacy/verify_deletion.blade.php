<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer"><title>Open Beauty – Verify deletion request</title><style>body{font:17px system-ui;max-width:650px;margin:40px auto;padding:20px;color:#39204f}button{font:inherit;background:#7436ae;border:0;color:white;padding:12px;border-radius:8px}</style></head><body>
<h1>ยืนยันคำขอลบบัญชี / Verify account deletion request</h1>
<p>ยืนยันเฉพาะเมื่อคุณเป็นผู้ขอลบบัญชี ทีมงานจะตรวจสอบก่อนลบ ไม่ใช่การลบทันที / Confirm only if you requested deletion. This submits your verified request for review.</p>
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<form method="post">@csrf
<p><label><input type="checkbox" name="confirmation" value="1" required> ยืนยันคำขอ / Confirm request</label></p>
<button type="submit">ยืนยัน / Confirm</button>
</form><p><a href="/account-deletion">กลับ / Back</a></p></body></html>
