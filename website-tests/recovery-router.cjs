const {chromium} = require('playwright');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const base = process.env.MKR_TEST_SITE, dir = process.env.MKR_TEST_ARTIFACTS;
const sql = text => execFileSync('mysql',['-h127.0.0.1','-uroot','-N','-B','internet_test'], {
  input:text, env:{...process.env,MYSQL_PWD:process.env.MKR_TEST_DB_PASSWORD}
}).toString().trim();
const migration = fs.readFileSync('module/private/migrations/013-password-router.sql','utf8');
sql(migration); sql(migration);
const email = 'routeronly@example.test', original = 'fixture-only-password';
const inbox = '/tmp/mkr-fixture-email';
const readPassword = () => {
  const mail = fs.readFileSync(inbox,'utf8');
  assert(mail.includes(email));
  const decoded = mail.includes('Content-Transfer-Encoding: base64') ? Buffer.from(mail.split(/\r?\n\r?\n/).pop(), 'base64').toString() : mail;
  const match = decoded.match(/Новый пароль: ([a-f0-9]{20})/);
  assert(match, 'Expected one generated password in captured mail');
  return match[1];
};
(async()=>{
 const browser=await chromium.launch({headless:true,args:['--no-sandbox']});
 const errors=[];
 async function page(width=390){
   const p=await browser.newPage({viewport:{width,height:1050}});
   p.on('pageerror',e=>errors.push(e.message));
   p.setDefaultTimeout(7500);
   await p.goto(base+'/account.html');
   await p.waitForLoadState('networkidle');
   return p;
 }
 async function call(p,action,body,expected=200){
   const headers={Origin:base};
   if(body){const me=await p.request.get(base+'/api/account.php?action=me');headers['X-CSRF-Token']=(await me.json()).csrf;}
   const response=await p.request.fetch(base+'/api/account.php?action='+action,{method:body?'POST':'GET',headers,data:body});
   const data=await response.json();
   if(response.status()!==expected)throw Error(action+' '+response.status()+' '+(data.error||'unexpected response'));
   return data;
 }
 async function login(p,password){
   await p.fill('#login-form [name=email]',email);await p.fill('#login-form [name=password]',password);
   await p.click('#login-form [type=submit]');await p.waitForSelector('#cabinet-section');
 }
 const fit=async p=>assert(await p.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'horizontal overflow');
 try {
  const old=await page(),p=await page();
  await login(old,original);
  await p.click('#forgot-password');await p.fill('#recovery-form input',email);
  await p.screenshot({path:dir+'/recovery.png'});
  await p.click('#recovery-form button[type=submit]');
  await p.getByText(/Если аккаунт зарегистрирован/).waitFor();
  const recovered=readPassword();
  assert((await call(old,'me')).user);
  assert(!sql("SELECT GROUP_CONCAT(body) FROM internet_mail_outbox").includes(recovered));
  assert(!sql("SELECT GROUP_CONCAT(body) FROM internet_admin_events").includes(recovered));
  assert(!sql("SELECT pending_hash FROM internet_password_recovery").includes(recovered));
  assert.deepEqual(await call(p,'forgot_password',{email:'unknown@example.test'}),{ok:true});
  await p.click('#recovery-close');await login(p,recovered);
  await p.waitForSelector('#password-recommendation');
  await p.reload();await p.waitForSelector('#password-recommendation');
  assert.equal((await call(old,'me')).user,null);
  await call(old,'login',{email,password:original},401);
  await p.click('#recommend-change');await p.waitForSelector('#password-section');
  await p.click('#cancel-password');
  await p.click('#recommend-later');await p.locator('#password-recommendation').waitFor({state:'hidden'});
  await p.click('#logout-button');await p.waitForSelector('#login-form');await login(p,recovered);
  assert(await p.locator('#password-recommendation').isHidden());
  await call(p,'change_password',{current_password:'incorrect',new_password:'abcdef',confirmation:'abcdef'},400);
  await call(p,'change_password',{current_password:recovered,new_password:'short',confirmation:'short'},400);
  await p.click('#open-password');
  await p.fill('[name=current_password]',recovered);await p.fill('[name=new_password]','changed-fixture-test');await p.fill('[name=confirmation]','changed-fixture-test');
  await p.click('#password-form button[type=submit]');await p.getByText(/Пароль изменён\. На других/).waitFor();
  assert((await call(p,'me')).user);
  await call(old,'login',{email,password:recovered},401);
  await call(old,'login',{email,password:'changed-fixture-test'});
  sql('DELETE FROM internet_password_recovery');
  await call(p,'forgot_password',{email});
  const expired=readPassword();
  sql('UPDATE internet_password_recovery SET expires_at=DATE_SUB(UTC_TIMESTAMP(),INTERVAL 1 SECOND)');
  await call(old,'login',{email,password:expired},401);
  assert((await call(p,'me')).user);
  console.log('PASS recovery, captured PHPMailer message, deferred activation, expired password, recommendation, later, change, session revocation and no plaintext in database messages');
  const publicPage=await page(1280);
  await publicPage.goto(base+'/internet.html');
  await publicPage.fill('#installation-address','улица Примерная, 4к2');
  await publicPage.click('#installation-calculate');
  await publicPage.waitForSelector('.installation-choice');
  assert.equal(await publicPage.locator('.installation-choice').count(),1);
  assert(await publicPage.isHidden('#installation-next'));
  await publicPage.locator('#router-installation').screenshot({path:dir+'/address-choices.png'});
  await publicPage.click('.installation-choice');
  await publicPage.waitForSelector('#installation-result strong');
  assert.equal((await publicPage.innerText('#installation-result strong')).replace(/\D/g,''),'15500');
  await publicPage.fill('#installation-address','улица Тестовая, 10');
  await publicPage.click('#installation-calculate');
  await publicPage.getByText('Укажите город или посёлок перед улицей.',{exact:false}).waitFor();
  await publicPage.click('#installation-moscow');
  assert.equal(await publicPage.inputValue('#installation-address'),'Москва, улица Тестовая, 10');
  assert(await publicPage.isHidden('#installation-moscow'));
  sql("DELETE FROM internet_rate_limits WHERE bucket=SHA2(CONCAT('installation-quote|127.0.0.1|',FLOOR(UNIX_TIMESTAMP()/900)),256)");
  const uncertain=await call(publicPage,'router_quote',{address:'г Москва, ул Неточная, д 4 к 2'},422);
  assert(uncertain.error.includes('координаты дома'));
  await publicPage.locator('#installation-address').fill('Тестовый адрес 18');
  await publicPage.click('#installation-calculate');
  await publicPage.waitForSelector('#installation-next');
  assert.equal((await publicPage.innerText('#installation-result strong')).replace(/\D/g,''),'17000');
  await publicPage.locator('#router-installation').screenshot({path:dir+'/router-main.png'});
  await publicPage.click('#installation-next');
  await login(publicPage,'changed-fixture-test');
  await publicPage.waitForSelector('#installation-result strong');
  assert.equal(await publicPage.inputValue('#order-purpose'),'router');
  assert.equal(await publicPage.inputValue('#installation-address'),'Тестовый адрес 18');
  await publicPage.setViewportSize({width:390,height:1100});await fit(publicPage);
  await publicPage.check('[name=installation_plan][value=monthly]');
  await publicPage.locator('#router-installation').screenshot({path:dir+'/router-mobile.png'});
  await publicPage.fill('#installation-address','Примерная, 4к2');
  await publicPage.click('#installation-calculate');
  await publicPage.waitForSelector('.installation-choice');
  assert(await publicPage.isDisabled('#order-submit'));
  await fit(publicPage);
  await publicPage.click('.installation-choice');
  await publicPage.waitForSelector('#installation-result strong');
  assert.equal((await publicPage.innerText('#installation-result strong')).replace(/\D/g,''),'12500');
  console.log('PASS address hints, region and house filtering, compact building, ambiguity, manual fallback, public and mobile account quotes');
  sql("DELETE FROM internet_rate_limits WHERE bucket=SHA2(CONCAT('installation-quote|127.0.0.1|',FLOOR(UNIX_TIMESTAMP()/900)),256)");
  await publicPage.fill('#installation-address','Тестовый адрес 40');
  assert(await publicPage.isDisabled('#order-submit'));
  await publicPage.click('#installation-calculate');await publicPage.waitForSelector('#installation-result strong');
  await publicPage.check('[name=installation_plan][value=lifetime]');
  assert.equal((await publicPage.innerText('#installation-result strong')).replace(/\D/g,''),'18500');
  await publicPage.click('#order-submit');
  await publicPage.waitForSelector('.installation-order-address');
  assert((await publicPage.innerText('.installation-order-address')).includes('Тестовый адрес 40'));
  const order=(await call(publicPage,'orders')).orders[0];
  assert.equal(Number(order.amount),18500);
  await call(publicPage,'submit_payment',{id:order.id,reference:'Fixture 13:15'});
  const admin=await page(1280);await call(admin,'login',{email:'admin@example.test',password:original});
  const adminOrder=(await call(admin,'admin_orders')).orders.find(x=>x.id===order.id);
  assert.equal(adminOrder.installation.address,'Тестовый адрес 40');
  assert(sql("SELECT body FROM internet_admin_events WHERE order_id='"+order.id+"'").includes('Тестовый адрес 40'));
  await call(admin,'review_order',{id:order.id,status:'paid'});
  await call(admin,'issue_subscription',{order_id:order.id,name:'INVALID',url:''},409);
  for(const [km,fee] of [[0,0],[10,1500],[11,3000],[25,3000],[26,4500],[50,4500],[51,4600]]){
   const {quote}=await call(p,'router_quote',{address:'Тестовый адрес '+km});
   assert.equal(quote.travel_fee,fee);assert.equal(quote.lifetime,14000+fee);
  }
  await call(p,'router_quote',{address:'Тестовый адрес 99'},422);
  await call(p,'router_quote',{address:'Тестовый адрес 98'},422);
  await call(p,'create_order',{purpose:'router',plan:'monthly',amount:1,quote_id:'forged'},409);
  const {quote}=await call(p,'router_quote',{address:'Тестовый адрес 0'});
  const next=await call(p,'create_order',{purpose:'router',plan:'monthly',amount:1,quote_id:quote.id},201);
  assert.equal(next.amount,quote.monthly);
  assert.deepEqual(errors,[]);
  console.log('PASS public calculator to authenticated checkout, both plans, admin notice, approval, bad addresses, tampered totals, MKAD distance boundaries and mobile width');
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exit(1);});
