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
const localRoot = path.resolve(outDir, '../fixture');
const fixture = JSON.parse(fs.readFileSync(path.join(outDir, 'fixture-web.json')));
const controller = fs.readFileSync(fileURLToPath(new URL('../site-privacy/analytics-consent.html', import.meta.url)), 'utf8').trim();
for (const [name, page] of Object.entries(fixture)) {
  const html = fs.readFileSync(path.join(outDir, name + '.html'), 'utf8');
  assert.equal(page.status, 200);
  assert.equal(page.same_html, true);
  if (name.endsWith('-home') || name.endsWith('-post')) {
    assert.ok(html.includes(controller), name + ' has a stale controller');
  } else {
    assert.ok(!html.includes('swqPrivacyControllerInitialized'), name + ' includes the controller');
  }
}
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
let port;
const profile = path.join(outDir, 'p8-chrome-profile-' + process.pid);
const chrome = spawn('/usr/bin/google-chrome', ['--headless', '--disable-gpu', '--disable-dev-shm-usage', '--no-first-run', '--no-default-browser-check', '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-quic', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost', '--proxy-server=http://127.0.0.1:9', '--proxy-bypass-list=<-loopback>', '--user-data-dir=' + profile, '--remote-debugging-port=0', 'about:blank'], {stdio: 'ignore'});
const sleep = ms => new Promise(r => setTimeout(r, ms));
async function finishPreviousDocument() {
  // A prior document may emit user_engagement as it unloads. Keep Fetch
  // interception active until the blank document has committed and settled.
  current = null;
  await cdp('Page.navigate', {url:'about:blank'});
  const blank = 'location.href==="about:blank" && document.readyState==="complete"';
  for(let i=0;i<50&&!await evaluate(blank);i++)await sleep(50);
  check(await evaluate(blank), 'previous document has not unloaded');
  await sleep(500);
}
const results = [];
let ws;
let current;
let serial = 0;
const pending = new Map();
const navigationIds = new Map();
const intercepted = new Map();
function save() { fs.writeFileSync(path.join(outDir, longWithdrawal ? 'browser-withdrawal-extended.json' : 'browser-integration.json'), JSON.stringify(results, null, 2)); }
function cdp(method, params = {}, sessionId) {
  return new Promise((resolve, reject) => {
    const id = ++serial;
    pending.set(id, {resolve, reject});
    ws.send(JSON.stringify({id, method, params, sessionId}));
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
    refusal:localStorage.getItem('swq.baiduAnalyticsRefused'),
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
const primaryView = r => r.kind==='ga-collect' && r.event==='page_view' &&
  (r.host==='analytics.google.com' || /^(?:[a-z0-9-]+\.)?google-analytics\.com$/.test(r.host));
function verifyNavigationViews(row, expected) {
  const docs = row.requests.filter(r=>r.disposition==='replayed-fixture');
  check(docs.length===expected,'unexpected document count');
  const views = row.requests.filter(primaryView);
  check(views.length===expected,'wrong total GA4 primary page_view count: '+views.length);
  row.views = docs.map(doc=>{
    const found = views.filter(r=>r.loaderId===doc.loaderId && r.secondary===doc.secondary);
    check(!!doc.loaderId && found.length===1,'expected exactly one GA4 primary page_view per document');
    return {loaderId:doc.loaderId,host:found[0].host,phase:found[0].phase};
  });
  row.checks.push('exactly one primary GA4 page_view per document, excluding auxiliary hosts');
}

async function activateFooter(item) {
  const selector = 'footer .swq-privacy-choices a';
  const pos = await evaluate(`(()=>{
    const link=document.querySelector('${selector}');
    link.scrollIntoView({block:'center',behavior:'instant'});
    link.focus({preventScroll:true});
    const r=link.getBoundingClientRect();
    return {x:r.x+r.width/2,y:r.y+r.height/2};
  })()`);
  await sleep(100);
  const method=item.mobile?'touch':item.name.endsWith('-post')?'keyboard':'mouse';
  if(method==='keyboard'){
    const key={key:'Enter',code:'Enter',windowsVirtualKeyCode:13,nativeVirtualKeyCode:13};
    await cdp('Input.dispatchKeyEvent',{...key,type:'keyDown'});
    await cdp('Input.dispatchKeyEvent',{...key,type:'keyUp'});
  } else if(method==='touch'){
    await cdp('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[pos]});
    await cdp('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]});
  } else {
    await cdp('Input.dispatchMouseEvent',{...pos,type:'mousePressed',button:'left',clickCount:1});
    await cdp('Input.dispatchMouseEvent',{...pos,type:'mouseReleased',button:'left',clickCount:1});
  }
  await sleep(180);
  return method;
}

const mock = `(()=>{
  const state={listeners:[],status:0,tc:null,revocations:0,cookieOps:[],trackingCommands:[],providerControl:0,phase:'initial'};
  window.__p8=state;
  const desc=Object.getOwnPropertyDescriptor(Document.prototype,'cookie');
  if(desc?.get&&desc?.set)Object.defineProperty(Document.prototype,'cookie',{configurable:true,get(){const s=Error().stack||'';if(/googletagmanager|hm\\.baidu|hmcdn\\.baidu/.test(s))state.cookieOps.push([state.phase,'read',s.includes('googletagmanager')?'ga':'baidu']);return desc.get.call(this)},set(v){const s=Error().stack||'';if(/googletagmanager|hm\\.baidu|hmcdn\\.baidu/.test(s))state.cookieOps.push([state.phase,'write',s.includes('googletagmanager')?'ga':'baidu']);return desc.set.call(this,v)}});
  const values={CONSENT_MODE_PURPOSE_STATUS_UNKNOWN:0,CONSENT_MODE_PURPOSE_STATUS_GRANTED:1,CONSENT_MODE_PURPOSE_STATUS_DENIED:2,CONSENT_MODE_PURPOSE_STATUS_NOT_APPLICABLE:3,CONSENT_MODE_PURPOSE_STATUS_NOT_CONFIGURED:4};
  window.googlefc={callbackQueue:[],ConsentModePurposeStatusEnum:values,getGoogleConsentModeValues:()=>({analyticsStoragePurposeConsentStatus:state.status}),showRevocationMessage:()=>{state.revocations++}};
  window.__tcfapi=(command,version,callback)=>{if(command==='addEventListener'){state.listeners.push(callback);if(state.tc)callback(state.tc,true)}else if(command==='ping')callback({gdprApplies:state.tc?.gdprApplies,cmpLoaded:!!state.tc,cmpStatus:'loaded',apiVersion:'2.2'},true);else if(command==='getTCData')callback(state.tc,!!state.tc)};
  state.ready=()=>{for(const entry of window.googlefc.callbackQueue)for(const cb of Object.values(entry))if(typeof cb==='function')cb()};
  state.emit=(status,own,phase,opts={})=>{state.phase=phase;state.status=status;state.tc={cmpStatus:opts.cmpStatus||'loaded',gdprApplies:opts.gdprApplies??status!==3,eventStatus:opts.eventStatus||'useractioncomplete',tcString:opts.tcString??(status===3?'':'mock.'+btoa(String.fromCharCode(96+(own[1]?16:0),own[8]?32:0,0,0,0,0,0,0)).replace(/=+$/,'')),publisher:{consents:own},purpose:{consents:{1:!!own[1],8:!!own[8]}},vendor:{consents:{755:status===1}}};if(opts.update&&window.gtag){window.gtag('consent','update',{analytics_storage:status===1?'granted':'denied'})}for(const cb of state.listeners)cb(state.tc,opts.success!==false)};
})();`;
try {
  let tab;
  for (let attempt=0; attempt<80; attempt++) {
    try { port=Number(fs.readFileSync(path.join(profile,'DevToolsActivePort'),'utf8').split('\n')[0]); tab = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find(t=>t.type==='page'); if(tab)break; } catch {}
    await sleep(200);
  }
  check(tab, 'Chrome did not start');
  ws = new WebSocket(tab.webSocketDebuggerUrl);
  await new Promise((r,j)=>{ws.onopen=r;ws.onerror=j;});
  ws.onmessage = ({data}) => {
    const msg = JSON.parse(data);
    if (msg.id) { const p=pending.get(msg.id);if(p){pending.delete(msg.id);msg.error?p.reject(Error(JSON.stringify(msg.error))):p.resolve(msg.result)}return; }
    if(msg.method==='Network.requestWillBeSent'){
      const id=(msg.sessionId||'')+':'+msg.params.requestId;
      navigationIds.set(id,msg.params.loaderId);
      if(intercepted.has(id))intercepted.get(id).loaderId=msg.params.loaderId;
    }
    if (msg.method !== 'Fetch.requestPaused') return;
    const {requestId,request,resourceType} = msg.params;
    const u=new URL(request.url);
    const kind=classify(u);
    const id=(msg.sessionId||'')+':'+msg.params.networkId;
    const record={loaderId:navigationIds.get(id),duration:u.searchParams.get('ep'),phase:current?.phase||'none',host:u.hostname,path:u.pathname,type:resourceType,kind,method:request.method,event:u.searchParams.get('en')||u.searchParams.get('et')||null,disposition:'blocked'};
    let body,ctype;
    if(current&&resourceType==='Document'&&request.url===current.url){body=current.html;ctype='text/html; charset=utf-8';record.disposition='replayed-fixture';}
    else if(current&&assets.has(request.url)){const a=assets.get(request.url);body=a.body;ctype='application/javascript';record.disposition='replayed-'+a.name;}
    else if((u.hostname.endsWith('.swq-p0.test')||u.hostname.endsWith('.shuijingwanwq.com'))&&/^\/(wp-content|wp-includes)\//.test(u.pathname)){
      const types={'.js':'application/javascript','.css':'text/css','.svg':'image/svg+xml','.png':'image/png','.jpg':'image/jpeg','.woff2':'font/woff2'};
      const file=path.resolve(localRoot,'.'+decodeURIComponent(u.pathname));
      ctype=types[path.extname(file)];
      if(ctype&&file.startsWith(localRoot+path.sep)&&fs.existsSync(file)&&fs.statSync(file).isFile()){
        body=fs.readFileSync(file);record.disposition='replayed-local-static';
      }
    }
    if(current){
      record.secondary=!!msg.sessionId;
      if(msg.params.networkId)intercepted.set(id,record);
      current.requests.push(record);
    }
    if(body)cdp('Fetch.fulfillRequest',{requestId,responseCode:200,responseHeaders:[{name:'Content-Type',value:ctype},{name:'Access-Control-Allow-Origin',value:'*'},{name:'Cache-Control',value:'no-store'}],body:body.toString('base64')},msg.sessionId).catch(()=>{});
    else cdp('Fetch.failRequest',{requestId,errorReason:'BlockedByClient'},msg.sessionId).catch(()=>{});
  };
  await cdp('Page.enable');await cdp('Runtime.enable');await cdp('Network.enable');await cdp('Network.setCacheDisabled',{cacheDisabled:true});await cdp('Network.setBypassServiceWorker',{bypass:true});await cdp('Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]});
  const cases=[];
  for(const lang of ['zh','en','ja'])for(const kind of ['home','post','policy'])for(const mobile of [false,true])cases.push({name:lang+'-'+kind,mobile});
  for(const lang of ['zh','en','ja','de'])cases.push({name:lang+'-embed',mobile:lang==='ja',embed:true});
  cases.push({name:'de-post',mobile:true});
  cases.push({name:'en-home',mobile:false,googleDenied:true});
  // The same cached policy document must be excluded for every saved choice.
  for(const lang of ['zh','en','ja']) {
    cases.push({name:lang+'-home',mobile:false,persisted:true});
    for(const saved of ['grant','denial','withdrawn'])cases.push({name:lang+'-policy',mobile:saved==='withdrawn',saved});
  }
  cases.push({name:'de-policy',mobile:false},{name:'de-policy',mobile:true,saved:'grant'});
  const hostMap={zh:'www.shuijingwanwq.com',en:'en.shuijingwanwq.com',ja:'ja.shuijingwanwq.com',de:'de.swq-p0.test'};
  if (process.argv.includes('--quick')) cases.splice(0,cases.length,{name:'zh-home',mobile:false,long:true},{name:'en-policy',mobile:true},{name:'ja-home',mobile:true,persisted:true},{name:'en-post',mobile:false});
  if (process.argv.includes('--priority9')) {
    cases.splice(0,cases.length);
    for (const lang of ['zh','en','ja']) {
      cases.push({name:lang+'-home',mobile:lang==='ja',fallback:true},{name:lang+'-post',mobile:false},
        {name:lang+'-policy',mobile:lang==='en'},{name:lang+'-embed',mobile:false,embed:true});
    }
    cases.push({name:'de-policy',mobile:true},{name:'de-post',mobile:false},{name:'de-embed',mobile:false,embed:true});
  }
  if (process.argv.includes('--tabs-only')) cases.length=0;
  if (longWithdrawal) { cases.splice(0,cases.length,{name:'zh-home',mobile:false,long:true},{name:'en-post',mobile:true,long:true}); }
  if (policyOnly) { for(let i=cases.length-1;i>=0;i--)if(!cases[i].name.endsWith('-policy'))cases.splice(i,1); }
  for(const item of cases){
    let script;
    const source=fixture[item.name];
    const uri=new URL(source.url);
    // True provider static code sees the corresponding HTTPS origin; the document is solely local fixture HTML.
    const url=item.name.endsWith('-policy') ? source.url : 'https://'+hostMap[item.name.slice(0,2)]+uri.pathname;
    const row={...item,url,phase:'initial',requests:[],snapshots:{},checks:[]};
    current=null;
    try{
      check(source.status===200,'fixture HTTP failed');
      await finishPreviousDocument();
      await cdp('Network.clearBrowserCookies');await cdp('Storage.clearDataForOrigin',{origin:new URL(url).origin,storageTypes:'all'});
      await cdp('Emulation.setDeviceMetricsOverride',{width:item.mobile?390:1440,height:item.mobile?844:900,deviceScaleFactor:1,mobile:item.mobile});
      await cdp('Emulation.setTouchEmulationEnabled',{enabled:item.mobile});
      const initial = item.saved
        ? `;window.__p8.emit(${item.saved==='grant'?1:2},${item.saved==='grant'?'{1:true,8:true}':'{}'},'stored-${item.saved}',{eventStatus:'tcloaded'});document.cookie='p8_saved_choice=${item.saved}; Path=/';`
        : item.persisted ? `;localStorage.setItem('swq.baiduAnalyticsRefused','1');window.__p8.emit(2,{1:false,8:false},'stored-denial',{eventStatus:'tcloaded'});` : '';
      // A simulated Google CMP update arrives immediately after the regional default.
      const googleChoice=item.googleDenied ? `;window.dataLayer=[];window.__p8.originalLayer=window.dataLayer;
        const push=window.dataLayer.push;
        window.dataLayer.push=function(cmd){
          const result=push.call(this,cmd);
          if(cmd[0]==='consent'&&cmd[1]==='default'){
            this.push=push;
            window.gtag('consent','update',{analytics_storage:'denied',ad_storage:'denied',ad_user_data:'denied',ad_personalization:'denied'});
          }
          return result;
        };` : '';
      script=await cdp('Page.addScriptToEvaluateOnNewDocument',{source:mock+initial+googleChoice});
      current={...row,html:fs.readFileSync(path.join(outDir,item.name+'.html'))};
      await cdp('Page.navigate',{url});
      // Provider scripts can finish after DOMContentLoaded on a busy runner.
      for(let i=0;i<120&&!await evaluate('document.readyState==="complete"');i++)await sleep(100);
      check(await evaluate('document.readyState==="complete"'),'document did not finish loading');
      await sleep(250);
      if(!item.embed&&!item.name.endsWith('-policy')&&!item.persisted){
        for(let i=0;i<120&&!current.requests.some(r=>r.kind==='baidu-collect');i++)await sleep(100);
      }
      if(item.googleDenied)await sleep(850);
      if(item.persisted)await evaluate(`(()=>{window.gtag?.('consent','update',{analytics_storage:'denied'});window.__p8.ready()})()`);
      row.snapshots.initial=await snapshot();
      const initialState=row.snapshots.initial;
      if(item.embed||item.name.endsWith('-policy')){
        check(initialState.gaLoaded===0&&initialState.baiduLoaded===0&&initialState.collect.length===0&&initialState.cookies.length===0,'excluded page tracking');
        row.checks.push('no tag, cookie or collect');
      }
      if(item.embed){check(!initialState.initialized&&initialState.adLoaders===0,'embed must be tracking and ad free');row.checks.push('embed without controller or ads');}
      else if(item.name.endsWith('-policy')){
        check(!initialState.initialized&&initialState.adLoaders===0&&initialState.consentScripts===0&&initialState.tcfListeners===0,'policy contains a consent-dependent script');
        check(initialState.privacyButton.length===0&&initialState.navigation&&initialState.canonical&&initialState.hreflang.length===4,'policy navigation, SEO or inactive choice button');
        check(initialState.policyGuidance===new URL('/',url).href,'policy guidance must link to its own language home');
        if(!item.name.startsWith('de-'))check(initialState.footerChoices===1,'policy footer guidance entry missing');
        if(item.saved)check(initialState.consentMarker==='p8_saved_choice='+item.saved,'saved choice fixture missing');
        if(!item.name.startsWith("de-")){
          // The real TMS script installs the click listener asynchronously.
          const ready = 'document.querySelector(".tepll-pll-language-switcher.is-dropdown")?.dataset.tepllLanguageSwitcherDropdownInit==="1"';
          for(let i=0;i<60&&!await evaluate(ready);i++)await sleep(100);
          check(await evaluate(ready),'language dropdown script not initialized');
          const links=await evaluate(`(()=>{const toggle=document.querySelector('.tepll-pll-language-switcher-toggle');toggle.click();return {expanded:toggle.getAttribute('aria-expanded'),urls:[...document.querySelectorAll('.tepll-pll-language-switcher-dropdown a')].map(a=>a.href).sort(),footer:document.querySelector('footer .swq-privacy-choices a')?.href||null}})()`);
          const expected=Object.entries(fixture).filter(([k])=>k.endsWith('-policy')&&k!==item.name).map(([,v])=>v.url).sort();
          check(links.expanded==='true'&&JSON.stringify(links.urls)===JSON.stringify(expected),'actual language dropdown or translation URLs failed');
          if(!item.name.startsWith('de-'))check(links.footer===source.url+'#privacy-choices','policy footer link does not reach local guidance');
          check(await evaluate(`document.querySelector('main a[href="https://go-dev.shuijingwanwq.com/translation/#privacy"]')!==null`),'missing Go policy link');
          row.checks.push('actual local language switcher opens with corresponding policy URLs');
        }
        await evaluate('window.__p8.ready()');await sleep(350);
        row.snapshots.excluded=await snapshot();
        check(row.snapshots.excluded.consentScripts===0&&row.snapshots.excluded.cookieOperations.length===0&&row.snapshots.excluded.cookies.length===0,'policy loaded statistics or touched their cookies');
        check(row.snapshots.excluded.consentState===initialState.consentState&&row.snapshots.excluded.consentMarker===initialState.consentMarker,'policy changed saved consent');
        check(!current.requests.some(r=>/googlesyndication|doubleclick|googletagmanager|google-analytics|analytics\.google\.com|fundingchoices|hm\.baidu\.com|hmcdn\.baidu\.com/i.test(r.host)),'policy issued a tracking, ad or CMP request');
        row.checks.push('server output excludes all tracking, ad and CMP scripts','normal navigation, canonical, four hreflang links and actionable home guidance','no related network or statistic cookies; saved choice preserved');
      }
      else {
        check(initialState.initialized&&initialState.adLoaders===1&&initialState.gaLoaded===1,'missing shared controller, GA4 or AdSense');
        check(initialState.commands[0]?.[0]==='consent'&&initialState.commands[0]?.[1]==='default'&&initialState.commands[0]?.[2]==='denied','regional default missing');
        check(initialState.commands.filter(c=>c[0]==='config').length===1,'unexpected GA config count');
        if(item.googleDenied){
          check(await evaluate('window.dataLayer===window.__p8.originalLayer'),'existing dataLayer replaced');
          check(!initialState.cookies.some(n=>n.startsWith('_ga')),'GA cookie after simulated analytics denial');
          check(initialState.collect.some(r=>r.kind==='ga-collect'),'no restricted Google measurement attempt observed');
          row.checks.push('simulated Google denial preserves dataLayer and permits cookieless signals');
        }
        check(initialState.baiduLoaded===(item.persisted?0:1),'unexpected initial Baidu loader');
        check(item.persisted||initialState.collect.some(r=>r.kind==='baidu-collect'),'initial Baidu send attempt missing');
        check(!item.persisted||!initialState.collect.some(r=>r.kind==='baidu-collect'),'saved refusal did not block Baidu');
        check(initialState.navigation&&initialState.canonical&&initialState.hreflang.length===4,'ordinary page navigation or SEO missing');
        if(!item.name.startsWith('de-'))check(initialState.footerChoices===1,'missing footer');
        row.checks.push('single GA config, AdSense opportunity, default-on or saved refusal, navigation');
        await evaluate('window.__p8.ready()');
        const phase=async(name,status,own,opts={})=>{
          current.phase=name;
          await evaluate(`window.__p8.emit(${status},${JSON.stringify(own)},${JSON.stringify(name)},${JSON.stringify(opts)})`);
          await sleep(120);
          row.snapshots[name]=await snapshot();
        };
        await phase('not-applicable',3,{}, {eventStatus:'tcloaded'});
        check(row.snapshots['not-applicable'].refusal===(item.persisted?'1':null),'non-applicable changed refusal');
        for(let i=0;i<80&&!current.requests.some(primaryView);i++)await sleep(100);
        if(item.long)await evaluate(`(()=>{const h=window._hmt;const push=h.push;h.push=function(cmd){window.__p8.trackingCommands.push(cmd);return push.apply(this,arguments)}})()`);
        await phase('denied',2,{1:false,8:true},{update:true,eventStatus:item.persisted?'useractioncomplete':'tcloaded'});
        check(row.snapshots.denied.refusal==='1','missing refusal');
        await phase('stale-grant',1,{1:true,8:true},{eventStatus:'tcloaded'});
        check(row.snapshots['stale-grant'].refusal==='1','snapshot lifted refusal');
        await phase('automatic-prompt',1,{1:true,8:true},{eventStatus:'cmpuishown'});
        check(row.snapshots['automatic-prompt'].refusal==='1','automatic prompt lifted refusal');
        current.phase='paused';
        await evaluate(`history.pushState({},'', '#paused')`);
        await sleep(item.long?3200:300);
        row.snapshots.paused=await snapshot();
        check(!row.snapshots.paused.collect.some(r=>r.kind==='baidu-collect'&&r.phase==='paused'),'Baidu sent after refusal');
        if(!item.name.startsWith('de-')){
          const synthetic=await evaluate(`(()=>{
            const link=document.querySelector('footer .swq-privacy-choices a');
            const seen=[];
            const observe=e=>{seen.push([e.isTrusted,e.defaultPrevented]);e.preventDefault()};
            document.addEventListener('click',observe);
            link.click();
            link.dispatchEvent(new MouseEvent('click',{bubbles:true,cancelable:true,button:0}));
            document.removeEventListener('click',observe);
            return {seen,revocations:window.__p8.revocations,refusal:localStorage.getItem('swq.baiduAnalyticsRefused')};
          })()`);
          check(JSON.stringify(synthetic.seen)==='[[false,false],[false,false]]'&&synthetic.revocations===0&&synthetic.refusal==='1','synthetic activation changed refusal or intercepted navigation');
          if(item.fallback) {
            for(const failure of ['missing','throws']) {
              await evaluate(`(()=>{
                const api=window.googlefc;
                window.__p8.saved=api.showRevocationMessage;
                if('${failure}'==='missing')delete api.showRevocationMessage;
                else api.showRevocationMessage=()=>{throw Error('mock failure')};
                document.addEventListener('click',event=>{
                  window.__p8.fallback=[event.isTrusted,event.defaultPrevented,event.target.closest('a')?.href];
                  event.preventDefault();
                },{once:true});
              })()`);
              await activateFooter(item);
              const result=await evaluate(`(()=>{
                window.googlefc.showRevocationMessage=window.__p8.saved;
                return [window.__p8.fallback,localStorage.getItem('swq.baiduAnalyticsRefused')];
              })()`);
              check(result[0]?.[0]===true&&result[0][1]===false&&result[0][2]===fixture[item.name.slice(0,2)+'-policy'].url+'#privacy-choices'&&result[1]==='1',failure+' lost refusal or localized fallback');
              row.checks.push(failure+' retains refusal and localized policy navigation');
            }
          }
          row.activation=await activateFooter(item);
          row.checks.push('both synthetic events retain refusal and native fallback, trusted '+row.activation+' clears it');
          row.snapshots.cleared=await snapshot();
          check(row.snapshots.cleared.privacyClicks===1&&row.snapshots.cleared.refusal==='0','footer failed to reset');
        }
        await phase('regrant',2,{1:true,8:true},{update:true});
        for(let i=0;i<80&&!current.requests.some(r=>r.kind==='baidu-collect'&&r.event==='0');i++)await sleep(100);
        await sleep(450);
        const end=await snapshot();
        row.snapshots.recovered=end;
        check(end.gaLoaded===1&&end.baiduLoaded===1&&end.refusal==='0','provider reinitialization or grant failed');
        check(end.collect.filter(r=>r.kind==='baidu-collect'&&r.event==='0').length===1,'duplicate or missing Baidu PV');
        check(end.collect.some(r=>r.kind==='ga-collect'),'GA send attempt missing');

        row.checks.push('late refusal stops Baidu, footer clears, no replay, independent GA signals');
        if(item.long) {
          check(JSON.stringify(end.trackingCommands.slice(-2))===JSON.stringify([['_trackPageDuration'],['_setAutoTracking',true]]),'duration must end before resuming tracking');
          current.phase='resumed-navigation';
          await evaluate(`history.pushState({},'', '#resumed')`);
          await sleep(700);
          row.snapshots.resumed=await snapshot();
          const durations=current.requests.filter(r=>r.phase==='resumed-navigation'&&r.kind==='baidu-collect'&&r.event==='3');
          check(durations.length>0&&durations.every(r=>r.duration&&r.duration.split(',').every(v=>/^\d+$/.test(v)&&Number(v)<3000)),'paused time carried into resumed duration');
          row.firstResumedDuration=durations[0].duration;
          row.checks.push('first resumed SPA duration excludes the 3200ms pause');
          check(row.snapshots.resumed.collect.some(r=>r.kind==='baidu-collect'&&r.phase==='resumed-navigation'),'no resumed Baidu activity');
        }
      }
      row.requests=current.requests;
      if(item.name.endsWith('-home')||item.name.endsWith('-post'))verifyNavigationViews(row,1);
    }catch(e){row.error=String(e);row.requests=current?.requests||[];}
    finally{if(script)await cdp('Page.removeScriptToEvaluateOnNewDocument',{identifier:script.identifier});}
    results.push(row);save();console.log(item.name,item.mobile?'mobile':'desktop',item.embed?'embed':item.persisted?'stored refusal':'interactive',row.error||'PASS '+row.checks.length);
  }
  if(!policyOnly){
  // Two real same-origin Chrome tabs, with every request intercepted in both sessions.
  const url='https://www.shuijingwanwq.com/';
  const row={name:'two-tabs',url,phase:'initial',requests:[],snapshots:{},checks:[]};
  await finishPreviousDocument();
  current={...row,html:fs.readFileSync(path.join(outDir,'zh-home.html'))};
  await cdp('Storage.clearDataForOrigin',{origin:new URL(url).origin,storageTypes:'all'});
  const primary=await cdp('Page.addScriptToEvaluateOnNewDocument',{source:mock});
  const {targetId}=await cdp('Target.createTarget',{url:'about:blank'});
  const {sessionId}=await cdp('Target.attachToTarget',{targetId,flatten:true});
  const second=(method,params={})=>cdp(method,params,sessionId);
  const read=async expression=>(await second('Runtime.evaluate',{expression,returnByValue:true})).result.value;
  try {
    await second('Page.enable');await second('Network.enable');
    await second('Network.setCacheDisabled',{cacheDisabled:true});
    await second('Fetch.enable',{patterns:[{urlPattern:'*',requestStage:'Request'}]});
    await second('Page.addScriptToEvaluateOnNewDocument',{source:mock});
    await cdp('Page.bringToFront');
    await cdp('Page.navigate',{url});
    for(let i=0;i<30&&!current.requests.some(primaryView);i++)await sleep(100);
    await second('Page.bringToFront');
    await second('Page.navigate',{url});
    await sleep(800);
    await read("window.__p8.ready();window.__p8.emit(3,{},'regional',{gdprApplies:false,eventStatus:'tcloaded'})");
    for(let i=0;i<60&&!current.requests.some(r=>r.secondary&&primaryView(r));i++)await sleep(100);
    check(current.requests.some(r=>r.secondary&&primaryView(r)),'secondary initial navigation missing GA4 primary view');
    await sleep(350);
    await evaluate('window.__p8.ready()');
    await evaluate("window.__p8.emit(2,{1:true,8:false},'refusal')");
    await sleep(200);
    check(await read("localStorage.getItem('swq.baiduAnalyticsRefused')")==='1','second tab missed refusal');
    await read('localStorage.clear()');await sleep(250);
    check(await evaluate("localStorage.getItem('swq.baiduAnalyticsRefused')")==='1','live refusal lost after storage clear');
    current.phase='reload';await second('Page.reload',{ignoreCache:true});
    await sleep(800);
    await read("window.__p8.ready();window.__p8.emit(3,{},'regional',{gdprApplies:false,eventStatus:'tcloaded'})");
    for(let i=0;i<60&&!current.requests.some(r=>r.phase==='reload'&&primaryView(r)&&r.loaderId);i++)await sleep(100);
    await sleep(350);
    check(await read("!document.querySelector('script[src*=\"hm.baidu.com\"]')"),'reload loaded Baidu');
    await read("window.__p8.emit(1,{1:true,8:true},'regrant')");await sleep(400);
    await evaluate("window.__p8.emit(2,{1:false,8:false},'stale',{eventStatus:'tcloaded'})");
    check(await evaluate("localStorage.getItem('swq.baiduAnalyticsRefused')")==='0','late snapshot overwrote newer action');
    check(await read("document.querySelectorAll('script[src*=\"hm.baidu.com\"]').length")===1,'regrant did not start exactly once');
    row.requests=current.requests;
    verifyNavigationViews(row,3);
    row.checks.push('cross-tab rejection, clear, reload, newer decision and late snapshot');
  } catch(e){row.error=String(e)}
  finally {await cdp('Target.closeTarget',{targetId});await cdp('Page.removeScriptToEvaluateOnNewDocument',{identifier:primary.identifier});}
  row.requests=current.requests;results.push(row);save();console.log(row.name,row.error||'PASS');
  }
  if(results.some(r=>r.error))process.exitCode=1;
} finally {if(ws)ws.close();chrome.kill();}
