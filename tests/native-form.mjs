import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
// Run from the isolated Typecho fixture directory containing site/usr/fixture.db.
// A loopback SMTP fixture writes its .eml captures to the fixture directory.
const base = 'http://127.0.0.1:18660';
const article = base + '/archives/1/';
const email = 'ordinary-native-' + Date.now() + '@example.test';
const [page] = await fetch('http://127.0.0.1:18662/json/list').then(r => r.json());
const ws = new WebSocket(page.webSocketDebuggerUrl);
await new Promise(resolve => ws.addEventListener('open', resolve, { once: true }));
let seq = 0;
const queue = new Map();
ws.addEventListener('message', ({data}) => {
    const pair = JSON.parse(data);
    if (pair.id) {
        queue.get(pair.id)(pair.result);
        queue.delete(pair.id);
    }
});
const send = (method, params = {}) => new Promise(resolve => {
    queue.set(++seq, resolve);
    ws.send(JSON.stringify({id:seq, method, params}));
});
const evalJs = async expression => (await send('Runtime.evaluate', {expression, returnByValue:true})).result.value;
async function until(expr) {
    for (let i = 0; i < 100; i++) {
        const state = await evalJs(expr);
        if (state) return state;
        await new Promise(resolve => setTimeout(resolve,100));
    }
    throw Error('Browser state never reached: ' + expr);
}
async function submit(address = email) {
    await send('Page.navigate', {url: article});
    await until("location.pathname === '/archives/1/' && document.readyState === 'complete' && !!document.querySelector('#comment-form')");
    const tokenPresent = await evalJs(`(() => {
        const form = document.getElementById('comment-form');
        window.dispatchEvent(new Event('mousemove'));
        form.elements.author.value = 'Native fixture';
        form.elements.mail.value = ${JSON.stringify(address)};
        form.elements.text.value = 'Native form fixture draft';
        if (!form.elements._?.value) return false;
        form.requestSubmit();
        return true;
    })()`);
    assert.equal(tokenPresent, true);
}
try {
    await send('Network.enable');
    await send('Network.clearBrowserCookies');
    const before = Number(execFileSync('sqlite3', ['site/usr/fixture.db', 'SELECT count(*) FROM typecho_nmv_send_events']));
    await submit();
    const readNotice = () => until("location.pathname.endsWith('/comment') && document.readyState === 'complete' && document.querySelector('.container')?.textContent.trim()");
    const message = await readNotice();
    assert.ok(!message.includes('NekoEcho:') && !message.includes('喵'));
    const addresses = (await send('Network.getCookies', {urls:[article]})).cookies.map(c => c.name);
    const after = Number(execFileSync('sqlite3', ['-cmd', '.timeout 2000', 'site/usr/fixture.db', 'SELECT count(*) FROM typecho_nmv_send_events']));
    assert.match(message, /^验证邮件已发送。请在 [0-9]+ 小时内完成确认，再用当前浏览器返回原评论页重新提交。$/);
    assert.equal(after, before + 1);
    assert.ok(addresses.some(c => c.endsWith('nmv_browser')));
    await submit();
    assert.equal(await readNotice(), '验证邮件已发送过。请检查收件箱和垃圾邮件，确认后返回原评论页重新提交。');
    await submit('other-' + email);
    assert.match(await readNotice(), /^当前网络的验证邮件发送次数已达上限。约 .+后可重试。$/);
    console.log('Native first-send, pending, and rate-limit notices matched neutral copy.');
    console.log('Native draft cookie present:', addresses.some(c => c.endsWith('__typecho_remember_text')));
    execFileSync('python', [`-c`, `
import sys, re, http.cookiejar
from pathlib import Path
from email import message_from_bytes,policy
from urllib.request import build_opener, HTTPCookieProcessor, ProxyHandler, Request
from urllib.parse import urlencode
reader=build_opener(ProxyHandler({}), HTTPCookieProcessor(http.cookiejar.CookieJar()))
url='http://127.0.0.1:18660/neko-mail-verify-confirm'
for f in Path('.').glob('fixture-mail-*.eml'):
    msg=message_from_bytes(f.read_bytes(),policy=policy.default)
    if str(msg['To'])==sys.argv[1]:
        plain=msg.get_body(preferencelist=('plain',)).get_content()
        token=re.search('#([a-f0-9]{64})',plain)[1]
        html=msg.get_body(preferencelist=('html',)).get_content()
        project_url='https://github.com/Chocola-X/NekoMailVerify'
        assert f'Powered By <a href="{project_url}"' in html and f'Powered By NekoMailVerify: {project_url}' in plain
        assert f'href="{url}#{token}"' in html and '若非本人申请' in html
        assert '<table' in html and 'border-radius' in html and 'linear-gradient' not in html
        break
else:
    raise AssertionError('Expected SMTP capture')
form=reader.open(url)
page=form.read().decode()
credit=f'Powered By <a href="{project_url}" rel="noreferrer">NekoMailVerify</a>'
assert form.headers['Referrer-Policy']=='no-referrer' and credit in page
csrf=re.search('name="_nmv" value="([a-f0-9]+)"',page)[1]
response=reader.open(Request(url, urlencode({'token':token,'_nmv':csrf}).encode(), headers={'Origin':'http://127.0.0.1:18660'}))
page=response.read().decode()
assert response.status==200 and '邮箱已验证' in page and credit in page
`, email]);
    await submit();
    await until("location.pathname === '/archives/1/' && document.readyState === 'complete' && !!document.querySelector('#comment-form')");
    const commentStatus = () => execFileSync('sqlite3', ['-cmd', '.timeout 2000', 'site/usr/fixture.db', `SELECT status FROM typecho_comments WHERE mail='${email}'`], {encoding:'utf8'}).trim();
    for (let i=0; !commentStatus() && i<40; i++) await new Promise(resolve => setTimeout(resolve, 125));
    assert.equal(commentStatus(), 'waiting');
    console.log('Isolated probe reached native mail error, stored the browser cookie, confirmed via separate session, and accepted the original browser retry.');
} finally { ws.close(); }
