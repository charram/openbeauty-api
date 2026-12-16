@php
$lang = strtolower(explode('_', $s->language)[0]);
$idx = array_search($lang, ['th','en','ja','zh','ar','fr'], true);
if ($idx === false) $idx = 1;
$text = [
 'title'=>['ทดสอบการชำระเงิน','Test payment','テスト決済','测试付款','دفع تجريبي','Paiement test'],
 'notice'=>['ใช้บัญชีหรือบัตรทดสอบเท่านั้น ไม่ยืนยันรับเงินจริงหรือจ่ายคลินิก','Test accounts or cards only. No real payment or clinic payout.','テスト用アカウント・カード専用。実入金・送金は行いません。','仅使用测试账户或卡，不确认真实收款或诊所付款。','حسابات أو بطاقات تجريبية فقط. لا دفع أو تحويل حقيقي.','Comptes ou cartes test uniquement. Aucun paiement ni versement réel.'],
 'open'=>['เปิดหน้าชำระเงินทดสอบ','Open test checkout','テスト決済を開く','打开测试收银台','فتح الدفع التجريبي','Ouvrir le paiement test'],
 'status'=>['สถานะทดสอบ','Test status','テスト状況','测试状态','حالة الاختبار','État du test'],
 'back'=>['กลับแอปแล้วกดตรวจผลทดสอบ การกลับหน้านี้ไม่ถือว่าจ่ายสำเร็จ','Return to the app and check the test payment. A redirect alone does not confirm payment.','アプリに戻って結果を確認してください。画面遷移だけでは支払い成功になりません。','返回应用检查结果，跳转返回不代表付款成功。','ارجع للتطبيق وتحقق من النتيجة. العودة وحدها لا تؤكد الدفع.','Revenez dans l’application et vérifiez le résultat. Le retour seul ne confirme pas le paiement.'],
 'manual'=>['โอนแนบสลิปจริงยังอยู่ในแอปตามเดิม','Manual transfer and slip submission remain in the app.','通常の振込と明細提出はアプリで利用できます。','应用仍保留手动转账及上传凭证。','التحويل اليدوي وإرفاق الإيصال متاحان في التطبيق.','Le virement manuel et le justificatif restent disponibles dans l’application.'],
];
if ($s->mode === 'live') {
 $text['title']=['ชำระค่าบริการ','Service payment','サービスの支払い','服务付款','دفع الخدمة','Paiement du service'];
 $text['notice']=['ตรวจยอดและผู้รับก่อนยืนยันชำระ','Check the amount and recipient before paying.','金額と受取人を確認してください。','付款前请确认金额和收款方。','تحقق من المبلغ والمستلم قبل الدفع.','Vérifiez le montant et le bénéficiaire avant de payer.'];
 $text['open']=['เลือกวิธีชำระเงิน','Choose payment method','支払い方法を選択','选择付款方式','اختر طريقة الدفع','Choisir le moyen de paiement'];
 $text['back']=['กลับแอปเพื่อตรวจผลชำระเงิน การกลับหน้านี้ไม่ใช่การยืนยันชำระ','Return to the app to check payment status. Returning alone does not confirm payment.','アプリに戻って決済結果を確認してください。','返回应用检查付款状态，返回不代表付款成功。','ارجع للتطبيق للتحقق من الدفع. العودة وحدها لا تؤكده.','Revenez dans l’application pour vérifier le paiement.'];
 $text['status']=['สถานะ','Status','状態','状态','الحالة','État'];
}
$t = fn($key) => $text[$key][$idx];
// Precompute complex expressions before passing them to Blade JSON directives.
$checkoutMethod = $selectedMethod ?? 'credit_card';
$methodNames = [
 'credit_card'=>['บัตรเครดิต / เดบิต','Credit / debit card','クレジット・デビット','信用卡 / 借记卡','بطاقة ائتمان / خصم','Carte bancaire'],
 'promptpay'=>array_fill(0,6,'PromptPay QR'),
 'mobile_banking_kbank'=>array_fill(0,6,'K PLUS'),
 'mobile_banking_bbl'=>array_fill(0,6,'Bangkok Bank'),
 'mobile_banking_scb'=>array_fill(0,6,'SCB EASY'),
 'mobile_banking_ktb'=>array_fill(0,6,'Krungthai NEXT'),
 'mobile_banking_bay'=>array_fill(0,6,'Krungsri'),
 'paypal'=>array_fill(0,6,'PayPal'),
];
$methodLabel=($methodNames[$checkoutMethod]??$methodNames['credit_card'])[$idx];
$checkoutAmount = (int) $s->amount_satang;
$checkoutLocale = in_array($lang, ['th','en','ja'], true) ? $lang : 'en';
@endphp
<!doctype html>
<html lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer"><title>Open Beauty · {{ $t('title') }}</title>
<style>body{font:17px system-ui;background:#faf7ff;color:#241333;margin:0;padding:24px}main{max-width:560px;margin:auto}button{padding:16px;border:0;border-radius:16px;background:#7133db;color:white;width:100%;font:inherit}section{background:white;border-radius:18px;padding:22px;margin:18px 0}p{line-height:1.6}</style></head>
<body><main>
<h1>Open Beauty · {{ $t('title') }}</h1>
<p>{{ strtoupper($s->mode) }} · {{ $t('notice') }}</p>
<section><strong>{{ $amount }} THB</strong><p>{{ $s->provider === 'omise' ? (['บัตรเครดิต/เดบิต · พร้อมเพย์ · ธนาคาร','Cards · PromptPay · Mobile banking','カード · PromptPay · 銀行','信用卡 · PromptPay · 银行','بطاقات · PromptPay · بنوك','Cartes · PromptPay · Banques'][$idx]) : 'PayPal' }}</p>
@if($s->state === 'created' && isset($savedCard) && $savedCard!==null)
<section><strong>{{ $savedCard['brand'] }} · •••• {{ $savedCard['last_digits'] }}</strong>
<p>{{ $t('notice') }}</p><form method="post" action="{{ $action }}">
<input type="hidden" name="confirmed_saved_card" value="yes"><button type="submit">{{ ['th'=>'ยืนยันชำระเงิน','en'=>'Confirm payment','ja'=>'支払いを確認','zh'=>'确认付款','ar'=>'تأكيد الدفع','fr'=>'Confirmer le paiement'][$lang] ?? 'Confirm payment' }} · {{ $amount }} THB</button>
</form></section>
@elseif($s->state === 'created')
<form id="checkout" method="post" action="{{ $action }}">
<input type="hidden" name="omiseToken"><input type="hidden" name="omiseSource">
<button id="pay" type="submit">{{ $t('open') }} · {{ $methodLabel }}</button>
</form>
@if($s->provider === 'omise')
<script src="https://cdn.omise.co/omise.js"></script>
<script>
OmiseCard.configure({publicKey: @json($publicKey)});
const form=document.querySelector('#checkout'),button=document.querySelector('#pay');
button.addEventListener('click',e=>{
 e.preventDefault();
 OmiseCard.open({amount: @json($checkoutAmount),currency:'THB',locale: @json($checkoutLocale),
 defaultPaymentMethod: @json($checkoutMethod),
 onCreateTokenSuccess:nonce=>{
  if(nonce.startsWith('tokn_'))form.omiseToken.value=nonce;else form.omiseSource.value=nonce;
  button.disabled=true;form.submit();
 }});
});
</script>
@endif
@else
<p>{{ $t('status') }} · {{ $s->state }}</p>
@if($s->qr_url)<img src="{{ $s->qr_url }}" alt="PromptPay QR" style="width:100%;max-width:320px">@endif
<p>{{ $t('back') }}</p>
@endif
</section><p>{{ $t('manual') }}</p>
</main></body></html>
