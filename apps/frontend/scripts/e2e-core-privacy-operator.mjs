// Real operator UI/Core/PG/Redis lifecycle. Disclosure metadata are test-only and synthetic.
import assert from 'node:assert/strict';
import { createHash, randomUUID } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { request as playwrightRequest } from 'playwright';
import { evaluateCoreMutationGate } from './core-e2e-guard.mjs';
import { checkCoreBrowserFixture } from './core-browser-fixture.mjs';
import { signOutCore, launchBrowser, navigateClientSide, selectDropdown, stableScreenshot } from './e2e-support.mjs';
const env=process.env;
if(process.argv.includes('--check-guard')){const result=await evaluateCoreMutationGate(env);assert.equal(result.allowed,false);console.log('Operator privacy mutations refuse without disposable runtime proof.');process.exit(0);}
const proof=await playwrightRequest.newContext({ignoreHTTPSErrors:true});let gate;try{gate=await evaluateCoreMutationGate(env,async url=>{const r=await proof.get(url);return{status:r.status(),json:()=>r.json()};});}finally{await proof.dispose();}assert.equal(gate.allowed,true,gate.reasons.join('; '));
checkCoreBrowserFixture(env, 'privacy');
function fixture(command,...args){assert.ok(env.CORE_TEST_CONTAINER);try{return JSON.parse(execFileSync('docker',['exec',env.CORE_TEST_CONTAINER,'php','tests/e2e/core-auth-fixture.php',command,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']}));}catch{throw new Error('Disposable operator fixture failed; private output suppressed.');}}
const actors=fixture('seed').accounts;const actor=actors.operator;const subject=actors.reset;const setup=fixture('privacy-prepare',subject.email,actor.email);const state=()=>fixture('operator-state',subject.email);const ownState=()=>fixture('operator-state',actor.email);
const network=[];const pending=new Map();
const browser=await launchBrowser();const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1440,height:1100}});await context.addInitScript(()=>{localStorage.setItem('platform.locale','en');localStorage.setItem('platform.theme','dark');});const page=await context.newPage();const errors=[];const states=[];let access;let beats=0;let clientId;page.on('pageerror',e=>errors.push(e.message));page.on('request',req=>{if(new URL(req.url()).pathname==='/api/auth/me/presence/heartbeat'){beats++;clientId=req.headers()['x-client-instance-id'];}});page.on('response',async response=>{if(/\/api\/auth\/(login|mfa\/verify|refresh)$/.test(new URL(response.url()).pathname)&&response.ok()){const body=await response.json().catch(()=>null);if(body?.data?.accessToken)access=body.data.accessToken;}});
async function api(path,{method='GET',data,token=access,status=200}={}){const response=await context.request.fetch(env.CORE_API_URL+'/api'+path,{method,data,headers:token?{Authorization:`Bearer ${token}`}:{},timeout:15000});assert.equal(response.status(),status,path);return response;}
page.on('request',req=>{const path=new URL(req.url()).pathname;if(path.includes('/privacy/')||path.endsWith('/settings'))pending.set(req,{path,method:req.method(),started:Date.now()});});
page.on('requestfinished',req=>{const item=pending.get(req);if(item){network.push({path:item.path,method:item.method,ms:Date.now()-item.started});pending.delete(req);}});
page.on('requestfailed',req=>{const item=pending.get(req);if(item){network.push({path:item.path,method:item.method,failure:req.failure()?.errorText,ms:Date.now()-item.started});pending.delete(req);}});
const owner=(await(await api('/auth/login',{method:'POST',data:{identifierType:'email',identifier:subject.email,password:subject.password},token:null})).json()).data;assert.equal(owner.status,'authenticated');
async function create(type){return(await(await api('/auth/me/privacy/requests',{method:'POST',data:{requestType:type},token:owner.accessToken,status:201})).json()).data.id;}
async function detail(id){await navigateClientSide(page,'/admin/privacy/requests/'+id);await page.getByText(id,{exact:true}).waitFor();await page.getByRole('button',{name:'Refresh',exact:true}).waitFor();await page.waitForFunction(()=>!document.querySelector('.core-privacy .app-button[aria-busy=true]'));}
async function open(name){await page.getByRole('button',{name,exact:true}).click();await page.getByRole('dialog',{name,exact:true}).waitFor();}
async function execute(name){const modal=page.getByRole('dialog',{name,exact:true});await page.locator('#op-action-ack').check();await modal.getByRole('button',{name,exact:true}).click();await modal.waitFor({state:'hidden'});await page.getByText('The server confirmed the operation. Review its current state below.',{exact:true}).waitFor();await page.waitForFunction(()=>!document.querySelector('.core-privacy .app-button[aria-busy=true]'));}
async function intake(type) {
  await navigateClientSide(page, '/admin/privacy');
  await open('New request');
  for (let i = 0; i < 100; i++) {
    await page.waitForFunction(() => !document.querySelector('[role=dialog] .app-button[aria-busy=true]'));
    const more = page.getByRole('button', { name: 'Load more people', exact: true });
    if (!await more.count()) break;
    await more.click();
  }
  const person = page.locator('#op-person');
  const ack = page.locator('#op-intake-ack');
  const evidence = page.locator('#op-evidence');
  const proof = page.locator('#op-representative-proof');
  const submit = page.getByRole('dialog').getByRole('button', { name: 'Register request', exact: true });
  const unconfirmed = async () => {
    assert.equal(await ack.isChecked(), false);
    assert.equal(await submit.isDisabled(), true);
  };
  await person.click();
  const other = await page.locator('#op-person-menu [data-menu-id]').evaluateAll(
    (choices, id) => choices.map((option) => option.dataset.menuId).find((value) => value !== id),
    setup.subjectPersonId,
  );
  assert.ok(other);
  await selectDropdown(page, 'op-person', other);
  await selectDropdown(page, 'op-verification', 'document_checked');
  await evidence.fill('document://disposable-evidence');
  await proof.fill('case://disposable-proof');
  await ack.check();
  assert.equal(await submit.isEnabled(), true);
  await selectDropdown(page, 'op-person', setup.subjectPersonId);
  assert.ok((await person.innerText()).includes(setup.subjectPersonId));
  await unconfirmed();
  assert.equal(await evidence.inputValue(), '');
  assert.equal(await proof.inputValue(), '');
  await selectDropdown(page, 'op-verification', 'document_checked');
  if (type === 'access') await selectDropdown(page, 'op-intake-type', 'export');
  await evidence.fill('document://operator-browser-proof');
  await ack.check();
  await selectDropdown(page, 'op-intake-type', type);
  await unconfirmed();
  await ack.check();
  await proof.fill('case://updated-proof');
  await unconfirmed();
  await proof.press('Escape');
  await page.getByRole('button', { name: 'Keep editing', exact: true }).click();
  assert.equal(await proof.inputValue(), 'case://updated-proof');
  assert.equal(await evidence.inputValue(), 'document://operator-browser-proof');
  await proof.clear();
  await ack.check();
  const creating = page.waitForResponse((response) =>
    new URL(response.url()).pathname === '/api/core/privacy/requests/intake' && response.request().method() === 'POST');
  await submit.dblclick();
  const created = await creating;
  assert.equal(created.status(), 201);
  const createdId = (await created.json()).data.id;
  await page.waitForURL((url) => url.pathname === '/admin/privacy/requests/' + createdId);
  await page.getByText(createdId, { exact: true }).waitFor();
  return createdId;
}
async function transition(status){await open('Change status');await selectDropdown(page,'op-next-status',status);await execute('Change status');}
async function ready(id){await detail(id);await transition('in_review');await transition('in_progress');}
async function issue(id, suffix) {
  const title = 'Issue response';
  await open(title);
  const confirmation = page.getByRole('dialog', { name: title, exact: true });
  await confirmation.locator('#op-action-ack').check();
  const path = `/core/privacy/requests/${id}/${suffix}`;
  const [reply] = await Promise.all([
    page.waitForResponse(response => new URL(response.url()).pathname === `/api${path}`),
    confirmation.getByRole('button', { name: title, exact: true }).click(),
  ]);
  assert.equal(reply.status(), 200, path);
  assert.ok(reply.headers()['cache-control']?.includes('no-store'));
  const raw = await reply.text();
  await confirmation.waitFor({ state: 'hidden' });
  await page.getByText('The server confirmed the operation. Review its current state below.', { exact: true }).waitFor();
  const modal = page.getByRole('dialog', { name: 'Response', exact: true });
  await modal.waitFor();
  const downloading = page.waitForEvent('download');
  await modal.getByRole('button', { name: 'Save JSON', exact: true }).click();
  const download = await downloading;
  const chunks = [];
  for await (const chunk of await download.createReadStream()) chunks.push(chunk);
  const bytes = Buffer.concat(chunks);
  assert.equal(bytes.toString('utf8'), raw);
  const evidence = state().executions.find(item => item.request_id === id && item.status === 'completed');
  assert.ok(evidence);
  assert.equal(evidence.sha256, createHash('sha256').update(bytes).digest('hex'));
  assert.equal(Number(evidence.size), bytes.length);
  assert.equal(JSON.parse(raw).subjectPersonId, setup.subjectPersonId);
  await stableScreenshot(page, 'screenshots/core-privacy-operator-real-response.png');
  await modal.getByRole('button', { name: 'Close', exact: true }).click();
  await api(path, { status: 404 });
}
async function verifyOfflineNoticeDelivery() {
  const response = (path, method = 'GET') => page.waitForResponse(
    res => new URL(res.url()).pathname === path && res.request().method() === method,
  );
  const suffix = randomUUID().slice(0, 8);
  // The directory is paginated by family name. Keep this synthetic record on the first page.
  const familyName = 'AaaaOffline' + suffix.replace(/\d/g, digit => String.fromCharCode(97 + Number(digit)));
  await navigateClientSide(page, '/admin/persons');
  await page.getByRole('button', { name: 'Create', exact: true }).click();
  const form = page.getByRole('dialog');
  await form.locator('input[id$=givenName]').fill('Synthetic');
  await form.locator('input[id$=familyName]').fill(familyName);
  const submitted = response('/api/core/persons', 'POST');
  await form.getByRole('button', { name: 'Save', exact: true }).click();
  const person = await submitted;
  assert.equal(person.status(), 201);
  const { data: { id } } = await person.json();
  const path = `/api/core/persons/${id}/collection-notices`;
  const details = page.getByRole('dialog', { name: 'Details' });
  async function openRecord() {
    await page.reload();
    const row = page.locator(`[data-row-key="${id}"]`);
    await row.getByRole('button', { name: /^Actions for / }).click();
    const loaded = response(path);
    await page.getByRole('menuitem', { name: 'View record', exact: true }).click();
    await details.waitFor();
    const list = await loaded;
    assert.equal(list.status(), 200);
    return (await list.json()).data.items;
  }

  const pendingNotices = await openRecord();
  assert.equal(pendingNotices.length, 1);
  const [notice] = pendingNotices;
  assert.equal(notice.source, 'administrator');
  assert.equal(notice.version, 'test-notice-v1');
  assert.equal(notice.sha256, createHash('sha256').update(notice.text).digest('hex'));
  await details.getByRole('heading', { name: `Version ${notice.version}`, exact: true }).waitFor();
  await details.getByText(notice.text, { exact: true }).waitFor();
  const submit = details.getByRole('button', { name: 'Record delivery', exact: true });
  const reference = details.getByRole('textbox', { name: 'Delivery evidence reference' });
  const issuePath = `${path}/${notice.id}/issue`;
  const deliveries = [];
  const track = request => {
    if (request.method() === 'POST' && new URL(request.url()).pathname === issuePath) {
      deliveries.push(request.postDataJSON());
    }
  };
  page.on('request', track);
  try {
    assert.ok(await submit.isDisabled());
    await reference.press('Enter');
    await reference.fill('paper://');
    assert.ok(await submit.isDisabled());
    await reference.press('Enter');
    assert.deepEqual(deliveries, []);
    const evidenceReference = 'paper://synthetic-' + suffix;
    await reference.fill(evidenceReference);
    const issued = response(issuePath, 'POST');
    const refreshed = response(path);
    await reference.press('Tab');
    assert.ok(await submit.evaluate(button => button.matches(':focus-visible')));
    await page.keyboard.press('Enter');
    const delivery = await issued;
    assert.equal(delivery.status(), 200);
    assert.equal((await delivery.json()).data.issued, true);
    const list = await refreshed;
    assert.equal(list.status(), 200);
    assert.deepEqual((await list.json()).data.items, []);
    await details.getByText('Delivery recorded', { exact: true }).waitFor();
    assert.equal(await reference.count(), 0);
    assert.deepEqual(await openRecord(), []);
    assert.equal(await submit.count(), 0);
    assert.deepEqual(deliveries, [{ version: notice.version, sha256: notice.sha256, evidenceReference }]);
  } finally {
    page.off('request', track);
  }
  await page.keyboard.press('Escape');
  await details.waitFor({ state: 'hidden' });
  states.push('offline notice delivery for an unregistered person requires evidence and persists after reload');
}
mkdirSync('screenshots',{recursive:true});
try{
 await page.goto(env.APP_URL+'/admin/login?redirect=/admin/privacy');await page.locator('#admin-identifier').fill(actor.email);await page.locator('#admin-password').fill(actor.password);await page.locator('form button[type=submit]').click();await page.locator('#admin-totp').waitFor();await page.locator('#admin-mfa-toggle-recovery').click();await page.locator('#admin-recovery').fill(actor.recoveryCode);await page.locator('form button[type=submit]').click();await page.waitForURL(url=>url.pathname==='/admin/privacy');
 const purposes=(await(await api('/core/privacy/requests/options')).json()).data.purposeCodes;assert.deepEqual(purposes,['test.processing','test.required']);
 const correction=await intake('correction');assert.ok(state().requests.some(r=>r.id===correction&&r.request_type==='correction'));
 await transition('in_review');await open('Confirm evidence');await execute('Confirm evidence');await transition('in_progress');await open('Apply correction');await page.locator('#op-value-0').fill('OperatorCorrected');await page.getByRole('button',{name:'Add another field',exact:true}).click();await page.locator('#op-value-1').fill('VerifiedFamily');await execute('Apply correction');assert.equal(state().profile.given_name,'OperatorCorrected');assert.equal(state().profile.family_name,'VerifiedFamily');assert.equal(state().requests.find(r=>r.id===correction).status,'completed');assert.equal(state().executions.filter(e=>e.request_id===correction&&e.execution_code==='data_correction'&&e.status==='completed').length,1);states.push('operator MFA login, typed offline intake, evidence deadline and one multi-field person correction persist in PostgreSQL');
 const correctingContact=await create('correction');await ready(correctingContact);await open('Confirm evidence');await execute('Confirm evidence');const contactId=state().contacts[0].id;await open('Apply correction');await selectDropdown(page,'op-target','core.person_contact');await selectDropdown(page,'op-contact',contactId);await page.locator('#op-value-0').fill('operator-corrected@example.test');await page.getByRole('button',{name:'Add another field',exact:true}).click();await page.locator('#op-clear-1').check();await page.getByRole('button',{name:'Add another field',exact:true}).click();await page.locator('#op-primary-2').check();await execute('Apply correction');const contact=state().contacts.find(c=>c.id===contactId);assert.equal(contact.value,'operator-corrected@example.test');assert.equal(contact.label,null);assert.equal(contact.is_primary,true);states.push('contact picker is subject-bound; value, explicit null and boolean correction persist in one completed execution');
 const accessId=await create('access');await detail(accessId);await open('Extend deadline');await page.locator('#op-reason').fill('additional_information');await execute('Extend deadline');assert.equal(await page.getByRole('button',{name:'Extend deadline',exact:true}).count(),0);
 for(const scope of ['subject','purpose','resource']){await open('Restrict processing');await selectDropdown(page,'op-scope',scope);if(scope==='purpose')await selectDropdown(page,'op-purpose','test.processing');if(scope==='resource'){await selectDropdown(page,'op-target','core.person_contact');await selectDropdown(page,'op-contact',contactId);}await page.locator('#op-reason').fill('accuracy_review');await execute('Restrict processing');const active=state().blocks.filter(b=>b.source_request_id===accessId&&b.released_at===null);assert.equal(active.length,1);assert.equal(active[0].scope_type,scope);await open('Release restriction');await page.locator('#op-reason').fill('review_complete');await execute('Release restriction');assert.equal(state().blocks.filter(b=>b.source_request_id===accessId&&b.released_at===null).length,0);}
 states.push('authoritative deadline extension and real subject/purpose/contact restrictions with targeted releases');await transition('in_review');await transition('in_progress');assert.equal(await page.getByRole('button',{name:'Issue response',exact:true}).count(),0);await api(`/core/privacy/requests/${accessId}/data`,{status:404});const offlineAccess=await intake('access');await ready(offlineAccess);await issue(offlineAccess,'data');const info=await intake('processing_information');await ready(info);await issue(info,'processing-information');states.push('both operator response endpoints deliver once; downloaded raw bytes/SHA256/size match PostgreSQL execution evidence');
 const terminal=await create('processing_termination');await ready(terminal);await open('Stop processing');const terminating=page.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/'+terminal+'/processing-termination/execute'));await page.locator('#op-action-ack').check();await page.getByRole('dialog').getByRole('button',{name:'Stop processing',exact:true}).click();const outcome=await terminating;
 if(outcome.status()===200){await page.getByRole('dialog',{name:'Stop processing',exact:true}).waitFor({state:'hidden'});const result=(await outcome.json()).data;assert.ok(['completed','partially_completed'].includes(result.status));assert.equal(state().requests.find(r=>r.id===terminal).status,result.status);assert.equal(state().executions.filter(e=>e.request_id===terminal&&e.execution_code==='processing_termination'&&e.status==='completed').length,1);assert.equal(state().contacts.length,1);states.push('real termination execution produces authoritative outcome/evidence and keeps stored contact rows');}
 else {assert.equal(outcome.status(),422);await page.getByRole('dialog').getByRole('alert').waitFor();assert.equal(state().requests.find(r=>r.id===terminal).status,'in_progress');assert.equal(state().executions.filter(e=>e.request_id===terminal&&e.status==='completed').length,0);await page.getByRole('dialog').getByRole('button',{name:'Cancel',exact:true}).click();states.push('termination fails closed for incomplete configured contributors; no fake completion or successful execution evidence');}
 await stableScreenshot(page,'screenshots/core-privacy-operator-real-detail.png');
 await api('/core/privacy/requests/options',{token:owner.accessToken,status:403});await api('/core/privacy/requests/'+accessId,{token:owner.accessToken,status:403});await api('/core/privacy/requests/'+terminal+'/processing-termination/execute',{method:'POST',data:{},token:owner.accessToken,status:403});await api('/core/privacy/requests/'+accessId+'/blocks',{method:'POST',data:{scopeType:'subject',reasonCode:'unauthorized'},token:owner.accessToken,status:403});states.push('basic Core account cannot use operator registry/detail/restriction/termination endpoints');
 const durations=[];await Promise.all(Array.from({length:20},async()=>{for(let i=0;i<5;i++){const start=performance.now();const response=await api(i%2?'/core/privacy/requests/options':`/core/privacy/requests?limit=25&offset=0&subjectPersonId=${setup.subjectPersonId}`);const data=(await response.json()).data;if(data.items)assert.ok(data.items.every(r=>r.subjectPersonId===setup.subjectPersonId));durations.push(performance.now()-start);}}));durations.sort((a,b)=>a-b);const load={requests:100,concurrency:20,errors:0,p95Ms:Math.round(durations[Math.ceil(durations.length*.95)-1])};
 await verifyOfflineNoticeDelivery();
 await navigateClientSide(page,'/admin/profile/preferences');await page.locator('#core-profile-online').waitFor();assert.equal(beats,0);await page.locator('#core-profile-online').check();assert.equal(beats,0);const heartbeat=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/auth/me/presence/heartbeat');await page.locator('.core-preferences__settings form button[type=submit]').click();assert.equal((await heartbeat).status(),200);await page.getByText('Online status updated.',{exact:true}).waitFor();const presence=ownState().presence;assert.equal(presence.exists,true);assert.ok(presence.ttl>0&&presence.ttl<=90);assert.equal(presence.visible,'online');assert.equal(presence.client,clientId);assert.match(clientId,/^[a-f0-9-]{36}$/);
 await page.locator('#core-profile-online').uncheck();await page.locator('.core-preferences__settings form button[type=submit]').click();await page.getByText('Online status is hidden. No heartbeat is sent.',{exact:true}).waitFor();assert.equal(ownState().presence.visible,'hidden');await page.locator('#core-profile-online').check();const heartbeatAgain=page.waitForResponse(r=>new URL(r.url()).pathname==='/api/auth/me/presence/heartbeat');await page.locator('.core-preferences__settings form button[type=submit]').click();await heartbeatAgain;
 await signOutCore(page, 'Sign out');
 assert.equal(ownState().presence.exists,false);states.push('saved opt-in creates real Redis presence with TTL/client identity; opt-out hides it and authenticated logout removes this client entry');
 const browserProtocol=await page.evaluate(()=>performance.getEntriesByType('navigation')[0]?.nextHopProtocol??null);assert.deepEqual(errors,[]);writeFileSync('screenshots/core-privacy-operator-real-results.json',JSON.stringify({passed:true,realBackend:true,syntheticOperatorDisclosureMetadata:true,browserProtocol,load,states},null,2));console.log(JSON.stringify({passed:true,realBackend:true,syntheticOperatorDisclosureMetadata:true,browserProtocol,load,states}));
}catch(error){console.error(JSON.stringify({network:network.slice(-10),pending:[...pending.values()].map(r=>({path:r.path,method:r.method,ms:Date.now()-r.started}))}));await page.screenshot({path:'screenshots/core-privacy-operator-real-failure.png'}).catch(()=>{});throw error;}finally{await browser.close();}
