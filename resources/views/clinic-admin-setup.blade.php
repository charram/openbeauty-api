<!doctype html>
<html lang="th">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ตั้งบัญชีผู้ดูแลคลินิก | Open Beauty</title>
<style>
  body { margin: 0; background: #f8f6fd; color: #231843; font: 16px system-ui, sans-serif }
  main { max-width: 420px; margin: 8vh auto; padding: 24px; background: white; border-radius: 20px }
  label { display: grid; gap: 5px; margin: 12px 0 }
  input { padding: 10px; border: 1px solid #b4a8c6; border-radius: 8px; font: inherit }
  button { background: #5c39aa; color: white; padding: 12px 20px; border: 0; border-radius: 10px; font: inherit }
</style>
<main>
  <h1>ตั้งบัญชีผู้ดูแลคลินิก</h1>
  <form id="setup" action="{{ url('/api/v1/clinic-admin-setup') }}" method="post">
    <label>อีเมลตามคำเชิญ <input name="email" type="email" autocomplete="username" required maxlength="254"></label>
    <label>รหัสคำเชิญ <input name="code" autocomplete="one-time-code" required pattern="[0-9a-f]{48}"></label>
    <label>ชื่อ <input name="name" autocomplete="name" maxlength="120" required></label>
    <label>ตั้งรหัสผ่าน <input name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required></label>
    <label>ยืนยันรหัสผ่าน <input name="password_confirmation" type="password" autocomplete="new-password" required></label>
    <button>เปิดใช้งานบัญชี</button>
  </form>
  <p id="status" role="status"></p>
</main>
<script>
  const form = document.querySelector('#setup');
  const status = document.querySelector('#status');
  const submit = form.querySelector('button');
  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    submit.disabled = true;
    status.textContent = '';
    try {
      const response = await fetch(form.action, {
        method: 'POST',
        headers: {'Accept': 'application/json', 'Content-Type': 'application/json'},
        body: JSON.stringify(Object.fromEntries(new FormData(form))),
      });
      const data = await response.json();
      if (response.ok && data.data?.accepted === true) {
        form.reset();
        form.hidden = true;
        status.textContent = 'บัญชีเปิดใช้งานแล้ว เข้าสู่ระบบ Clinic Admin ด้วยอีเมลและรหัสผ่านที่ตั้งไว้ได้เลย';
        return;
      }
      status.textContent = response.status === 409 ? 'อีเมลนี้มีบัญชีอยู่แล้ว' :
         (response.status === 422 ? 'ตรวจข้อมูลและการยืนยันรหัสผ่าน แล้วลองใหม่' : 'เปิดบัญชีไม่สำเร็จ ตรวจรหัสคำเชิญและวันหมดอายุ');
    } catch (_) {
      status.textContent = 'เชื่อมต่อไม่สำเร็จ ลองใหม่อีกครั้ง';
    } finally {
      submit.disabled = false;
    }
  });
</script>
</html>
