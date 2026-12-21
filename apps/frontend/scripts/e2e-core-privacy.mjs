// Real Core/PostgreSQL/Redis privacy lifecycle. Only operator disclosure copy is a guarded test fixture.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { request as playwrightRequest } from 'playwright';
import { evaluateCoreMutationGate } from './core-e2e-guard.mjs';
import { checkCoreBrowserFixture } from './core-browser-fixture.mjs';
import { shellAction, launchBrowser, navigateClientSide, selectDropdown, stableScreenshot } from './e2e-support.mjs';
const env=process.env;
if(process.argv.includes('--check-guard')){const result=await evaluateCoreMutationGate(env);assert.equal(result.allowed,false);console.log('Core privacy mutations refuse without disposable runtime proof.');process.exit(0);}
const proof=await playwrightRequest.newContext({ignoreHTTPSErrors:true});let gate;
try{gate=await evaluateCoreMutationGate(env,async url=>{const response=await proof.get(url);return{status:response.status(),json:()=>response.json()};});}finally{await proof.dispose();}assert.equal(gate.allowed,true,gate.reasons.join('; '));
checkCoreBrowserFixture(env, 'privacy');
function fixture(command,...args){assert.ok(env.CORE_TEST_CONTAINER);try{return JSON.parse(execFileSync('docker',['exec',env.CORE_TEST_CONTAINER,'php','tests/e2e/core-auth-fixture.php',command,...args],{encoding:'utf8',stdio:['ignore','pipe','pipe']}));}catch{throw new Error('Disposable privacy fixture failed; private output suppressed.');}}
const actors=fixture('seed').accounts;const actor=actors.reset;const setup=fixture('privacy-prepare',actor.email,actors.operator.email);
const browser=await launchBrowser();const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1440,height:1100}});
await context.addInitScript(()=>{localStorage.setItem('platform.locale','en');localStorage.setItem('platform.theme','dark');});
const page=await context.newPage();const errors=[];const states=[];let access;
const diagnosticPath = (url) => new URL(url, env.CORE_API_URL).pathname
  .replace(/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/gi, ':id');
