/** Real rendered fixture HTML and real provider static JS, with all live traffic blocked. */
import fs from 'node:fs';
import path from 'node:path';
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import crypto from 'node:crypto';
import {fileURLToPath} from 'node:url';

const [outDir, staticDir] = process.argv.slice(2).map(p => path.resolve(p));
const longWithdrawal = process.argv.includes('--long-withdrawal');
const policyOnly = process.argv.includes('--policy-only');
const localRoot = policyOnly ? fileURLToPath(new URL('../tmp/p8-fixture', import.meta.url)) : null;
const fixture = JSON.parse(fs.readFileSync(path.join(outDir, 'fixture-web.json')));
const staticInfo = JSON.parse(fs.readFileSync(path.join(staticDir, 'static-js.json')));
const assets = new Map();
for (const name of ['ga4-static', 'baidu-static']) {
  const info = staticInfo[name];
  const body = fs.readFileSync(path.join(staticDir, name + '.js'));
  assert.equal(crypto.createHash('sha256').update(body).digest('hex'), info.sha256);
  assets.set(info.url, {name, body});
}
const trackerMeta = path.join(outDir, 'baidu-url-change-static.json');
if (fs.existsSync(trackerMeta)) {
  const info = JSON.parse(fs.readFileSync(trackerMeta));
  const body = fs.readFileSync(path.join(outDir, 'baidu-url-change-static.js'));
  assert.equal(crypto.createHash('sha256').update(body).digest('hex'), info.sha256);
  assets.set(info.url, {name: 'baidu-url-change-static', body});
}
const port = 19612;
const profile = path.join(outDir, 'p8-chrome-profile-' + process.pid);
const chrome = spawn('/usr/bin/google-chrome', ['--headless', '--disable-gpu', '--disable-dev-shm-usage', '--no-first-run', '--no-default-browser-check', '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-quic', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost', '--proxy-server=http://127.0.0.1:9', '--proxy-bypass-list=<-loopback>', '--user-data-dir=' + profile, '--remote-debugging-port=' + port, 'about:blank'], {stdio: 'ignore'});
const sleep = ms => new Promise(r => setTimeout(r, ms));
const results = [];
let ws;
let current;
let serial = 0;
const pending = new Map();
function save() { fs.writeFileSync(path.join(outDir, longWithdrawal ? 'browser-withdrawal-extended.json' : 'browser-integration.json'), JSON.stringify(results, null, 2)); }
function cdp(method, params = {}) {
  return new Promise((resolve, reject) => {
    const id = ++serial;
    pending.set(id, {resolve, reject});
    ws.send(JSON.stringify({id, method, params}));
    setTimeout(() => { if (pending.delete(id)) reject(new Error(`CDP timeout: ${method}`)); }, 15000).unref();
  });
}
function evaluate(expression) {
  return cdp('Runtime.evaluate', {expression, returnByValue: true}).then(r => {
    if (r.exceptionDetails) throw new Error(r.exceptionDetails.text + ': ' + (r.exceptionDetails.exception?.description ?? ''));
    return r.result.value;
  });
}
function classify(url) {
  if (url.pathname === '/g/collect') return 'ga-collect';
  if (url.hostname === 'hm.baidu.com' && url.pathname === '/hm.gif') return 'baidu-collect';
  if (url.hostname.includes('googlesyndication') || url.hostname.includes('doubleclick')) return 'ads-or-auxiliary';
  return 'other';
}
async function snapshot() {
  const data = await evaluate(`(()=>({ready:document.readyState,
    initialized:!!window.swqPrivacyControllerInitialized,
    disabled:Object.keys(window).filter(k=>k.startsWith('ga-disable-')).map(k=>!!window[k]),
    commands:(window.dataLayer||[]).filter(x=>x&&x[0]).map(x=>x[0]==='consent'?[x[0],x[1],x[2]?.analytics_storage]:[x[0]]),
    tcfListeners:window.__p8?.listeners.length||0,
    providerControl:window.__p8?.providerControl||0,
    trackingCommands:window.__p8?.trackingCommands||[],
    privacyButton:[...document.querySelectorAll('button[data-swq-privacy-revoke]')].map(b=>!b.hidden),
    footerChoices:document.querySelectorAll('footer .swq-privacy-choices a').length,
    policyGuidance:document.querySelector('#privacy-choices + p a[href="/"]')?.href || null,
    canonical:document.querySelector('link[rel=canonical]')?.href || null,
    hreflang:[...document.querySelectorAll('link[hreflang]')].map(s=>s.hreflang).sort(),
    navigation:!!document.querySelector('header')&&!!document.querySelector('footer')&&!!document.querySelector('main'),
    consentState:window.__p8?.status,
    consentMarker:document.cookie.split('; ').find(c=>c.startsWith('p8_saved_choice=')) || null,
    consentScripts:[...document.scripts].filter(s=>/adsbygoogle|fundingchoicesmessages|googlefc|__tcfapi|googletagmanager|hm\.baidu\.com|swqPrivacyControllerInitialized/i.test(s.src+' '+s.textContent)).length,
    privacyClicks:window.__p8?.revocations||0,
    cookieOperations:window.__p8?.cookieOps||[],
    gaLoaded:[...document.scripts].filter(s=>s.src.includes('googletagmanager.com/gtag/js')).length,
    baiduLoaded:[...document.scripts].filter(s=>s.src.includes('hm.baidu.com/hm.js')).length,
    adLoaders:[...document.scripts].filter(s=>s.src.includes('adsbygoogle.js')).length
  }))()`);
  data.cookies = (await cdp('Network.getAllCookies')).cookies.map(c => c.name).filter(n => /^(_ga|Hm_|HMACCOUNT)/.test(n)).sort();
  data.collect = current.requests.filter(r => r.kind.endsWith('-collect')).map(r => ({phase:r.phase, kind:r.kind, event:r.event, host:r.host}));
  return data;
}
function check(condition, explanation) { if (!condition) throw new Error(explanation); }
const mock = `(()=>{
  const state={listeners:[],status:0,tc:null,revocations:0,cookieOps:[],trackingCommands:[],providerControl:0,phase:'initial'};
  window.__p8=state;
  const desc=Object.getOwnPropertyDescriptor(Document.prototype,'cookie');
  if(desc?.get&&desc?.set)Object.defineProperty(Document.prototype,'cookie',{configurable:true,get(){const s=Error().stack||'';if(/googletagmanager|hm\\.baidu|hmcdn\\.baidu/.test(s))state.cookieOps.push([state.phase,'read',s.includes('googletagmanager')?'ga':'baidu']);return desc.get.call(this)},set(v){const s=Error().stack||'';if(/googletagmanager|hm\\.baidu|hmcdn\\.baidu/.test(s))state.cookieOps.push([state.phase,'write',s.includes('googletagmanager')?'ga':'baidu']);return desc.set.call(this,v)}});
  const values={CONSENT_MODE_PURPOSE_STATUS_UNKNOWN:0,CONSENT_MODE_PURPOSE_STATUS_GRANTED:1,CONSENT_MODE_PURPOSE_STATUS_DENIED:2,CONSENT_MODE_PURPOSE_STATUS_NOT_APPLICABLE:3,CONSENT_MODE_PURPOSE_STATUS_NOT_CONFIGURED:4};
  window.googlefc={callbackQueue:[],ConsentModePurposeStatusEnum:values,getGoogleConsentModeValues:()=>({analyticsStoragePurposeConsentStatus:state.status}),showRevocationMessage:()=>{state.revocations++}};
  window.__tcfapi=(command,version,callback)=>{if(command==='addEventListener'){state.listeners.push(callback);if(state.tc)callback(state.tc,true)}else if(command==='ping')callback({gdprApplies:state.tc?.gdprApplies,cmpLoaded:!!state.tc,cmpStatus:'loaded',apiVersion:'2.2'},true);else if(command==='getTCData')callback(state.tc,!!state.tc)};
  state.ready=()=>{for(const entry of window.googlefc.callbackQueue)for(const cb of Object.values(entry))if(typeof cb==='function')cb()};
  state.emit=(status,own,phase,opts={})=>{state.phase=phase;state.status=status;state.tc={cmpStatus:opts.cmpStatus||'loaded',gdprApplies:opts.gdprApplies??status!==3,eventStatus:opts.eventStatus||'useractioncomplete',tcString:opts.tcString??(status===3?'':'p8-synthetic-tc-'+phase),publisher:{consents:own},purpose:{consents:{1:!!own[1],8:!!own[8]}},vendor:{consents:{755:status===1}}};if(opts.update&&window.gtag){window.gtag('consent','update',{analytics_storage:status===1?'granted':'denied'})}for(const cb of state.listeners)cb(state.tc,opts.success!==false)};
})();`;
try {
  let tab;
  for (let attempt=0; attempt<80; attempt++) {
    try { tab = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find(t=>t.type==='page'); if(tab)break; } catch {}
    await sleep(200);
  }
  check(tab, 'Chrome did not start');
  ws = new WebSocket(tab.webSocketDebuggerUrl);
  await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  ws.onmessage = ({data}) => {
    const msg = JSON.parse(data);
    if (msg.id) { const p=pending.get(msg.id);if(p){pending.delete(msg.id);msg.error?p.reject(Error(JSON.stringify(msg.error))):p.resolve(msg.result)}return; }
    if (msg.method !== 'Fetch.requestPaused') return;
    const {requestId,request,resourceType} = msg.params;
    const u=new URL(request.url);
    const kind=classify(u);
    const record={phase:current?.phase||'none',host:u.hostname,path:u.pathname,type:resourceType,kind,method:request.method,event:u.searchParams.get('en')||u.searchParams.get('et')||null,disposition:'blocked'};
    let body,ctype;
    if(current&&resourceType==='Document'&&request.url===current.url){body=current.html;ctype='text/html; charset=utf-8';record.disposition='replayed-fixture';}
    else if(current&&assets.has(request.url)){const a=assets.get(request.url);body=a.body;ctype='application/javascript';record.disposition='replayed-'+a.name;}
    else if(policyOnly&&u.hostname.endsWith('.swq-p0.test')&&/^\/(wp-content|wp-includes)\//.test(u.pathname)){
      const types={'.js':'application/javascript','.css':'text/css','.svg':'image/svg+xml','.png':'image/png','.jpg':'image/jpeg','.woff2':'font/woff2'};
      const file=path.resolve(localRoot,'.'+decodeURIComponent(u.pathname));
      ctype=types[path.extname(file)];
      if(ctype&&file.startsWith(localRoot+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile()){
        body=fs.readFileSync(file);record.disposition='replayed-local-static';
      }
    }
    if(current)current.requests.push(record);
    if(body)cdp('Fetch.fulfillRequest',{requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:ctype},{name:'Access-Control-Allow-Origin',value:'*'},{name:'Cache-Control',value:'no-store'}],body:body.toString('base64')}).catch(()=>{});
    else cdp('Fetch.failRequest',{requestId,errorReason:'BlockedByClient'}).catch(()=>{});
  };
  await cdp('Page.enable');await cdp('Runtime.enable');await cdp('Network.enable');await cdp('Network.setCacheDisabled',{cacheDisabled:true});await cdp('Network.setBypassServiceWorker',{bypass:true});await cdp('Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]});
  const cases=[];
  for(const lang of ['zh','en','ja'])for(const kind of ['home','post','policy'])for(const mobile of [false,true])cases.push({name:lang+'-'+kind,mobile});
  for(const lang of ['zh','en','ja','de'])cases.push({name:lang+'-embed',mobile:lang==='ja',embed:true});
  cases.push({name:'de-post',mobile:true});
  // The same cached policy document must be excluded for every saved choice.
  for(const lang of ['zh','en','ja']) {
    cases.push({name:lang+'-home',mobile:false,persisted:true});
    for(const saved of ['grant','denial','withdrawn'])cases.push({name:lang+'-policy',mobile:saved==='withdrawn',saved});
  }
  cases.push({name:'de-policy',mobile:false},{name:'de-policy',mobile:true,saved:'grant'});
  const hostMap={zh:'www.shuijingwanwq.com',en:'en.shuijingwanwq.com',ja:'ja.shuijingwanwq.com',de:'de.swq-p0.test'};
  if (longWithdrawal) { cases.splice(0,cases.length,{name:'zh-home',mobile:false,long:true},{name:'en-post',mobile:true,baiduOnly:true}); }
  if (policyOnly) { for(let i=cases.length-1;i>=0;i--)if(!cases[i].name.endsWith('-policy'))cases.splice(i,1); }
  for(const item of cases){
    let script;
    const source=fixture[item.name];
    const uri=new URL(source.url);
    // True provider static code sees the corresponding HTTPS origin; the document is solely local fixture HTML.
    const url=policyOnly ? source.url : 'https://'+hostMap[item.name.slice(0,2)]+uri.pathname;
    const row={...item,url,phase:'initial',requests:[],snapshots:{},checks:[]};
    current=null;
    try{
      check(source.status===200,'fixture HTTP failed');
      await cdp('Page.navigate',{url:'about:blank'});await cdp('Network.clearBrowserCookies');await cdp('Storage.clearDataForOrigin',{origin:new URL(url).origin,storageTypes:'all'});
      await cdp('Emulation.setDeviceMetricsOverride',{width:item.mobile?390:1440,height:item.mobile?844:900,deviceScaleFactor:1,mobile:item.mobile});
      const initial = item.saved
        ? `;window.__p8.emit(${item.saved==='grant'?1:2},${item.saved==='grant'?'{1:true,8:true}':'{}'},'stored-${item.saved}',{eventStatus:'tcloaded'});document.cookie='p8_saved_choice=${item.saved}; Path=/';`
        : item.persisted ? `;window.__p8.emit(2,{},'stored-denial',{eventStatus:'tcloaded'});` : '';
      script=await cdp('Page.addScriptToEvaluateOnNewDocument',{source:mock+initial});
      current={...row,html:fs.readFileSync(path.join(outDir,item.name+'.html'))};
      await cdp('Page.navigate',{url});await sleep(600);
      if(item.persisted)await evaluate(`(()=>{window.gtag?.('consent','update',{analytics_storage:'denied'});window.__p8.ready()})()`);
      row.snapshots.initial=await snapshot();
      const initialState=row.snapshots.initial;
      check(initialState.gaLoaded===0&&initialState.baiduLoaded===0&&initialState.collect.length===0&&initialState.cookies.length===0,'tracking before authorization');
      row.checks.push('no initial tag, cookie or collect');
      if(item.embed){check(!initialState.initialized&&initialState.adLoaders===0,'embed must be tracking and ad free');row.checks.push('embed without controller or ads');}
      else if(item.name.endsWith('-policy')){
        check(!initialState.initialized&&initialState.adLoaders===0&&initialState.consentScripts===0&&initialState.tcfListeners===0,'policy contains a consent-dependent script');
        check(initialState.privacyButton.length===0&&initialState.navigation&&initialState.canonical&&initialState.hreflang.length===4,'policy navigation, SEO or inactive choice button');
        check(initialState.policyGuidance===new URL('/',url).href,'policy guidance must link to its own language home');
        if(!item.name.startsWith('de-'))check(initialState.footerChoices===1,'policy footer guidance entry missing');
        if(item.saved)check(initialState.consentMarker==='p8_saved_choice='+item.saved,'saved choice fixture missing');
        if(policyOnly){
          const links=await evaluate(`(()=>{const toggle=document.querySelector('.tepll-pll-language-switcher-toggle');toggle.click();return {expanded:toggle.getAttribute('aria-expanded'),urls:[...document.querySelectorAll('.tepll-pll-language-switcher-dropdown a')].map(a=>a.href).sort(),footer:document.querySelector('footer .swq-privacy-choices a')?.href||null}})()`);
          const expected=Object.entries(fixture).filter(([k])=>k.endsWith('-policy')&&k!==item.name).map(([,v])=>v.url).sort();
          check(links.expanded==='true'&&JSON.stringify(links.urls)===JSON.stringify(expected),'actual language dropdown or translation URLs failed');
          if(!item.name.startsWith('de-'))check(links.footer===source.url+'#privacy-choices','policy footer link does not reach local guidance');
          row.checks.push('actual local language switcher opens with corresponding policy URLs');
        }
        await evaluate('window.__p8.ready()');await sleep(350);
        row.snapshots.excluded=await snapshot();
        check(row.snapshots.excluded.consentScripts===0&&row.snapshots.excluded.cookieOperations.length===0&&row.snapshots.excluded.cookies.length===0,'policy loaded statistics or touched their cookies');
        check(row.snapshots.excluded.consentState===initialState.consentState&&row.snapshots.excluded.consentMarker===initialState.consentMarker,'policy changed saved consent');
        check(!current.requests.some(r=>/googlesyndication|doubleclick|googletagmanager|google-analytics|analytics\.google\.com|fundingchoices|hm\.baidu\.com|hmcdn\.baidu\.com/i.test(r.host)),'policy issued a tracking, ad or CMP request');
        row.checks.push('server output excludes all tracking, ad and CMP scripts','normal navigation, canonical, four hreflang links and actionable home guidance','no related network or statistic cookies; saved choice preserved');
      }
      else if(item.persisted){check(initialState.initialized&&initialState.disabled[0]===true,'persisted denial must remain disabled');row.checks.push('fresh document with stored rejection remains blocked');}
      else{
        check(initialState.initialized&&initialState.adLoaders===1,'normal page controller or ad loader missing');
        check(initialState.commands[0]?.[0]==='consent'&&initialState.commands[0]?.[1]==='default'&&initialState.commands[0]?.[2]==='denied','analytics initial default not denied');
        let phase=async(name,status,own,opts={})=>{current.phase=name;await evaluate(`window.__p8.emit(${status},${JSON.stringify(own)},${JSON.stringify(name)},${JSON.stringify(opts)})`);await sleep(name==='ga-only'||name==='both'||name==='baidu-only'?1300:350);row.snapshots[name]=await snapshot();};
        await evaluate('window.__p8.ready()');
        await phase('unknown',0,{}, {eventStatus:'cmpuishown'});
        await phase('not-configured',4,{}, {eventStatus:'tcloaded'});
        await phase('denied',2,{}, {update:true});
        for(const k of ['unknown','not-configured','denied'])check(row.snapshots[k].gaLoaded===0&&row.snapshots[k].baiduLoaded===0,`unexpected loader ${k}`);
        row.checks.push('unknown, not configured and refused blocked');
        if(item.baiduOnly){
          await phase('baidu-only',2,{1:true,8:true},{update:true});
          check(row.snapshots['baidu-only'].gaLoaded===0&&row.snapshots['baidu-only'].baiduLoaded===1&&row.snapshots['baidu-only'].collect.some(r=>r.kind==='baidu-collect'),'Baidu-only actual provider grant failed');
          await phase('baidu-only-revoked',2,{}, {update:true});
          row.checks.push('Baidu-only grant loads Baidu while GA remains blocked');
        }
        await phase('ga-only',1,{}, {update:true});
        check(row.snapshots['ga-only'].gaLoaded===1&&row.snapshots['ga-only'].baiduLoaded===(item.baiduOnly?1:0),'GA-only independent authorization failed');
        await phase('one-purpose',1,{1:true}, {update:true});
        check(row.snapshots['one-purpose'].baiduLoaded===(item.baiduOnly?1:0),'single publisher purpose improperly authorized');
        await phase('both',1,{1:true,8:true}, {update:true});
        check(row.snapshots.both.gaLoaded===1&&row.snapshots.both.baiduLoaded===1,'dual authorization did not load both');
        check(row.snapshots.both.collect.some(r=>r.kind==='ga-collect')&&row.snapshots.both.collect.some(r=>r.kind==='baidu-collect'),'real provider collection attempts not observed after authorization');
        row.checks.push('actual provider collection attempts only after independently valid grant');
        // Let initial asynchronous measurement complete before changing choices.
        await sleep(1000);
        current.phase='revoke-open';
        const clicked=await evaluate(`(()=>{const t=document.querySelector('button[data-swq-privacy-revoke]:not([hidden])')||document.querySelector('footer .swq-privacy-choices a');if(t){t.click();return true}return false})()`);
        if(clicked){row.snapshots['revoke-open']=await snapshot();check(row.snapshots['revoke-open'].privacyClicks===1&&row.snapshots['revoke-open'].disabled[0]===true,'actual footer/button did not pause GA and open existing CMP');}
        else{check(item.name==='de-post','privacy choice entry missing');}
        if(item.long){await phase('stale-grant',1,{1:true,8:true},{eventStatus:'tcloaded',tcString:'p8-synthetic-tc-both'});check(row.snapshots['stale-grant'].disabled[0]===true,'stale grant reenabled GA while dialog open');}
        await phase('withdrawn',2,{}, {update:true});
        current.phase='after-withdrawal';
        await evaluate(`(()=>{window.__p8.phase='after-withdrawal';window.gtag?.('event','p8_isolated_after_withdrawal');window.dispatchEvent(new Event('scroll'));document.body.dispatchEvent(new MouseEvent('click',{bubbles:true}));document.dispatchEvent(new Event('visibilitychange'))})()`);
        if(item.long){await evaluate(`(()=>{history.pushState({},'',location.pathname+'?p8_offline_after_withdrawal=1');window.dispatchEvent(new Event('popstate'));document.dispatchEvent(new Event('visibilitychange'));})()`);}
        await sleep(item.long?20000:1500);row.snapshots['after-withdrawal']=await snapshot();
        check(row.snapshots['after-withdrawal'].disabled[0]===true,'GA disable lost after withdrawal');
        check(!row.snapshots['after-withdrawal'].collect.some(r=>r.phase==='after-withdrawal'),'measurement attempted following withdrawal');
        check(!row.snapshots['after-withdrawal'].cookieOperations.some(r=>r[0]==='after-withdrawal'),'statistic cookie access following withdrawal');
        row.checks.push('loaded provider withdrawal: no new request or cookie read/write during isolated new event and interactions');
        await phase('regrant',1,{1:true,8:true},{update:true});
        check(row.snapshots.regrant.gaLoaded===1&&row.snapshots.regrant.baiduLoaded===1&&row.snapshots.regrant.commands.filter(r=>r[0]==='config').length===1,'regrant reinitialized provider');
        check(row.snapshots.regrant.collect.filter(r=>r.host==='analytics.google.com'&&r.event==='page_view').length===1,'duplicate primary GA page_view');
        check(row.snapshots.regrant.collect.filter(r=>r.kind==='baidu-collect'&&r.event==='0').length===1,'duplicate Baidu page view');
        row.checks.push('regrant retains exactly one loader, one GA config and one initial primary page view per provider');
      }
      row.requests=current.requests;
    }catch(e){row.error=String(e);row.requests=current?.requests||[];}
    finally{if(script)await cdp('Page.removeScriptToEvaluateOnNewDocument',{identifier:script.identifier});}
    results.push(row);save();console.log(item.name,item.mobile?'mobile':'desktop',item.embed?'embed':item.persisted?'stored refusal':'interactive',row.error||'PASS '+row.checks.length);
  }
  if(!policyOnly){
  // An actual NOT_APPLICABLE scenario uses the same shared controller and the identical cached home HTML.
  const name='zh-home',source=fixture[name],url='https://www.shuijingwanwq.com/';
  await cdp('Page.navigate',{url:'about:blank'});await cdp('Network.clearBrowserCookies');await cdp('Storage.clearDataForOrigin',{origin:new URL(url).origin,storageTypes:'all'});
  const pre=await cdp('Page.addScriptToEvaluateOnNewDocument',{source:mock+`;window.__p8.emit(3,{},'regional-default',{gdprApplies:false,eventStatus:'tcloaded'});`});
  const regional={name,mobile:false,regional:true,url,phase:'initial',requests:[],snapshots:{},checks:[]};current={...regional,html:fs.readFileSync(path.join(outDir,name+'.html'))};
  try{await cdp('Page.navigate',{url});await sleep(600);regional.snapshots.beforeReady=await snapshot();check(regional.snapshots.beforeReady.gaLoaded===0,'regional default before CMP readiness');current.phase='regional-ready';await evaluate('window.__p8.ready()');await sleep(1500);regional.snapshots.ready=await snapshot();check(regional.snapshots.ready.gaLoaded===1&&regional.snapshots.ready.baiduLoaded===0&&regional.snapshots.ready.commands.some(c=>c[0]==='consent'&&c[1]==='default'&&c[2]==='granted')&&!regional.snapshots.ready.commands.some(c=>c[0]==='consent'&&c[1]==='update'),'non-applicable regional policy failed');regional.checks.push('regional GA-only default without fabricated user update');}catch(e){regional.error=String(e)}
  regional.requests=current.requests;results.push(regional);save();await cdp('Page.removeScriptToEvaluateOnNewDocument',{identifier:pre.identifier});console.log('regional',regional.error||'PASS');
  }
  if(results.some(r=>r.error))process.exitCode=1;
} finally {if(ws)ws.close();chrome.kill();}
