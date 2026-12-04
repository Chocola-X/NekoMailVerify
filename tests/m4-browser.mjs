import assert from 'node:assert/strict';
import { createHash, randomBytes } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { writeFileSync } from 'node:fs';

const runtime = new URL('./.runtime/', import.meta.url);
const origin = 'http://127.0.0.1:18660';
const address = `browser-${randomBytes(5).toString('hex')}@example.test`;
const styleReview = process.argv.includes('--style-review');
const dialogueGate = process.argv.includes('--dialogue-gate');
const messageReview = process.argv.includes('--messages');
const backgroundPath = process.env.NMV_CONFIRM_BACKGROUND_PATH;
const backgroundUrl = backgroundPath ? new URL(backgroundPath, origin).href : null;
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
        if (url.origin === origin) traffic.push({ session: item.sessionId, url: url.href, path: url.pathname, method: request.method, type, origin: request.headers.Origin ?? request.headers.origin,
            referred: Boolean(request.headers.Referer ?? request.headers.referer), requestId });
        else if (styleReview && ['http:', 'https:'].includes(url.protocol)) {
            external.push({ session: item.sessionId, url: url.href, type, referred: Boolean(request.headers.Referer ?? request.headers.referer) });
        }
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
async function waitFor(tab, expression, attempts = 120) {
    for (let i = 0; i < attempts; i++) {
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
async function submit(tab, email) {
    await tab.send('Page.navigate', { url: origin + '/archives/1/' });
    await waitFor(tab, "document.querySelector('#comment-form')?.dataset.nekoSubmitBound === 'true'");
    await tab.js(`(() => {
        const form = document.querySelector('#comment-form');
        form.elements.author.value = 'Fixture browser';
        form.elements.mail.value = ${JSON.stringify(email)};
        form.elements.text.value = 'Fixture message states';
        form.querySelector('[data-neko-comment-submit]').click();
    })()`);
}
async function reviewMessages() {
    const db = new URL('site/usr/fixture.db', runtime).pathname;
    const sql = command => execFileSync('sqlite3', ['-cmd', '.timeout 3000', '-cmd', 'PRAGMA foreign_keys=ON', db, command],
        { encoding: 'utf8' }).trim();
    const old = sql("SELECT value FROM typecho_options WHERE name='plugin:NekoMailVerify'");
    const requireMail = sql("SELECT value FROM typecho_options WHERE name='commentsRequireMail'");
    const setting = patch => sql(`UPDATE typecho_options SET value='${JSON.stringify(patch).replaceAll("'", "''")}'
        WHERE name='plugin:NekoMailVerify'`);
    const base = { smtpHost: '127.0.0.1', smtpPort: 18663, smtpUser: 'fixture', fromAddress: 'sender@example.test',
        emailCount: 10, ipCount: 10, siteCount: 40, useBuiltInDomains: '1' };
    const mailbox = key => `${key}-${address}`;
    const screenshots = process.argv.includes('--screenshots');
    const results = {};
    async function expect(tab, key, phrase) {
        const message = await waitFor(tab, `(() => {
            const node = document.querySelector('#typewriter-text');
            if (!node || TypeWriter.frame || !node.textContent.includes(${JSON.stringify(phrase)})) return '';
            return node.textContent;
        })()`, 240).catch(async error => {
            throw new Error(`${key}: ${JSON.stringify(await tab.js(dialogueState))}`, { cause: error });
        });
        assert.equal(message.endsWith('…'), false, 'The theme truncated the prompt');
        assert.equal(await tab.js("document.querySelector('.dialogue-name').textContent.trim()"), 'Chocola');
        assert.equal(await tab.js("document.querySelector('[data-neko-comment-submit]').disabled"), false);
        results[key] = message;
        if (screenshots) await snap(tab, `message-${key}.png`);
        return message;
    }
    const clear = () => sql('DELETE FROM typecho_nmv_send_events; UPDATE typecho_nmv_challenges SET smtp_until=0');
    try {
        clear();
        setting(base);
        await submit(desktop, mailbox('sent'));
        assert.match(await expect(desktop, 'first', '验证邮件发出去啦'),
            /防止别人冒用你的邮箱.*48 小时内点邮件里的确认.*用这个浏览器回来再发一次评论.*继续用这个邮箱留言/);
        await submit(desktop, mailbox('sent'));
        await expect(desktop, 'pending', '已经发过验证邮件');

        for (const [key, patch, bookedEmail, network, phrase] of [
            ['email', {emailCount: 1}, mailbox('email'), 'c0000201', '此邮箱'],
            ['ip', {ipCount: 1}, mailbox('other'), '7f000001', '当前网络'],
            ['site', {siteCount: 1}, mailbox('other'), 'c0000201', '全站'],
            ['combined', {emailCount: 1, ipCount: 1, siteCount: 1, ipHours: 25}, mailbox('combined'), '7f000001', '此邮箱、当前网络、全站'],
        ]) {
            clear();
            setting({ ...base, ...patch });
            sql(`INSERT INTO typecho_nmv_send_events(email, network, created_at)
                VALUES ('${bookedEmail}', '${network}', unixepoch()-23*3600-30*60)`);
            await submit(desktop, mailbox(key));
            assert.match(await expect(desktop, key, phrase),
                key === 'combined' ? /约 1 小时 30 分钟后/ : /约 30 分钟后/);
            assert.equal(sql('SELECT count(*) FROM typecho_nmv_send_events'), '1');
        }

        clear();
        setting({ ...base, smtpPort: 18664, emailCount: 1 });
        await submit(desktop, mailbox('failed'));
        assert.match(await expect(desktop, 'failed', '还是算一次发送'), /此邮箱.*后可/);
        setting({ ...base, smtpPort: 18664 });
        await submit(desktop, mailbox('failed-available'));
        await expect(desktop, 'failed-available', '现在还有发送次数');
        await submit(desktop, 'fixture@mailinator.com');
        await expect(desktop, 'domain', '邮箱的域名在这里用不了');
        sql(`INSERT INTO typecho_nmv_emails(email,banned) VALUES ('${mailbox('banned')}', 1)`);
        await submit(desktop, mailbox('banned'));
        await expect(desktop, 'banned', '这个邮箱现在不能在这里留言');
        setting({ ...base, smtpParallel: 0 });
        await submit(desktop, mailbox('error'));
        await expect(desktop, 'unavailable', '巧克力暂时没法确认你能不能留言');
        setting(base);
        sql("UPDATE typecho_options SET value='0' WHERE name='commentsRequireMail'");
        await submit(desktop, '');
        await expect(desktop, 'missing-mail', '邮箱地址好像没填对');
        sql(`UPDATE typecho_options SET value='${requireMail}' WHERE name='commentsRequireMail'`);

        clear();
        setting({ ...base, smtpParallel: 1 });
        const slow = mailbox('slow');
        const cookie = (await desktop.send('Network.getCookies', { urls: [origin] })).cookies
            .find(value => value.name.endsWith('nmv_browser'));
        const hash = createHash('sha256').update(cookie.value).digest('hex');
        const companion = await tab(1280, 900);
        try {
            await companion.send('Network.setCookie', { name: cookie.name, value: cookie.value, url: origin,
                httpOnly: true, sameSite: 'Lax', expires: cookie.expires });
            await submit(desktop, slow);
            for (let i = 0; !Number(sql("SELECT count(*) FROM typecho_nmv_challenges WHERE smtp_until > unixepoch()")); i++) {
                assert.ok(i < 50, 'SMTP never reserved a slot');
                await sleep(60);
            }
            assert.equal(sql(`SELECT browser_hash FROM typecho_nmv_challenges WHERE smtp_until > unixepoch()`), hash);
            await submit(mobile, mailbox('busy'));
            await expect(mobile, 'busy', '没用掉发送次数');
            await submit(companion, slow);
            await expect(companion, 'sending', '巧克力正在发验证邮件');
            await expect(desktop, 'unknown', '还不确定邮件有没有发出去');
            assert.equal(sql('SELECT count(*) FROM typecho_nmv_send_events'), '1');
            assert.equal(sql('SELECT count(*) FROM typecho_nmv_challenges WHERE smtp_until > unixepoch()'), '0');
            await submit(desktop, slow);
            await expect(desktop, 'unknown-repeat', '链接到期前不会再发');
            assert.equal(sql('SELECT count(*) FROM typecho_nmv_send_events'), '1');
        } finally {
            await companion.cleanup();
        }
        console.log(JSON.stringify(results, null, 2));
    } finally {
        setting(JSON.parse(old));
        sql(`UPDATE typecho_options SET value='${requireMail}' WHERE name='commentsRequireMail'`);
    }
}
const desktop = await tab(1280, 900);
const mobile = await tab(390, 850);
const dialogueState = `({
    now: Math.round(performance.now()), until: Math.round(TypeWriter.exclusiveUntil),
    rendered: document.getElementById('typewriter-text')?.textContent, current: TypeWriter.currentText,
    pending: document.getElementById('comment-form')?.dataset.nekoSubmitting === 'true'
})`;
async function browserCredential(tab) {
    return (await tab.send('Network.getCookies', { urls: [origin] })).cookies.find(cookie => cookie.name.endsWith('nmv_browser'));
}
async function reviewConfirmation() {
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
    await waitFor(desktop, "document.querySelector('#typewriter-text')?.textContent.includes('验证邮件发出去啦')");
    assert.equal(await desktop.js("document.querySelector('#comment-form').elements.parent.value"), '1');
    assert.equal(await desktop.js("document.querySelector('#comment-form').elements.text.value"), 'M4 manual retry');
    let firstDialogue, failureDialogue;
    if (dialogueGate) {
        firstDialogue = await waitFor(desktop, `(() => {
            const state = ${dialogueState};
            return !state.pending && state.current.includes('验证邮件发出去啦') ? state : null;
        })()`);
        assert.equal(await desktop.js('TypeWriter.resultHoldMs'), 5000);
        await desktop.js("TypeWriter.type('Fixture ordinary dialogue')");
        assert.equal((await desktop.js(dialogueState)).current, firstDialogue.current);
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
            form.elements.text.focus();
        })()`);
        for (const type of ['keyDown', 'keyUp']) {
            await desktop.send('Input.dispatchKeyEvent', { type, key: 'Enter', code: 'Enter', windowsVirtualKeyCode: 13, modifiers: 2 });
        }
        await waitFor(desktop, "document.querySelector('#comment-form')?.dataset.nekoSubmitting === 'false'");
        const response = replies.filter(row => row.session === desktop.sessionId && row.status === 403).at(-1);
        const { body } = await desktop.send('Network.getResponseBody', { requestId: response.requestId });
        assert.match(body, /邮箱的域名在这里用不了/);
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
    let pendingGrace;
    if (dialogueGate) {
        const db = new URL('site/usr/fixture.db', runtime).pathname;
        const tokenHash = createHash('sha256').update(new URL(link).hash.slice(1)).digest('hex');
        const deadline = Number(execFileSync('sqlite3', ['-cmd', '.timeout 3000', db, `SELECT expires_at FROM typecho_nmv_challenges
            WHERE token_hash='${tokenHash}'`], { encoding: 'utf8' }));
        pendingGrace = (await browserCredential(desktop)).expires - deadline;
        assert.ok(Math.abs(pendingGrace - 7 * 86400) <= 2);
        execFileSync('sqlite3', ['-cmd', '.timeout 3000', db, `UPDATE typecho_nmv_challenges SET expires_at=unixepoch()+3
            WHERE token_hash='${tokenHash}'`]);
    }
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
        assert.ok((await browserCredential(desktop)).expires > Date.now() / 1000 + 10 * 86400);
        const successDialogue = await desktop.js(dialogueState);
        assert.ok(successDialogue.now < firstDialogue.until, 'Successful retry must complete before the first hold expires');
        await snap(desktop, 'dialogue-gate-after-success.png');
        await sleep(firstDialogue.until - successDialogue.now + 1800);
        const afterHold = await desktop.js(dialogueState);
        const completeDialogues = await desktop.js('window.fixtureCompleteDialogues');
        const initialTrace = {
            httpStatuses: replies.filter(row => row.session === desktop.sessionId).map(row => row.status),
            secondFailureReachedBrowser: true, commentAcceptedIntoModeration: true, pendingGrace,
            confirmedJustBeforeExpiry: true, originalBrowserUpgraded: true,
            firstDialogue, failureDialogue, successDialogue, afterHold, completeDialogues,
        };
        assert.equal(failureDialogue.current, firstDialogue.current);
        assert.equal(successDialogue.current, firstDialogue.current);
        assert.ok(completeDialogues.includes(firstDialogue.current));
        assert.ok(completeDialogues.some(message => message.includes('邮箱的域名在这里用不了')),
            'Follow-up domain rejection was dropped during the first dialogue hold');
        await waitFor(desktop, "window.fixtureCompleteDialogues.some(message => message.includes('评论提交成功'))");
        const played = await desktop.js('window.fixtureCompleteDialogues');
        assert.ok(played.findIndex(message => message.includes('评论提交成功')) >
            played.findIndex(message => message.includes('邮箱的域名在这里用不了')));
        await waitFor(desktop, 'TypeWriter.exclusiveUntil === 0');
        await desktop.js("TypeWriter.type('Fixture ordinary dialogue restored')");
        await waitFor(desktop, "document.getElementById('typewriter-text').textContent === 'Fixture ordinary dialogue restored'");
        await desktop.js(`(() => {
            TypeWriter.type('Fixture original article result', 'Chocola', TypeWriter.resultHoldMs, true);
            TypeWriter.type('Fixture queued result', 'Chocola', TypeWriter.resultHoldMs, true);
            window.pjax.loadUrl(${JSON.stringify(origin + '/archives/3/')});
        })()`);
        await waitFor(desktop, "location.pathname === '/archives/3/' && !window.NEKO_IS_PJAX_NAVIGATING && TypeWriter.pendingResults.length === 0");
        assert.notEqual(await desktop.js('TypeWriter.currentText'), 'Fixture queued result');
        console.log(JSON.stringify({ ...initialTrace, completeDialogues: played, ordinaryDialogueRestored: true,
            oldArticleQueueClearedOnPjax: true }, null, 2));
    }
    if (styleReview) {
        await mobile.send('Page.navigate', { url: 'about:blank' });
        await waitFor(mobile, "location.href === 'about:blank'");
        await mobile.send('Page.navigate', { url: link });
        await waitFor(mobile, "document.querySelector('button') && !document.querySelector('button').disabled");
        await mobile.js("document.querySelector('button').click()");
        await waitFor(mobile, "document.body.textContent.includes('确认链接无效')");
        await snap(mobile, 'confirm-invalid.png');
        const resources = traffic.filter(row => row.session === mobile.sessionId && row.type !== 'Document')
            .concat(external.filter(row => row.session === mobile.sessionId));
        if (backgroundUrl) {
            assert.ok(resources.length > 0 && resources.every(row => row.type === 'Image' && row.url === backgroundUrl && !row.referred),
                JSON.stringify(resources.map(({url, type, referred}) => ({url, type, referred}))));
            await waitFor(mobile, "document.querySelector('.page-background')?.naturalWidth > 0");
        } else {
            assert.deepEqual(resources, []);
        }
    }
    console.log(JSON.stringify({
        desktop: traffic.filter(row => row.session === desktop.sessionId && (row.path.includes('/comment') || row.type === 'Fetch')).map(({ path, method }) => ({ path, method })),
        mobile: traffic.filter(row => row.session === mobile.sessionId && row.path.startsWith('/neko-mail-verify')).map(({ path, method }) => ({ path, method })),
        mobileBrowserCredential: false, desktopManualRetrySucceeded: true,
        ...(styleReview ? { configuredBackgroundOnly: Boolean(backgroundPath),
            confirmationExtraRequests: traffic.filter(row => row.session === mobile.sessionId && row.type !== 'Document').length
                + external.filter(row => row.session === mobile.sessionId).length,
            reusedLinkRejected: true } : {}),
    }, null, 2));
}
try {
    await (messageReview ? reviewMessages() : reviewConfirmation());
} catch (error) {
    console.error(traffic.filter(row => row.session === mobile.sessionId).map(({method,path,origin}) => ({method,path,origin})));
    console.error(await mobile.js('document.body.textContent.trim().slice(0,120)'));
    throw error;
} finally {
    await desktop.cleanup();
    await mobile.cleanup();
    ws.close();
}
