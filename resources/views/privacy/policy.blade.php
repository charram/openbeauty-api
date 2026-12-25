<!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Open Beauty – Privacy policy</title><style>body{font:17px system-ui;max-width:760px;margin:40px auto;padding:20px;color:#39204f}a{color:#7436ae}h2{margin-top:28px}</style></head><body>
<h1>นโยบายความเป็นส่วนตัว Open Beauty / Privacy policy</h1>
@if(config('account_erasure.controller_name') && config('account_erasure.privacy_contact') && config('account_erasure.retention_summary'))
<p>ผู้ควบคุมข้อมูล / Data controller: {{ config('account_erasure.controller_name') }}</p>
<p>ติดต่อเรื่องข้อมูลส่วนบุคคล / Privacy contact: {{ config('account_erasure.privacy_contact') }}</p>
@else
<p role="status"><strong>ร่างสำหรับตรวจสอบ / Draft pending confirmation of controller, contact and retention details.</strong></p>
@endif
<h2>ข้อมูลที่ระบบใช้ / Data we use</h2>
<p>ข้อมูลบัญชี ชื่อ อีเมล เบอร์โทร รูปโปรไฟล์ ข้อมูลยืนยันตัวตน รายการนัดหมายและการจอง ข้อความ รีวิว รูปหรือวิดีโอประกอบรีวิว หลักฐานชำระเงินและคืนเงิน ข้อมูลอุปกรณ์สำหรับแจ้งเตือน และบันทึกความปลอดภัย ใช้สำหรับการเข้าสู่ระบบ การประสานงานกับคลินิก การให้บริการ การชำระเงิน การแจ้งเตือน และการดูแลข้อร้องเรียน</p>
<p>We use account and identity details, profile images, booking details, messages, reviews and associated media, payment and refund evidence, notification device identifiers and security records to operate the service.</p>
<h2>ผู้ให้บริการที่เกี่ยวข้อง / Service providers</h2>
<p>ข้อมูลอาจถูกส่งให้คลินิกที่เกี่ยวข้อง และผู้ให้บริการยืนยันตัวตน จัดเก็บข้อมูล โฮสต์ระบบ แจ้งเตือน และชำระเงินตามการใช้งานของคุณ เช่น Firebase, Supabase, Render และผู้ให้บริการชำระเงินที่เปิดใช้งาน</p>
<p>Relevant clinics and service providers may process information needed for authentication, hosting, storage, notifications, and payment processing.</p>
<h2>สิทธิและการลบบัญชี / Requests and account deletion</h2>
<p>ส่งคำขอได้จากเมนูโปรไฟล์ในแอป หรือ <a href="/account-deletion">แบบฟอร์มขอลบบัญชีบนเว็บไซต์</a> ทีมงานจะตรวจสอบตัวตน ตรวจข้อมูลที่เกี่ยวข้อง และดำเนินการลบข้อมูลบัญชีและข้อมูลส่วนบุคคลที่สามารถลบได้ รายการที่มีการชำระเงิน การคืนเงิน หรือข้อพิพาทอาจต้องตรวจทานแยกก่อนลบหรือเก็บรักษาเท่าที่จำเป็น</p>
<p>Request account deletion from your profile or <a href="/account-deletion">the website</a>. We verify identity and review related records before deletion. Financial or dispute records may require separate retention review.</p>
<h2>การเก็บรักษา / Retention</h2>
@if(config('account_erasure.retention_summary'))
<p>{{ config('account_erasure.retention_summary') }}</p>
@else
<p>รายละเอียดระยะเวลาและเหตุผลในการเก็บข้อมูลแต่ละประเภท รวมถึงบันทึกที่ต้องเก็บหลังลบบัญชี ยังต้องได้รับการยืนยันจากผู้ควบคุมข้อมูลก่อนเผยแพร่เป็นนโยบายฉบับสมบูรณ์ / The controller must confirm retention periods and reasons before final publication.</p>
@endif
<p><a href="/terms-of-service">Terms</a> · <a href="/account-deletion">Account deletion</a></p>
</body></html>