const pending=new Map();const network=[];
page.on('request',request=>{const path=diagnosticPath(request.url());if(path.includes('/privacy/'))pending.set(request,{path,started:Date.now()});});
page.on('requestfinished',request=>{const item=pending.get(request);if(item){network.push({path:item.path,finished:true,ms:Date.now()-item.started});pending.delete(request);}});
page.on('requestfailed',request=>{const item=pending.get(request);if(item){network.push({path:item.path,failure:request.failure()?.errorText,ms:Date.now()-item.started});pending.delete(request);}});
page.on('pageerror',error=>errors.push(error.message));page.on('response',async response=>{if(/\/api\/auth\/(login|refresh)$/.test(new URL(response.url()).pathname)&&response.ok()){const body=await response.json().catch(()=>null);if(body?.data?.accessToken)access=body.data.accessToken;}});
async function api(path, { method = 'GET', data, token = access, status = 200 } = {}) {
  let response;
  try {
    response = await context.request.fetch(env.CORE_API_URL + '/api' + path, {
      method, data, headers: token ? { Authorization: `Bearer ${token}` } : {}, timeout: 10000,
    });
  } catch (error) {
    const reason = error instanceof Error && error.name === 'TimeoutError' ? 'timed out' : 'request failed';
    throw new Error(`${method} ${diagnosticPath('/api' + path)}: ${reason}`);
  }
  assert.equal(response.status(), status, diagnosticPath(path));
  return response;
}
async function loginApi(account){const response=await api('/auth/login',{method:'POST',data:{identifierType:'email',identifier:account.email,password:account.password},token:null});return(await response.json()).data;}
const first=await loginApi(actors.operator);assert.equal(first.status,'mfa_required');const operator=(await(await api('/auth/mfa/verify',{method:'POST',data:{challengeToken:first.challengeToken,totpCode:null,recoveryCode:actors.operator.recoveryCode},token:null})).json()).data;
const other=await loginApi(actors.reader);assert.equal(other.status,'authenticated');
const state=()=>fixture('privacy-state',actor.email);
async function create(type,representative=false){await navigateClientSide(page,'/admin/profile/privacy');await page.getByRole('button',{name:'New request',exact:true}).click();if(representative)await selectDropdown(page,'core-privacy-subject',setup.representationId);await selectDropdown(page,'core-privacy-type',type);const submitted=page.waitForResponse(response=>response.request().method()==='POST'&&new URL(response.url()).pathname.endsWith('/privacy/requests')||response.request().method()==='POST'&&new URL(response.url()).pathname.endsWith('/'+setup.representationId+'/requests'));await page.getByRole('dialog').getByRole('button',{name:'Submit request',exact:true}).click();const reply=await submitted;assert.equal(reply.status(),201);const id=(await reply.json()).data.id;await page.waitForURL(url=>url.pathname==='/admin/profile/privacy/'+id);await page.getByText(id,{exact:true}).waitFor();return id;}
async function ready(id){for(const toStatus of ['in_review','in_progress'])await api('/core/privacy/requests/'+id+'/transition',{method:'POST',data:{toStatus},token:operator.accessToken});await page.getByRole('button',{name:'Refresh',exact:true}).click();await page.getByRole('button',{name:'Receive response',exact:true}).waitFor();}
async function receive(id,kind,representative=false){const suffix=representative?`/auth/me/privacy/representations/${setup.representationId}/requests/${id}/${kind}`:`/auth/me/privacy/requests/${id}/${kind}`;const event=page.waitForResponse(response=>new URL(response.url()).pathname==='/api'+suffix);await page.getByRole('button',{name:'Receive response',exact:true}).click();await page.getByRole('dialog').getByRole('button',{name:'Receive response',exact:true}).click();const reply=await event;assert.equal(reply.status(),200,suffix);assert.ok(reply.headers()['cache-control']?.includes('no-store'));const raw=await reply.text();const document=JSON.parse(raw);assert.equal(document.subjectPersonId,representative?setup.childPersonId:setup.subjectPersonId);assert.ok(!raw.includes(actors.reader.email));const modal=page.getByRole('dialog',{name:'Response to your request',exact:true});await modal.waitFor();const downloading=page.waitForEvent('download');await modal.getByRole('button',{name:'Save JSON file',exact:true}).click();const download=await downloading;const stream=await download.createReadStream();const chunks=[];for await(const chunk of stream)chunks.push(chunk);const bytes=Buffer.concat(chunks);assert.equal(bytes.toString('utf8'),raw);const proof=state();const evidence=proof.executions.find(row=>row.request_id===id&&row.status==='completed');assert.ok(evidence);assert.equal(evidence.sha256,createHash('sha256').update(bytes).digest('hex'));assert.equal(Number(evidence.size),bytes.length);assert.equal(proof.requests.find(row=>row.id===id).status,'completed');await stableScreenshot(page,'screenshots/core-privacy-real-response.png');await modal.getByRole('button',{name:'Close',exact:true}).click();await api(suffix,{status:404});return document;}
mkdirSync('screenshots',{recursive:true});
try{
  await page.goto(env.APP_URL+'/admin/login?redirect=/admin/profile/privacy');await page.locator('#admin-identifier').fill(actor.email);await page.locator('#admin-password').fill(actor.password);await page.locator('form button[type=submit]').click();await page.waitForURL(url=>url.pathname==='/admin/profile/privacy');await page.getByText('No requests yet',{exact:true}).waitFor();
  const accessId=await create('access');assert.equal(await page.getByRole('button',{name:'Receive response',exact:true}).count(),0);await api(`/auth/me/privacy/requests/${accessId}/data`,{status:404});await ready(accessId);const document=await receive(accessId,'data');assert.equal(document.schemaVersion,'1');assert.ok(JSON.stringify(document.sections).includes('PrivacyOwn'));
  states.push('self request/status/deadline/raw export completes once; downloaded bytes/SHA256/size match PostgreSQL execution evidence');
  const infoId=await create('processing_information');await ready(infoId);const information=await receive(infoId,'processing-information');assert.equal(information.schemaVersion,'privacy.processing_information.v1');assert.equal(information.operator.name,'Synthetic browser fixture operator');assert.ok(information.purposes.length>0);states.push('real self processing-information response with explicitly synthetic test operator disclosure metadata');
  const exportId=await create('export',true);await ready(exportId);const represented=await receive(exportId,'data',true);assert.ok(JSON.stringify(represented.sections).includes('PrivacyChild'));
  const representedInfoId=await create('processing_information',true);await ready(representedInfoId);await receive(representedInfoId,'processing-information',true);states.push('representation discovery, scoped submission and both representative response endpoints work through UI and real authority policy');
  const foreign=(await(await api('/auth/me/privacy/requests',{method:'POST',data:{requestType:'access'},token:other.accessToken,status:201})).json()).data.id;
  for(const toStatus of ['in_review','in_progress'])await api('/core/privacy/requests/'+foreign+'/transition',{method:'POST',data:{toStatus},token:operator.accessToken});
  await api('/auth/me/privacy/requests/'+foreign,{status:404});await api('/auth/me/privacy/requests/'+foreign+'/data',{status:404});await api('/auth/me/privacy/requests/'+accessId,{token:other.accessToken,status:404});
  await api(`/auth/me/privacy/representations/${setup.representationId}/requests`,{method:'POST',data:{requestType:'access',subjectPersonId:setup.childPersonId},token:other.accessToken,status:422});
  const otherAuthorities=(await(await api('/auth/me/privacy/representations',{token:other.accessToken})).json()).data.items;assert.equal(otherAuthorities.length,0);states.push('cross-account detail/export/discovery/submission denied with 404/422; no foreign document is downloadable');
  const revokedId=await create('access',true);await ready(revokedId);await api(`/core/privacy/representations/${setup.representationId}/revoke`,{method:'POST',data:{reasonCode:'privacy_browser_revocation'},token:operator.accessToken});
  const revoked=page.waitForResponse(response=>new URL(response.url()).pathname.endsWith('/requests/'+revokedId+'/data'));await page.getByRole('button',{name:'Receive response',exact:true}).click();await page.getByRole('dialog').getByRole('button',{name:'Receive response',exact:true}).click();assert.equal((await revoked).status(),404);await page.getByText('This request does not exist or you no longer have access. Return to your list or refresh.',{exact:true}).waitFor();assert.equal(state().executions.filter(row=>row.request_id===revokedId&&row.status==='completed').length,0);states.push('revoked representation blocks already-open response, hides detail and creates no completed issuance');
  for(let i=0;i<27;i++)await api('/auth/me/privacy/requests',{method:'POST',data:{requestType:'correction'},status:201});
  await navigateClientSide(page,'/admin/profile/privacy');await page.waitForFunction(()=>document.querySelectorAll('[data-testid="privacy-request-list"] > .app-card').length===25);await page.getByRole('button',{name:'Load more',exact:true}).click();const expected=state().requests.filter(row=>row.legal_representation_id===null).length;await page.waitForFunction(count=>document.querySelectorAll('[data-testid="privacy-request-list"] > .app-card').length===count,expected);await stableScreenshot(page,'screenshots/core-privacy-real-list.png');
  const durations=[];await Promise.all(Array.from({length:20},async()=>{for(let i=0;i<5;i++){const path=i%2?'/auth/me/privacy/representations':'/auth/me/privacy/requests?limit=26&offset=0';const start=performance.now();const response=await api(path);const data=(await response.json()).data;const rows=Array.isArray(data)?data:data.items;assert.ok(Array.isArray(rows));assert.ok(rows.every(row=>row.subjectPersonId===setup.subjectPersonId));durations.push(performance.now()-start);}}));durations.sort((a,b)=>a-b);const load={requests:100,concurrency:20,errors:0,p95Ms:Math.round(durations[Math.ceil(durations.length*.95)-1])};
  states.push('real pagination beyond 25 rows and 100 authenticated read requests at concurrency 20 preserve scope isolation');
  await shellAction(page, 'logout', 'Sign out');await page.waitForURL(url=>url.pathname==='/admin/login');assert.equal(await page.locator('[data-testid="privacy-request-list"]').count(),0);assert.deepEqual(errors,[]);writeFileSync('screenshots/core-privacy-real-results.json',JSON.stringify({passed:true,realBackend:true,syntheticOperatorMetadata:true,load,states},null,2));console.log(JSON.stringify({passed:true,realBackend:true,syntheticOperatorMetadata:true,load,states}));
}catch(error){console.error(JSON.stringify({privacyNetwork:network.slice(-12),pending:[...pending.values()].map(item=>({path:item.path,ms:Date.now()-item.started}))}));await page.screenshot({path:'screenshots/core-privacy-real-failure.png'}).catch(()=>{});throw error;}finally{await browser.close();}
