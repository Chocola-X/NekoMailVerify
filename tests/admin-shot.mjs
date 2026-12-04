import assert from 'node:assert/strict';
import { once } from 'node:events';
import { mkdirSync, writeFileSync } from 'node:fs';

const [fixtureEmail, phase = 'after'] = process.argv.slice(2);
assert.match(fixtureEmail ?? '', /@example\.test$/);
assert.ok(['before', 'after'].includes(phase));
const directory = new URL(`./.runtime/ui-${phase}/`, import.meta.url);
mkdirSync(directory, { recursive: true });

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
    await cdp('Network.enable');
    await cdp('Network.setCacheDisabled', { cacheDisabled: true });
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
        ['overview', panel, '全站额度'],
        ['emails', panel + '&tab=emails', '首次验证'],
        ['banned', panel + '&tab=emails&state=banned', '解封'],
        ['empty', panel + '&tab=emails&q=does-not-exist', '没有符合条件'],
        ['grants', panel + '&tab=grants&state=' + encodeURIComponent(fixtureEmail), '最后续期'],
        ...(phase === 'after' ? [['grants-all', panel + '&tab=grants', fixtureEmail]] : []),
        ['domains', panel + '&tab=domains&q=mailinator.com', '禁止申请验证'],
        ['logs', panel + '&tab=logs&state=smtp', 'SMTP 错误'],
        ['tools', panel + '&tab=tools', 'SMTP 密码'],
        ['settings', origin + '/admin/options-plugin.php?config=NekoMailVerify', 'SMTP 服务器'],
        ['confirmation', origin + '/neko-mail-verify-confirm', '确认评论邮箱'],
        ['plugins', origin + '/admin/plugins.php', 'NekoMailVerify'],
    ];
    const summary = [];
    async function capture(width, name) {
        const dimensions = await js(`({
            viewport: document.documentElement.clientWidth,
            page: document.documentElement.scrollWidth,
        })`);
        if (phase === 'after') {
            assert.ok(dimensions.page <= dimensions.viewport, `${name}: ${JSON.stringify(dimensions)}`);
        }
        const options = { format: 'png' };
        if (['settings', 'domains', 'tools'].includes(name)) {
            const { cssContentSize } = await cdp('Page.getLayoutMetrics');
            options.captureBeyondViewport = true;
            options.clip = { ...cssContentSize, scale: 1 };
        }
        const result = await cdp('Page.captureScreenshot', options);
        writeFileSync(new URL(`${width}-${name}.png`, directory), Buffer.from(result.data, 'base64'));
        summary.push({ width, name, ...dimensions });
    }
    for (const width of [1280, 390]) {
        await cdp('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 500 });
        for (const [name, target, content] of samples) {
            await cdp('Page.navigate', { url: target });
            await wait(`location.href === ${JSON.stringify(target)} && document.readyState === 'complete' && document.body?.textContent.includes(${JSON.stringify(content)})`);
            if (phase === 'after') {
                assert.equal(await js("document.querySelectorAll('.nmv-panel input[type=checkbox]').length"), 0);
            }
            if (phase === 'after' && ['domains', 'tools'].includes(name)) {
                const cards = await js(`Array.from(document.querySelectorAll('.nmv-card-layout > .nmv-card'), card => {
                    const { left, top, bottom } = card.getBoundingClientRect();
                    return { left, top, bottom };
                })`);
                assert.equal(cards.length, name === 'domains' ? 3 : 4);
                if (width >= 900) {
                    assert.ok(cards[1].left > cards[0].left && cards[1].top === cards[0].top);
                    assert.equal(cards[2].left, cards[name === 'domains' ? 1 : 0].left);
                    assert.ok(cards[2].top >= cards[1].bottom);
                    if (name === 'tools') assert.equal(cards[3].left, cards[1].left);
                } else {
                    assert.ok(cards.every((card, i) => i === 0 || (card.left === cards[0].left && card.top >= cards[i - 1].bottom)));
                }
                const fieldsFillCards = await js(`Array.from(document.querySelectorAll('.nmv-card-layout .nmv-field :is(input, select, textarea)'), input => {
                    const card = input.closest('.nmv-card');
                    const style = getComputedStyle(card);
                    const contentWidth = card.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
                    return Math.abs(input.getBoundingClientRect().width - contentWidth) <= 1;
                })`);
                assert.equal(fieldsFillCards.length, name === 'domains' ? 4 : 2);
                assert.ok(fieldsFillCards.every(Boolean));
            }
            if (phase === 'after' && name === 'plugins') {
                const author = await js(`document.querySelector('#plugin-NekoMailVerify a[href="https://www.nekopara.uk"]')?.textContent.trim()`);
                assert.equal(author, 'GTX690战术核显卡导弹');
            }
            if (phase === 'after' && name === 'logs') {
                assert.ok(await js(`Array.from(document.querySelectorAll('[data-label="访客 IP"]'))
                    .some(cell => cell.textContent.trim() === '127.0.0.1')`));
            }
            await capture(width, name);
            if (phase === 'after' && ['emails', 'grants'].includes(name)) {
                await js("document.querySelector('.nmv-table details summary').click()");
                await capture(width, name + '-actions');
            }
        }
    }
    if (phase === 'after') {
        const testAddress = `layout-${Date.now()}@example.test`;
        await cdp('Page.navigate', { url: panel + '&tab=emails&q=does-not-exist' });
        await wait("!!document.querySelector('input[name=operation][value=note]') && document.readyState === 'complete'");
        await js(`(() => {
            const form = document.querySelector('input[name=operation][value=note]').form;
            form.elements.email.value = ${JSON.stringify(testAddress)};
            form.elements.note.value = '浏览器布局测试';
            form.querySelector('button[type=submit]').click();
        })()`);
        await wait("document.querySelector('.popup')?.textContent.includes('操作完成')");
        await cdp('Page.navigate', { url: panel + '&tab=emails&q=' + encodeURIComponent(testAddress) });
        await wait("document.querySelector('.nmv-table tbody')?.textContent.includes('浏览器布局测试')");
        await js(`(() => {
            document.querySelector('.nmv-table details summary').click();
            const form = document.querySelector('.nmv-table select[name=operation]').form;
            form.elements.operation.value = 'ban';
            form.querySelector('button[type=submit]').click();
        })()`);
        await wait("document.querySelector('.popup')?.textContent.includes('操作完成')");
        await cdp('Page.navigate', { url: panel + '&tab=emails&q=' + encodeURIComponent(testAddress) + '&state=banned' });
        await wait("document.querySelector('.nmv-table .nmv-status-danger')?.textContent === '封禁'");
        await capture(390, 'direct-action');
        await cdp('Page.navigate', { url: panel + '&tab=tools' });
        await wait("!!document.querySelector('input[name=operation][value=smtp_test]') && document.readyState === 'complete'");
        await js("document.querySelector('input[name=operation][value=smtp_test]').form.querySelector('button[type=submit]').click()");
        await wait("document.querySelector('.popup')?.textContent.includes('SMTP 已接收测试邮件')");
    }
    console.log(JSON.stringify(summary, null, 2));
} finally {
    await cdp('Network.clearBrowserCookies');
    ws.close();
}
