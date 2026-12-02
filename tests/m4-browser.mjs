import assert from 'node:assert/strict';
import { randomBytes } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';

const runtime = new URL('./.runtime/', import.meta.url);
const origin = 'http://127.0.0.1:18660';
const address = `browser-${randomBytes(5).toString('hex')}@example.test`;
const styleReview = process.argv.includes('--style-review');
const dialogueGate = process.argv.includes('--dialogue-gate');
const backgroundPath = process.env.NMV_CONFIRM_BACKGROUND_PATH;
const info = await fetch('http://127.0.0.1:18662/json/version').then(res => res.json());
const ws = new WebSocket(info.webSocketDebuggerUrl);
await new Promise(resolve => ws.addEventListener('open', resolve, { once: true }));
const calls = new Map();
const traffic = [];
const replies = [];
const external = [];
let counter = 0;
ws.addEventListener('message', ({ data }) => {
    const item = JSON.parse(data);
    if (item.id) {
        const { resolve, reject } = calls.get(item.id);
        calls.delete(item.id);
        if (item.error) reject(new Error(item.error.message));
        else resolve(item.result);
    } else if (item.method === 'Network.requestWillBeSent') {
        const { request, type, requestId, redirectResponse } = item.params;
        const url = new URL(request.url);
        if (dialogueGate && redirectResponse?.url === origin + '/archives/1/comment') {
            replies.push({ session: item.sessionId, status: redirectResponse.status });
        }
        if (url.origin === origin) traffic.push({ session: item.sessionId, path: url.pathname, method: request.method, type, origin: request.headers.Origin ?? request.headers.origin,
            referred: Boolean(request.headers.Referer ?? request.headers.referer), requestId });
        else if (styleReview && ['http:', 'https:'].includes(url.protocol)) external.push(item.sessionId);
    } else if (dialogueGate && item.method === 'Network.responseReceived') {
        const { requestId, response } = item.params;
        const request = traffic.findLast(row => row.session === item.sessionId && row.requestId === requestId);
        if (request?.method === 'POST' && request.path === '/archives/1/comment') {
            replies.push({ session: item.sessionId, status: response.status, requestId });
        }
    }
});
function cdp(method, params = {}, sessionId) {
    const id = ++counter;
    return new Promise((resolve, reject) => {
        calls.set(id, { resolve, reject });
        ws.send(JSON.stringify({ id, method, params, sessionId }));
    });
}
async function tab(width, height) {
    const { browserContextId } = await cdp('Target.createBrowserContext');
    const { targetId } = await cdp('Target.createTarget', { url: 'about:blank', browserContextId });
    const { sessionId } = await cdp('Target.attachToTarget', { targetId, flatten: true });
    const send = (method, params) => cdp(method, params, sessionId);
    await send('Network.enable');
    await send('Emulation.setDeviceMetricsOverride', { width, height, deviceScaleFactor: 1, mobile: width < 500 });
    return {
        sessionId, send, cleanup: () => cdp('Target.disposeBrowserContext', { browserContextId }),
        async js(expression) {
            const item = await send('Runtime.evaluate', { expression, returnByValue: true });
            if (item.exceptionDetails) throw new Error(item.exceptionDetails.text);
            return item.result.value;
        },
    };
}
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));
async function waitFor(tab, expression) {
    for (let i = 0; i < 120; i++) {
        try {
            const value = await tab.js(expression);
            if (value) return value;
        } catch { /* Document is changing. */ }
        await sleep(100);
    }
    throw new Error('Expected browser state did not arrive');
}
async function snap(tab, filename) {
    const result = await tab.send('Page.captureScreenshot', { format: 'png' });
    writeFileSync(new URL(filename, runtime), Buffer.from(result.data, 'base64'));
}
const desktop = await tab(1280, 900);
const mobile = await tab(390, 850);
const dialogueState = `({
    now: Math.round(performance.now()), until: Math.round(TypeWriter.exclusiveUntil),
    rendered: document.getElementById('typewriter-text')?.textContent, current: TypeWriter.currentText,
    pending: document.getElementById('comment-form')?.dataset.nekoSubmitting === 'true'
})`;
try {
    await desktop.send('Page.navigate', { url: origin + '/archives/1/' });
    await waitFor(desktop, "document.querySelector('#comment-form')?.dataset.nekoSubmitBound === 'true'");
    await desktop.js(`(() => {
        document.querySelector('.reply-action a')?.click();
        const form = document.querySelector('#comment-form');
        form.elements.author.value = 'Fixture browser';
        form.elements.mail.value = ${JSON.stringify(address)};
        form.elements.text.value = 'M4 manual retry';
        form.querySelector('[data-neko-comment-submit]').click();
    })()`);
    await waitFor(desktop, "document.querySelector('#typewriter-text')?.textContent.includes('验证邮件已发送')");
    assert.equal(await desktop.js("document.querySelector('#comment-form').elements.parent.value"), '1');
    assert.equal(await desktop.js("document.querySelector('#comment-form').elements.text.value"), 'M4 manual retry');
    let firstDialogue, failureDialogue;
    if (dialogueGate) {
        firstDialogue = await waitFor(desktop, `(() => {
            const state = ${dialogueState};
            return !state.pending && state.rendered === state.current && state.current.includes('验证邮件已发送') ? state : null;
        })()`);
        await desktop.js(`(() => {
            window.fixtureCompleteDialogues = [];
            const node = document.getElementById('typewriter-text');
            new MutationObserver(() => {
                if (node.textContent === TypeWriter.currentText && node.textContent !== window.fixtureCompleteDialogues.at(-1)) {
                    window.fixtureCompleteDialogues.push(node.textContent);
                }
            }).observe(node, { childList: true });
        })()`);
        await desktop.js(`(() => {
            const form = document.querySelector('#comment-form');
            form.elements.mail.value = 'dialogue-gate@mailinator.com';
            form.querySelector('[data-neko-comment-submit]').click();
        })()`);
        await waitFor(desktop, "document.querySelector('#comment-form')?.dataset.nekoSubmitting === 'false'");
        const response = replies.filter(row => row.session === desktop.sessionId && row.status === 403).at(-1);
        const { body } = await desktop.send('Network.getResponseBody', { requestId: response.requestId });
        assert.match(body, /不支持当前邮箱域名/);
        failureDialogue = await desktop.js(dialogueState);
        assert.ok(failureDialogue.now < firstDialogue.until, 'Second response must complete before the first hold expires');
        await snap(desktop, 'dialogue-gate-after-rejection.png');
        await desktop.js(`document.querySelector('#comment-form').elements.mail.value = ${JSON.stringify(address)}`);
    }
    await snap(desktop, 'm4-request.png');
    const link = execFileSync('python', ['-c', `
from pathlib import Path
from email import message_from_bytes, policy
import re, sys
for path in Path(sys.argv[1]).glob('fixture-mail-*.eml'):
    message = message_from_bytes(path.read_bytes(), policy=policy.default)
    if str(message['To']).strip() == sys.argv[2]:
        text = message.get_body(preferencelist=('plain',)).get_content()
        matches = re.findall(r'http://127\\.0\\.0\\.1:18660/neko-mail-verify-confirm#[a-f0-9]{64}', text)
        if matches:
            print(matches[0])
            break
`, runtime.pathname, address], { encoding: 'utf8' }).trim();
    assert.ok(link.startsWith(origin + '/neko-mail-verify-confirm#'));
    await mobile.send('Page.navigate', { url: link });
    await waitFor(mobile, "document.querySelector('button') && !document.querySelector('button').disabled");
    assert.equal(await mobile.js('location.hash'), '');
    const cleanedForm = await mobile.js("document.body.textContent.includes('若非本人申请')");
    assert.equal(cleanedForm, true);
    if (styleReview) {
        assert.ok(await mobile.js(`(() => {
            const form = document.querySelector('form').getBoundingClientRect();
            const button = document.querySelector('button').getBoundingClientRect();
            const card = document.querySelector('.card-shell');
            return Math.abs(form.right - button.right) < 1 && button.left > form.left
                && getComputedStyle(card, '::before').content !== 'none'
                && getComputedStyle(card, '::after').content !== 'none';
        })()`));
        await mobile.send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
        await snap(mobile, 'confirm-desktop.png');
        await mobile.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 850, deviceScaleFactor: 1, mobile: true });
        assert.ok(await mobile.js('document.documentElement.scrollWidth <= innerWidth'));
    }
    await snap(mobile, 'm4-confirm.png');
    await mobile.js("document.querySelector('button').click()");
    await waitFor(mobile, "document.body.textContent.includes('邮箱已验证')");
    if (styleReview) await snap(mobile, 'confirm-success.png');
    const mobileCookies = (await mobile.send('Network.getCookies', { urls: [origin] })).cookies;
    assert.equal(mobileCookies.some(cookie => cookie.name.endsWith('nmv_browser')), false);
    assert.equal(traffic.filter(row => row.session === desktop.sessionId && row.method === 'POST').length, dialogueGate ? 2 : 1);
    await desktop.js("document.querySelector('[data-neko-comment-submit]').click()");
    await waitFor(desktop, "document.querySelector('#comment-form')?.elements.text.value === ''");
    assert.equal(traffic.filter(row => row.session === desktop.sessionId && row.method === 'POST').length, dialogueGate ? 3 : 2);
    if (dialogueGate) {
        await waitFor(desktop, "document.querySelector('.comment-waiting-thread, .comment-waiting-badge')");
        const successDialogue = await desktop.js(dialogueState);
        assert.ok(successDialogue.now < firstDialogue.until, 'Successful retry must complete before the first hold expires');
        await snap(desktop, 'dialogue-gate-after-success.png');
        await sleep(firstDialogue.until - successDialogue.now + 1800);
        const afterHold = await desktop.js(dialogueState);
        const completeDialogues = await desktop.js('window.fixtureCompleteDialogues');
        console.log(JSON.stringify({
            httpStatuses: replies.filter(row => row.session === desktop.sessionId).map(row => row.status),
            secondFailureReachedBrowser: true, commentAcceptedIntoModeration: true,
            firstDialogue, failureDialogue, successDialogue, afterHold, completeDialogues,
        }, null, 2));
        assert.equal(failureDialogue.current, firstDialogue.current);
        assert.equal(successDialogue.current, firstDialogue.current);
        assert.ok(completeDialogues.some(message => message.includes('不支持当前邮箱域名')),
            'Follow-up domain rejection was dropped by the first 10-second hold');
        await waitFor(desktop, "window.fixtureCompleteDialogues.some(message => message.includes('评论提交成功'))");
    }
    if (styleReview) {
        await mobile.send('Page.navigate', { url: 'about:blank' });
        await waitFor(mobile, "location.href === 'about:blank'");
        await mobile.send('Page.navigate', { url: link });
        await waitFor(mobile, "document.querySelector('button') && !document.querySelector('button').disabled");
        await mobile.js("document.querySelector('button').click()");
        await waitFor(mobile, "document.body.textContent.includes('确认链接无效')");
        await snap(mobile, 'confirm-invalid.png');
        assert.equal(external.filter(session => session === mobile.sessionId).length, 0);
        const resources = traffic.filter(row => row.session === mobile.sessionId && row.type !== 'Document');
        if (backgroundPath) {
            assert.ok(resources.length > 0 && resources.every(row => row.type === 'Image' && row.path === backgroundPath && !row.referred),
                JSON.stringify(resources.map(({path, type, referred}) => ({path, type, referred}))));
        } else {
            assert.deepEqual(resources, []);
        }
    }
    console.log(JSON.stringify({
        desktop: traffic.filter(row => row.session === desktop.sessionId && (row.path.includes('/comment') || row.type === 'Fetch')).map(({ path, method }) => ({ path, method })),
        mobile: traffic.filter(row => row.session === mobile.sessionId && row.path.startsWith('/neko-mail-verify')).map(({ path, method }) => ({ path, method })),
        mobileBrowserCredential: false, desktopManualRetrySucceeded: true,
        ...(styleReview ? { configuredBackgroundOnly: Boolean(backgroundPath),
            confirmationExtraRequests: traffic.filter(row => row.session === mobile.sessionId && row.type !== 'Document').length,
            reusedLinkRejected: true } : {}),
    }, null, 2));
} catch (error) {
    console.error(traffic.filter(row => row.session === mobile.sessionId).map(({method,path,origin}) => ({method,path,origin})));
    console.error(await mobile.js('document.body.textContent.trim().slice(0,120)'));
    throw error;
} finally {
    await desktop.cleanup();
    await mobile.cleanup();
    ws.close();
}
