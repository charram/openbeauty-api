@php
$lang=strtolower(explode('_',$language)[0]);
$i=array_search($lang,['th','en','ja','zh','ar','fr'],true);if($i===false)$i=1;
$labels=[
 'title'=>['เพิ่มบัตรเครดิต / เดบิต','Add credit / debit card','カードを追加','添加银行卡','إضافة بطاقة','Ajouter une carte'],
 'name'=>['ชื่อบนบัตร','Name on card','カード名義','持卡人姓名','اسم حامل البطاقة','Nom sur la carte'],
 'number'=>['หมายเลขบัตร','Card number','カード番号','卡号','رقم البطاقة','Numéro de carte'],
 'expiry'=>['วันหมดอายุ (MM/YY)','Expiry (MM/YY)','有効期限 (MM/YY)','有效期 (MM/YY)','الصلاحية (MM/YY)','Expiration (MM/YY)'],
 'cvv'=>['รหัส CVV / CVC','CVV / CVC','CVV / CVC','CVV / CVC','CVV / CVC','CVV / CVC'],
 'consent'=>['ยินยอมผูกบัตรนี้กับบัญชีของฉันเพื่อเลือกชำระในอนาคต','Save this card reference to my account for future payments I choose.','今後選択する支払い用にカードを登録します。','同意将此卡绑定至我的账户用于今后主动付款。','أوافق على حفظ مرجع البطاقة لدفعات أختارها لاحقاً.','Enregistrer cette carte pour mes futurs paiements choisis.'],
 'save'=>['เชื่อมต่อบัตร','Link card','カードを登録','绑定银行卡','ربط البطاقة','Associer la carte'],
 'notice'=>['ขั้นตอนนี้ยังไม่เรียกเก็บเงิน บริษัทเก็บเฉพาะรหัสอ้างอิงและเลขท้าย 4 หลัก','Adding a card does not charge it. Open Beauty keeps only a reference and masked card details.','登録時に請求しません。参照IDと末尾番号のみ保存します。','添加银行卡不会扣款，仅保存卡片标识及尾号。','ربط البطاقة لا يخصم مالاً. نحفظ المرجع وآخر الأرقام فقط.','L’ajout ne débite rien. Seuls la référence et les détails masqués sont conservés.'],
 'inactive'=>['ยังไม่เปิดรับบัตร จะแสดงฟอร์มไว้ก่อน แต่ยังไม่รับข้อมูลบัตรจริง','Card collection is not active. The form is shown, but cannot accept real card details yet.','カード受付は未開通です。','收款服务尚未开通，暂不接受真实卡片信息。','استقبال البطاقات غير مفعل بعد.','La collecte de cartes n’est pas encore activée.'],
 'test'=>['โหมดทดสอบ ใช้บัตรทดสอบเท่านั้น ห้ามใช้บัตรจริง','TEST MODE — use test cards only, never a real card.','テスト用カードのみ使用してください。','测试模式，仅使用测试卡，勿填真实卡。','وضع اختبار — استخدم بطاقات اختبار فقط.','TEST — cartes de test uniquement.'],
 'success'=>['เชื่อมต่อบัตรแล้ว กลับแอปแล้วกดรีเฟรช ยังไม่มีการเรียกเก็บเงิน','Card linked. Return to the app and refresh. No payment was taken.','登録完了。アプリに戻って更新してください。請求はありません。','银行卡已绑定，请返回应用刷新，未扣款。','تم الربط. ارجع للتطبيق وحدّث. لم يخصم مبلغ.','Carte associée. Revenez et actualisez. Aucun débit.'],
 'review'=>['ผลการเชื่อมต่อยังไม่ยืนยัน กรุณาติดต่อ Open Beauty ก่อนเพิ่มซ้ำ','Linking result requires review. Contact Open Beauty before retrying.','登録結果の確認が必要です。','绑定结果需核查，请先联系平台。','نتيجة الربط تحتاج مراجعة.','Résultat à vérifier avant de réessayer.'],
 'error'=>['ตรวจข้อมูลบัตรและลองใหม่ หากยังไม่สำเร็จให้ติดต่อธนาคาร','Check the card details and try again, or contact your bank.','入力内容を確認してください。','请检查卡片信息或联系银行。','تحقق من البيانات أو تواصل مع البنك.','Vérifiez les données ou contactez votre banque.'],
];
$t=fn($key)=>$labels[$key][$i];
$canEnter=$ready&&$card->status==='created';
$errorLabel=$labels['error'][$i];
@endphp
<!doctype html><html lang="{{ $lang }}" dir="{{ $lang==='ar'?'rtl':'ltr' }}"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="referrer" content="no-referrer">
<title>Open Beauty · {{ $t('title') }}</title>
<style>body{font:17px system-ui;color:#241333;background:#faf7ff;margin:0;padding:20px}main{max-width:480px;margin:auto}label{display:block;margin-top:18px}input:not([type=checkbox]){display:block;box-sizing:border-box;width:100%;font:inherit;padding:14px;border:1px solid #d4cbde;border-radius:12px;margin-top:6px}button{width:100%;padding:15px;font:inherit;border:0;border-radius:14px;background:#7133db;color:white;margin-top:22px}button:disabled{background:#ded9e4;color:#655970}.note{line-height:1.6}.alert{padding:14px;background:#fff0d8;border-radius:12px}fieldset{border:0;padding:0;margin:0}</style>
</head><body><main><h1>{{ $t('title') }}</h1><p>VISA · Mastercard</p>
<p class="note">{{ $t('notice') }}</p>
@if($card->status==='active')
<p role="status">{{ $t('success') }}</p><p>{{ $card->brand }} · •••• {{ $card->last_digits }}</p>
@elseif($card->status!=='created')
<p role="status">{{ $t('review') }}</p>
@else
@if(!$ready)<p class="alert">{{ $t('inactive') }}</p>@endif
@if($card->mode==='sandbox')<p class="alert">{{ $t('test') }}</p>@endif
<!-- Raw card inputs intentionally have no name attributes and are outside the token POST form. -->
<fieldset @disabled(!$canEnter)>
<label for="holder">{{ $t('name') }}</label><input id="holder" autocomplete="cc-name" maxlength="100" autocapitalize="words" spellcheck="false">
<label for="number">{{ $t('number') }}</label><input id="number" inputmode="numeric" autocomplete="cc-number" maxlength="25" spellcheck="false">
<label for="expiry">{{ $t('expiry') }}</label><input id="expiry" inputmode="numeric" autocomplete="cc-exp" maxlength="7" placeholder="MM/YY">
<label for="cvv">{{ $t('cvv') }}</label><input id="cvv" type="password" inputmode="numeric" autocomplete="cc-csc" maxlength="4">
</fieldset>
<form id="save-card" method="post" action="{{ $action }}">
<input type="hidden" id="card-token" name="card_token"><label><input type="checkbox" name="consent" value="yes" id="consent" @disabled(!$canEnter)> {{ $t('consent') }}</label>
<button type="submit" id="save" @disabled(!$canEnter)>{{ $t('save') }}</button>
</form><p id="error" role="alert"></p>
@if($canEnter)
<script src="https://cdn.omise.co/omise.js"></script>
<script>
const form=document.getElementById('save-card'),button=document.getElementById('save'),error=document.getElementById('error');
const genericError=@json($errorLabel);
Omise.setPublicKey(@json($publicKey));
form.addEventListener('submit',event=>{
 event.preventDefault();if(button.disabled)return;
 const name=document.getElementById('holder').value.trim(),number=document.getElementById('number').value.replace(/[\s-]/g,'');
 const expiry=document.getElementById('expiry').value.trim().match(/^(\d{2})\s*\/\s*(\d{2}|\d{4})$/),cvv=document.getElementById('cvv').value;
 if(!document.getElementById('consent').checked||!name||!/^\d{12,19}$/.test(number)||!expiry||!/^\d{3,4}$/.test(cvv)){error.textContent=genericError;return;}
 const month=Number(expiry[1]),year=expiry[2].length===2?2000+Number(expiry[2]):Number(expiry[2]),now=new Date();
 if(month<1||month>12||year<now.getFullYear()||(year===now.getFullYear()&&month<now.getMonth()+1)){error.textContent=genericError;return;}
 button.disabled=true;error.textContent='';
 // Tokenization is sent by Omise.js directly to Omise. No PAN/CVV enters Laravel.
 Omise.createToken('card',{name,number,expiration_month:month,expiration_year:year,security_code:cvv},(status,response)=>{
  document.getElementById('cvv').value='';
  if(status!==200||!response||typeof response.id!=='string'||!/^tokn_(?:test_)?[a-z0-9]+$/.test(response.id)){
   error.textContent=genericError;button.disabled=false;return;
  }
  document.getElementById('number').value='';document.getElementById('holder').value='';document.getElementById('expiry').value='';
  document.getElementById('card-token').value=response.id;form.submit();
 });
});
window.addEventListener('pagehide',()=>{for(const id of ['holder','number','expiry','cvv','card-token'])document.getElementById(id).value='';});
</script>
@endif
@endif
</main></body></html>
