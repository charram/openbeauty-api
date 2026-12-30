<!doctype html>
<html lang="th">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer"><title>Open Beauty – Account deletion</title>
<style>body{font:17px system-ui;max-width:720px;margin:40px auto;padding:20px;color:#39204f}input,button{font:inherit;padding:10px}input[type=text]{display:block;width:min(100%,420px);box-sizing:border-box}button{background:#7436ae;color:white;border:0;border-radius:8px}a{color:#7436ae}label{display:block;margin:16px 0}.notice{padding:14px;background:#f3eafa;border-radius:8px}</style></head>
<body>
<h1>ขอลบบัญชี Open Beauty</h1>
<p>คุณสามารถส่งคำขอจากเว็บไซต์นี้โดยไม่ต้องติดตั้งแอปใหม่ ทีมงานจะตรวจสอบตัวตนและข้อมูลที่เกี่ยวข้องก่อนดำเนินการลบ</p>
<p>Submit an account deletion request without reinstalling the app. We verify your identity and review related records before deletion.</p>
@if(session('submitted'))
<p class="notice" role="status">ระบบได้รับการส่งแบบฟอร์มแล้ว หากยืนยันด้วยรหัสผ่านสำเร็จ คำขอจะเข้าสู่การตรวจสอบ หากอีเมลที่ระบุได้รับการยืนยันในระบบและการส่งอีเมลพร้อมใช้งาน จะได้รับลิงก์ยืนยันภายในอีเมล สำหรับคำขอด้วยเบอร์โทร ทีมงานต้องตรวจสอบตัวตนเพิ่มเติม / Form submitted. If password authentication succeeded, the request is pending review. If eligible, check your registered email for a verification link. Phone requests require further identity verification.</p>
@endif
@if(session('verified'))<p class="notice" role="status">ยืนยันคำขอแล้ว รอทีมตรวจสอบ / Request verified. Review is pending.</p>@endif
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<form method="post" action="/account-deletion">
@csrf
<label>อีเมลหรือเบอร์โทรที่ลงทะเบียน / Registered email or phone
<input type="text" name="contact" required maxlength="255" autocomplete="off">
</label>
<label>รหัสผ่านบัญชี (สำหรับยืนยันตัวตนด้วยอีเมลและรหัสผ่าน) / Account password (optional)<input type="password" name="password" autocomplete="current-password" maxlength="1024"></label>
<label><input type="checkbox" name="confirmation" value="1" required> ฉันต้องการขอลบบัญชีและข้อมูลที่เกี่ยวข้อง / I request removal of my account and associated data</label>
<button type="submit">ส่งคำขอ / Submit request</button>
</form>
<p>รายการชำระเงิน การคืนเงิน หรือข้อพิพาทที่จำเป็นต้องเก็บรักษาอาจต้องได้รับการตรวจสอบแยกต่างหาก ระบบจะไม่แจ้งว่าลบเสร็จจนกว่าการดำเนินการที่รองรับจะสำเร็จ</p>
<p>Payment, refund and dispute records that must be retained may need separate review. Submission is not confirmation that deletion has completed.</p>
<p><a href="/privacy-policy">นโยบายความเป็นส่วนตัว / Privacy</a> · <a href="/terms-of-service">เงื่อนไข / Terms</a></p>
</body></html>
