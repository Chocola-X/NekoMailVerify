import assert from 'node:assert/strict';
import { once } from 'node:events';
import { mkdtempSync, readFileSync } from 'node:fs';
import { spawn } from 'node:child_process';

const { origin, cookies, address } = JSON.parse(readFileSync(0, 'utf8'));
const profile = mkdtempSync(new URL('./.runtime/restart-', import.meta.url).pathname);
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function start() {
    const browser = spawn('chromium', [
        '--headless', '--disable-gpu', '--disable-dev-shm-usage', '--no-proxy-server',
        '--disable-background-networking', '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1',
        '--remote-debugging-address=127.0.0.1', '--remote-debugging-port=0',
        '--user-data-dir=' + profile, 'about:blank',
    ], { stdio: 'ignore' });
    let location;
    for (let i = 0; i < 50; i++) {
        try {
            const [port] = readFileSync(profile + '/DevToolsActivePort', 'utf8').split('\n');
            const info = await fetch('http://127.0.0.1:' + port + '/json/list').then(res => res.json());
            location = info.find(item => item.type === 'page').webSocketDebuggerUrl;
            break;
        } catch {
            await sleep(100);
        }
    }
    assert.ok(location);
    const ws = new WebSocket(location);
    await once(ws, 'open');
    const calls = new Map();
    let n = 0;
    ws.addEventListener('message', ({ data }) => {
        const msg = JSON.parse(data);
        if (msg.id) {
            calls.get(msg.id)(msg.result);
            calls.delete(msg.id);
        }
    });
    const cdp = (method, params = {}) => new Promise(resolve => {
        calls.set(++n, resolve);
        ws.send(JSON.stringify({ id: n, method, params }));
    });
    return { cdp, async close() {
        const stop = once(browser, 'exit');
        void cdp('Browser.close');
        await stop;
        ws.close();
    } };
}
let client = await start();
try {
    await client.cdp('Network.setCookies', { cookies: cookies.map(c => ({ ...c, url: origin + '/' })) });
    const stored = await client.cdp('Network.getCookies', { urls: [origin] });
    assert.equal(stored.cookies.find(c => c.name.endsWith('nmv_browser')).value, cookies.find(c => c.name.endsWith('nmv_browser')).value);
    await client.cdp('Page.navigate', { url: origin + '/archives/1/' });
    await sleep(2200);
} finally {
    await client.close();
}
client = await start();
try {
    const stored = await client.cdp('Network.getCookies', { urls: [origin] });
    assert.equal(stored.cookies.find(c => c.name.endsWith('nmv_browser')).value, cookies.find(c => c.name.endsWith('nmv_browser')).value);
    await client.cdp('Page.navigate', { url: origin + '/archives/1/' });
    let ready = false;
    for (let i = 0; i < 80 && !ready; i++) {
        const check = await client.cdp('Runtime.evaluate', { expression: "document.querySelector('#comment-form')?.dataset.nekoSubmitBound === 'true'", returnByValue: true });
        ready = !!check.result.value;
        if (!ready) await sleep(125);
    }
    assert.ok(ready);
    await client.cdp('Runtime.evaluate', { expression: `(() => {
      const f = document.querySelector('#comment-form');
      f.elements.author.value = 'Fixture browser restart';
      f.elements.mail.value = ${JSON.stringify(address)};
      f.elements.text.value = 'Fixture browser restarted';
      f.querySelector('[data-neko-comment-submit]').click();
    })()` });
    let success = false;
    for (let i = 0; i < 70 && !success; i++) {
        const check = await client.cdp('Runtime.evaluate', { expression: "document.querySelector('#comment-form')?.elements.text.value === ''", returnByValue: true });
        success = !!check.result.value;
        if (!success) await sleep(125);
    }
    assert.ok(success);
    console.log('Chromium process restart reused persisted credential and submitted without reverification');
} finally {
    await client.close();
}
