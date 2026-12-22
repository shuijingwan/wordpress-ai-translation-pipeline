/** Local-only Code Block Pro renderer using the installed editor's save function
 * and bundled Shiki engine. Browser traffic is limited to the disposable site. */
import fs from 'node:fs';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { setTimeout as sleep } from 'node:timers/promises';
import assert from 'node:assert/strict';

const work = path.resolve(process.argv[2] || '');
const stylePath = path.resolve(process.argv[3] || '');
const validateEditor = process.argv[4] === 'validate-editor';
const workspace = path.resolve('tmp');
if (!work.startsWith(workspace + '/') || !stylePath.startsWith(workspace + '/')) throw new Error('Use private local audit files.');
const origin = 'http://zh.swq-p0.test:8765';
const requestFile = validateEditor ? 'editor-validation-requests.jsonl' : 'code-render-requests.jsonl';
const requests = fs.readFileSync(path.join(work, requestFile), 'utf8').trim().split('\n').filter(Boolean).map(JSON.parse);
const style = JSON.parse(fs.readFileSync(stylePath, 'utf8'));
const profile = fs.mkdtempSync(path.join(work, 'chrome-profile-'));
const chrome = spawn('/usr/bin/google-chrome', ['--headless', '--disable-gpu', '--disable-dev-shm-usage', '--no-first-run', '--no-default-browser-check', '--disable-background-networking', '--disable-component-update', '--disable-sync', '--disable-quic', '--host-resolver-rules=MAP zh.swq-p0.test 127.0.0.1, MAP * ~NOTFOUND, EXCLUDE localhost', '--no-proxy-server', '--user-data-dir=' + profile, '--remote-debugging-port=0', 'about:blank'], {stdio: 'ignore'});
let ws;
let serial = 0;
const pending = new Map();
function cdp(method, params = {}) {
  return new Promise((resolve, reject) => {
    const id = ++serial;
    pending.set(id, {resolve, reject});
    ws.send(JSON.stringify({id, method, params}));
    setTimeout(() => { if (pending.delete(id)) reject(new Error(`CDP timeout: ${method}`)); }, 60000).unref();
  });
}
async function waitFor(fn, label, timeout = 30000) {
  const deadline = Date.now() + timeout;
  for (;;) {
    try { const result = await fn(); if (result) return result; } catch {}
    if (Date.now() > deadline) throw new Error('Timeout: ' + label);
    await sleep(250);
  }
}
async function evaluate(expression) {
  const result = await cdp('Runtime.evaluate', {expression, returnByValue: true, awaitPromise: true});
  if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
  return result.result.value;
}
try {
  const portFile = path.join(profile, 'DevToolsActivePort');
  await waitFor(() => fs.existsSync(portFile), 'Chrome startup');
  const port = Number(fs.readFileSync(portFile, 'utf8').split('\n')[0]);
  const target = (await (await fetch(`http://127.0.0.1:${port}/json/list`)).json()).find(x => x.type === 'page');
  ws = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => { ws.addEventListener('open', resolve, {once:true}); ws.addEventListener('error', reject, {once:true}); });
  ws.addEventListener('message', ({data}) => {
    const message = JSON.parse(data);
    if (message.id && pending.has(message.id)) {
      const {resolve,reject} = pending.get(message.id); pending.delete(message.id);
      message.error ? reject(new Error(message.error.message)) : resolve(message.result);
    } else if (message.method === 'Fetch.requestPaused') {
      const {requestId,request} = message.params;
      const local = request.url.startsWith(origin + '/') || request.url.startsWith('data:') || request.url.startsWith('blob:' + origin);
      cdp(local ? 'Fetch.continueRequest' : 'Fetch.failRequest', local ? {requestId} : {requestId,errorReason:'BlockedByClient'}).catch(() => {});
    }
  });
  await cdp('Page.enable'); await cdp('Runtime.enable');
  await cdp('Fetch.enable', {patterns:[{urlPattern:'*',requestStage:'Request'}]});
  await cdp('Page.navigate', {url: origin + '/wp-login.php'});
  await waitFor(() => evaluate('!!document.querySelector("#user_login")'), 'local login');
  // Credentials belong exclusively to the disposable fixture installer.
  await evaluate(`document.querySelector('#user_login').value='fixture-admin';document.querySelector('#user_pass').value='local-fixture-only';document.querySelector('#loginform').submit();true`);
  await waitFor(() => evaluate('location.href.includes("/wp-admin/")'), 'local administrator');
  await cdp('Page.navigate', {url: origin + '/wp-admin/post-new.php?post_type=post&lang=zh'});
  await waitFor(() => evaluate(`!!window.wp?.blocks?.getBlockType('kevinbatdorf/code-block-pro') && !!window.wp?.escapeHtml?.escapeHTML`), 'actual registered Code Block Pro editor', 60000);
  await waitFor(() => evaluate(`!!window.wp?.blocks?.getBlockType('core/paragraph') && wp.blocks.parse('<!-- wp:paragraph --><p>本地 <code>https://example.com/</code></p><!-- /wp:paragraph -->')[0]?.isValid === true`), 'fully registered core paragraph editor', 60000);
  assert.equal(await evaluate('location.origin'), origin);
  if (validateEditor) {
    const output = path.join(work, 'editor-validation-results.jsonl');
    fs.writeFileSync(output, '', {mode:0o600});
    // Every changed block is parsed by the installed browser editor. Compare
    // DOM text for inline-code changes and require all candidate blocks valid.
    for (let start = 0; start < requests.length; start += 25) {
      const batch = requests.slice(start, start + 25);
      const results = await evaluate(`(()=>{
        const flatten = blocks => blocks.flatMap(block=>[block,...flatten(block.innerBlocks||[])]);
        const text = html => {const doc = document.createElement('div');doc.innerHTML=html;return doc.textContent;};
        return ${JSON.stringify(batch)}.map(item=>{
          const original=flatten(wp.blocks.parse(item.before)),candidate=flatten(wp.blocks.parse(item.after));
          const originalValid=original.length>0&&original.every(block=>block.isValid);
          const candidateValid=candidate.length>0&&candidate.every(block=>block.isValid);
          const visibleTextExact=item.code_conversion?null:text(item.before)===text(item.after);
          return {ID:item.ID,block_index:item.block_index,originalValid,candidateValid,visibleTextExact,passed:candidateValid&&(item.code_conversion||visibleTextExact)};
        });
      })()`);
      for (const result of results) fs.appendFileSync(output, JSON.stringify(result) + '\n');
      console.log('Editor checked', Math.min(start+25,requests.length),'/',requests.length);
    }
  } else {
  const initialized = await evaluate(`(async()=>{
    const assets = ${JSON.stringify(origin + '/wp-content/plugins/code-block-pro/build/shiki/')};
    const shiki = await import(assets + 'dist/index.browser.mjs');
    shiki.setCDN(assets);
    shiki.setWasm(await (await fetch(assets + 'dist/onig.wasm')).arrayBuffer());
    window.p6AuditHighlighters = new Map();
    window.p6AuditShiki = shiki;
    return true;
  })()`);
  assert.equal(initialized,true);
  const output = path.join(work, 'code-render-results.jsonl');
  fs.writeFileSync(output, '', {mode:0o600});
  for (const request of requests) {
    let result;
    try {
      result = await evaluate(`(async()=>{
        const request = ${JSON.stringify(request)};
        const style = ${JSON.stringify(style)};
        const language = request.language;
        let highlighter = window.p6AuditHighlighters.get(language);
        if (!highlighter) {
          highlighter = await window.p6AuditShiki.getHighlighter({langs:[language],theme:style.theme});
          window.p6AuditHighlighters.set(language,highlighter);
        }
        // Same encoding and shortcode escaping used by the installed editor's Edit.tsx.
        const codeHTML = highlighter.codeToHtml(request.code,{lang:language}).replaceAll(/\\[([^\\[\\]]+)\\]/g, match=>match.replace('[','&#91;').replace(']','&#93;'));
        const attributes = {...style,language,code:wp.escapeHtml.escapeHTML(request.code),codeHTML,bgColor:highlighter.getBackgroundColor(),textColor:highlighter.getForegroundColor(),highestLineNumber:request.code.split('\\n').length,useEscapeShortCodes:true};
        const block=wp.blocks.createBlock('kevinbatdorf/code-block-pro',attributes);
        const serialized=wp.blocks.serialize([block]);
        const parsed=wp.blocks.parse(serialized);
        const wrapper=document.createElement('div');wrapper.innerHTML=serialized;
        const pre=wrapper.querySelector('pre'),copy=wrapper.querySelector('textarea');
        const decoded=wp.htmlEntities.decodeEntities(parsed[0]?.attributes?.code||'');
        const valid=parsed.length===1&&parsed[0].isValid&&decoded===request.code&&copy?.value===request.code&&pre?.textContent===request.code;
        return {id:request.id,valid,serialized,attributeExact:decoded===request.code,copyExact:copy?.value===request.code,renderedExact:pre?.textContent===request.code,gutenbergValid:parsed[0]?.isValid===true};
      })()`);
    } catch (e) { result = {id:request.id,valid:false,error:'editor_renderer_failed'}; }
    fs.appendFileSync(output, JSON.stringify(result) + '\n');
    console.log(request.id, result.valid ? 'PASS' : 'REVIEW', result.gutenbergValid, result.attributeExact, result.copyExact, result.renderedExact);
  }
  console.log('Rendered', requests.length, 'candidate code blocks with actual editor serialization.');
  }
} finally {
  if (ws) ws.close();
  chrome.kill();
}
