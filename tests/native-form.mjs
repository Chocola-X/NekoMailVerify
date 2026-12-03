import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
// Run from the isolated Typecho fixture directory containing site/usr/fixture.db.
// A loopback SMTP fixture writes its .eml captures to the parent directory.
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
async function submit() {
    await send('Page.navigate', {url: article});
    await until("location.pathname === '/archives/1/' && document.readyState === 'complete' && !!document.querySelector('#comment-form')");
    const tokenPresent = await evalJs(`(() => {
        const form = document.getElementById('comment-form');
        window.dispatchEvent(new Event('mousemove'));
        form.elements.author.value = 'Native fixture';
        form.elements.mail.value = ${JSON.stringify(email)};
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
    const message = await until("location.pathname.endsWith('/comment') && document.readyState === 'complete' && document.querySelector('.container')?.textContent.trim()");
    assert.ok(!message.includes('NekoEcho:') && !message.includes('喵'));
    const addresses = (await send('Network.getCookies', {urls:[article]})).cookies.map(c => c.name);
    const after = Number(execFileSync('sqlite3', ['-cmd', '.timeout 2000', 'site/usr/fixture.db', 'SELECT count(*) FROM typecho_nmv_send_events']));
    assert.match(message, /验证邮件已发送/);
    assert.equal(after, before + 1);
    assert.ok(addresses.some(c => c.endsWith('nmv_browser')));
    console.log('Native draft cookie present:', addresses.some(c => c.endsWith('__typecho_remember_text')));
    execFileSync('python', [`-c`, `
import sys, re, http.cookiejar
from pathlib import Path
from email import message_from_bytes,policy
from urllib.request import build_opener, HTTPCookieProcessor, ProxyHandler, Request
from urllib.parse import urlencode
reader=build_opener(ProxyHandler({}), HTTPCookieProcessor(http.cookiejar.CookieJar()))
url='http://127.0.0.1:18660/neko-mail-verify-confirm'
for f in Path('..').glob('fixture-mail-*.eml'):
    msg=message_from_bytes(f.read_bytes(),policy=policy.default)
    if str(msg['To'])==sys.argv[1]:
        token=re.search('#([a-f0-9]{64})',msg.get_body(preferencelist=('plain',)).get_content())[1]
        break
else:
    raise AssertionError('Expected SMTP capture')
csrf=re.search('name="_nmv" value="([a-f0-9]+)"',reader.open(url).read().decode())[1]
response=reader.open(Request(url, urlencode({'token':token,'_nmv':csrf}).encode(), headers={'Origin':'http://127.0.0.1:18660'}))
assert response.status==200 and '邮箱已验证' in response.read().decode()
`, email]);
    await submit();
    await until("location.pathname === '/archives/1/' && document.readyState === 'complete' && !!document.querySelector('#comment-form')");
    const commentStatus = () => execFileSync('sqlite3', ['-cmd', '.timeout 2000', 'site/usr/fixture.db', `SELECT status FROM typecho_comments WHERE mail='${email}'`], {encoding:'utf8'}).trim();
    for (let i=0; !commentStatus() && i<40; i++) await new Promise(resolve => setTimeout(resolve, 125));
    assert.equal(commentStatus(), 'waiting');
    console.log('Isolated probe reached native mail error, stored the browser cookie, confirmed via separate session, and accepted the original browser retry.');
} finally { ws.close(); }
