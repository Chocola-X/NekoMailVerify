import assert from 'node:assert/strict';
import { once } from 'node:events';
import { writeFileSync } from 'node:fs';

const targets = await fetch('http://127.0.0.1:18662/json/list').then(resp => resp.json());
const ws = new WebSocket(targets.find(item => item.type === 'page').webSocketDebuggerUrl);
await once(ws, 'open');
const pending = new Map();
let sequence = 0;
ws.addEventListener('message', ({ data }) => {
    const msg = JSON.parse(data);
    if (msg.id) {
        pending.get(msg.id)(msg.result);
        pending.delete(msg.id);
    }
});
const cdp = (method, params) => new Promise(resolve => {
    const id = ++sequence;
    pending.set(id, resolve);
    ws.send(JSON.stringify({ method, params, id }));
});
const js = async expression => (await cdp('Runtime.evaluate', { expression, returnByValue: true })).result.value;
async function wait(ready) {
    for (let i = 0; i < 80; ++i) {
        if (await js(ready)) return;
        await new Promise(resolve => setTimeout(resolve, 100));
    }
    assert.fail('Expected dashboard state did not appear');
}
try {
    const origin = 'http://127.0.0.1:18660';
    const panel = origin + '/admin/extending.php?panel=NekoMailVerify%2Fpanel.php';
    await cdp('Network.clearBrowserCookies');
    await cdp('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
    await cdp('Page.navigate', { url: origin + '/admin/login.php' });
    await wait("location.pathname.endsWith('/login.php') && !!document.querySelector('form input[name=name]')");
    await js(`(() => {
        const form = document.querySelector('form');
        form.elements.name.value = 'fixtureadmin';
        form.elements.password.value = 'fixture-admin-password';
        form.submit();
    })()`);
    await wait("!location.pathname.endsWith('/login.php') && !location.pathname.endsWith('/action/login')");
    const samples = [
        ['overview', '', '全站额度'], ['empty', '&tab=emails&q=does-not-exist', '没有符合条件'],
        ['banned', '&tab=emails&state=banned', '封禁'], ['smtp-failure', '&tab=logs&state=smtp', 'failed'],
    ];
    for (const [name, suffix, content] of samples) {
        const target = panel + suffix;
        await cdp('Page.navigate', { url: target });
        await wait(`location.href === ${JSON.stringify(target)} && document.body?.textContent.includes(${JSON.stringify(content)})`);
        const result = await cdp('Page.captureScreenshot', { format: 'png' });
        writeFileSync(new URL(`./.runtime/admin-${name}.png`, import.meta.url), Buffer.from(result.data, 'base64'));
    }
    console.log('Captured four authenticated states: overview, empty query, bans, failed SMTP.');
} finally {
    await cdp('Network.clearBrowserCookies');
    ws.close();
}
