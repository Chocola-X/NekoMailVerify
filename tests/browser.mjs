import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { rmSync, writeFileSync } from 'node:fs';

const origin = 'http://127.0.0.1:18660';
const mode = process.argv[2] ?? 'baseline';
const id = process.argv[3] ?? '1';
const list = await fetch('http://127.0.0.1:18662/json/list').then(r => r.json());
const ws = new WebSocket(list.find(p => p.type === 'page').webSocketDebuggerUrl);
await new Promise(resolve => ws.addEventListener('open', resolve, { once: true }));
const calls = new Map();
const network = [];
let current = 0;
ws.addEventListener('message', ({ data }) => {
    const msg = JSON.parse(data);
    if (msg.id) {
        const { resolve, reject } = calls.get(msg.id);
        calls.delete(msg.id);
        if (msg.error) reject(new Error(msg.error.message));
        else resolve(msg.result);
    }
    if (msg.method === 'Network.requestWillBeSent' && msg.params.request.url.startsWith(origin)) {
        const { requestId, request, redirectResponse, type } = msg.params;
        const url = new URL(request.url);
        network.push({ requestId, method: request.method, path: url.pathname, guard: url.searchParams.has('_neko_comment_guard'), type, redirectFrom: redirectResponse?.status });
    } else if (msg.method === 'Network.responseReceived') {
        const row = network.findLast(r => r.requestId === msg.params.requestId);
        if (row) {
            row.status = msg.params.response.status;
            row.ttfbMs = msg.params.response.timing?.receiveHeadersEnd;
        }
    }
});
function cdp(method, params = {}) {
    const id = ++current;
    return new Promise((resolve, reject) => {
        calls.set(id, { resolve, reject });
        ws.send(JSON.stringify({ id, method, params }));
    });
}
async function js(expression) {
    const result = await cdp('Runtime.evaluate', { expression, returnByValue: true });
    if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description);
    return result.result.value;
}
const pause = ms => new Promise(resolve => setTimeout(resolve, ms));
const approval = new URL('./.runtime/simulate-approval', import.meta.url);
try {
    await cdp('Network.enable');
    await cdp('Network.setCacheDisabled', { cacheDisabled: true });
    await cdp('Network.clearBrowserCookies');
    await cdp('Emulation.setDeviceMetricsOverride', {
        width: mode === 'mobile' ? 390 : 1280, height: 900, deviceScaleFactor: 1, mobile: mode === 'mobile'
    });
    await cdp('Page.navigate', { url: `${origin}/archives/${id}/` });
    for (let tries = 0; !(await js("document.querySelector('#comment-form')?.dataset.nekoSubmitBound === 'true'")); tries++) {
        if (tries > 100) throw new Error('Theme form did not initialize');
        await pause(100);
    }
    const pjax = [];
    if (mode === 'pjax') {
        for (const post of ['3', id]) {
            const path = `/archives/${post}/`;
            await js(`window.pjax.loadUrl(${JSON.stringify(origin + path)})`);
            for (let tries = 0; !(await js(`location.pathname === ${JSON.stringify(path)} && !window.NEKO_IS_PJAX_NAVIGATING && document.querySelector('#comment-form')?.dataset.nekoSubmitBound === 'true'`)); tries++) {
                if (tries > 100) throw new Error('PJAX did not initialize the replacement form');
                await pause(100);
            }
            pjax.push(path);
        }
        assert.equal(network.filter(r => r.type === 'Document').length, 1);
    }
    const initial = network.filter(r => r.type === 'Document').slice();
    network.length = 0;
    if (mode === 'race') {
        await cdp('Network.emulateNetworkConditions', {
            offline: false, latency: 450, downloadThroughput: -1, uploadThroughput: -1
        });
    }
    const form = `(() => {
        const form = document.querySelector('#comment-form');
        return Object.fromEntries(['author','mail','url','text','parent'].map(name => [name, form.elements[name]?.value ?? null]));
    })()`;
    await js(`(() => {
        const reply = document.querySelector('.reply-action a');
        if (reply) reply.click();
        const f = document.querySelector('#comment-form');
        const values = {author:'Fixture Guest', mail:' Guest@Example.test ', url:'https://example.test/', text:'Fixture browser comment <script>fixture-marker</script>'};
        for (const [name, value] of Object.entries(values)) f.elements[name].value = value;
    })()`);
    await pause(1000);
    const [x, y, hit] = await js(`(() => {
        const button = document.querySelector('[data-neko-comment-submit]');
        button.scrollIntoView({block:'center', behavior:'instant'});
        const rect = button.getBoundingClientRect();
        const x = rect.x + rect.width / 2, y = rect.y + rect.height / 2;
        return [x, y, !!document.elementFromPoint(x, y)?.closest('[data-neko-comment-submit]')];
    })()`);
    if (!hit) throw new Error('Send button is not at the click coordinates');
    const before = await js(form);
    if (mode === 'calm') {
        await js("document.querySelector('[data-neko-comment-submit]').focus({preventScroll:true})");
        await pause(160);
    }
    await js(`(() => {
        window.fixtureDialogue = [];
        const observe = () => {
            const next = TypeWriter.currentText;
            const previous = window.fixtureDialogue.at(-1);
            if (previous?.message !== next) {
                if (previous) previous.lastRendered = previous.rendered;
                window.fixtureDialogue.push({ ms: Math.round(performance.now()), message: next });
            }
            window.fixtureDialogue.at(-1).rendered = document.querySelector('#typewriter-text')?.textContent;
        };
        window.fixtureDialogueObserver = new MutationObserver(observe);
        window.fixtureDialogueObserver.observe(document.querySelector('#typewriter-text'), { childList: true, subtree: true, characterData: true });
    })()`);
    const click = async () => {
        if (mode === 'mobile') {
            await cdp('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x, y }] });
            await cdp('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
            return;
        }
        for (const type of ['mousePressed', 'mouseReleased']) {
            await cdp('Input.dispatchMouseEvent', { type, button: 'left', clickCount: 1, x, y });
        }
    };
    if (mode === 'keyboard') {
        await js("document.querySelector('#textarea').focus()");
        for (const type of ['keyDown', 'keyUp']) {
            await cdp('Input.dispatchKeyEvent', { type, key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, modifiers: 2 });
        }
    } else {
        await click();
    }
    if (mode === 'race') {
        await pause(120);
        await click();
    }
    if (mode === 'rejection' || mode === 'calm') {
        for (let tries = 0; tries < 60; tries++) {
            if (await js("document.querySelector('#typewriter-text')?.textContent.includes('请确认后再试。')")) break;
            await pause(50);
        }
    } else {
        await pause(mode === 'race' ? 4500 : 3000);
    }
    for (const row of network.filter(r => r.method === 'POST' && r.status === 403)) {
        const { body } = await cdp('Network.getResponseBody', { requestId: row.requestId });
        row.error = /<div class="container">\s*([\s\S]*?)\s*<\/div>/.exec(body)?.[1]?.trim().slice(0, 200);
    }
    const after = await js(form);
    const dialogueTrace = await js('window.fixtureDialogue');
    const ui = await js(`({
        dialogue: document.querySelector('#typewriter-text')?.textContent,
        buttonDisabled: document.querySelector('[data-neko-comment-submit]').disabled,
        location: location.pathname
    })`);
    const cookies = (await cdp('Network.getCookies', { urls: [origin] })).cookies
        .filter(c => c.name === 'nmv_fixture')
        .map(({ name, path, httpOnly, secure, sameSite }) => ({ name, path, httpOnly, secure, sameSite }));
    const requests = () => network.filter(r => r.type === 'Fetch' || r.method === 'POST' || r.type === 'Document');
    const result = { mode, initial, before, after, ui, cookies, dialogueTrace, requests: requests() };
    if (pjax.length) result.pjax = pjax;
    if (mode !== 'baseline') {
        assert.deepEqual(after, before);
        assert.equal(ui.buttonDisabled, false);
        assert.match(ui.dialogue, /请确认后再试。/);
        assert.equal(cookies.length, 1);
        assert.deepEqual(result.requests.map(r => [r.method, r.status]), [['GET', 200], ['POST', 403]]);
    }
    if (mode === 'hold' || mode === 'retry') {
        const timing = await js(`({
            now: performance.now(),
            until: TypeWriter.exclusiveUntil,
            current: TypeWriter.currentText,
            shown: document.querySelector('#typewriter-text').textContent
        })`);
        assert.match(timing.current, /请确认后再试。/);
        await pause(Math.max(0, timing.until - timing.now - 450));
        await js("document.querySelector('#mail').focus()");
        const during = await js("document.querySelector('#typewriter-text').textContent");
        assert.equal(during, timing.shown);
        await pause(600);
        await js("document.querySelector('#textarea').focus()");
        const resumed = await js('TypeWriter.currentText');
        assert.match(resumed, /留言|评论/);
        result.hold = { ...timing, during, resumed };
    }
    if (mode === 'retry') {
        const cookie = (await cdp('Network.getCookies', { urls: [origin] })).cookies.find(c => c.name === 'nmv_fixture');
        writeFileSync(approval, createHash('sha256').update(cookie.value).digest('hex'), { mode: 0o600 });
        network.length = 0;
        await js("document.querySelector('[data-neko-comment-submit]').scrollIntoView({block:'center', behavior:'instant'})");
        const [retryX, retryY] = await js(`(() => {
            const rect = document.querySelector('[data-neko-comment-submit]').getBoundingClientRect();
            return [rect.x + rect.width / 2, rect.y + rect.height / 2];
        })()`);
        for (const type of ['mousePressed', 'mouseReleased']) {
            await cdp('Input.dispatchMouseEvent', { type, button: 'left', clickCount: 1, x: retryX, y: retryY });
        }
        await pause(2200);
        result.retry = { requests: requests(), form: await js(form) };
        assert.equal(result.retry.requests.filter(r => r.method === 'POST').length, 1);
        assert.ok(result.retry.requests.some(r => r.redirectFrom === 302));
        assert.equal(result.retry.form.text, '');
    }
    const screenshot = await cdp('Page.captureScreenshot', { format: 'png' });
    writeFileSync(new URL(`./.runtime/${mode}.png`, import.meta.url), Buffer.from(screenshot.data, 'base64'));
    console.log(JSON.stringify(result, null, 2));
} finally {
    if (mode === 'retry') rmSync(approval, { force: true });
    await cdp('Network.emulateNetworkConditions', { offline: false, latency: 0, downloadThroughput: -1, uploadThroughput: -1 });
    ws.close();
}
