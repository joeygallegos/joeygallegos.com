const { test } = require('node:test');
const assert = require('node:assert/strict');
const { readFileSync } = require('node:fs');
const { join } = require('node:path');
const { runInNewContext } = require('node:vm');

const source = readFileSync(join(__dirname, '../public/assets/scripts/commandercody.js'), 'utf8');

function consolePage({ confirm = true, fail = false, status = 200 } = {}) {
  const fields = Object.fromEntries(['csrf_name', 'csrf_value', 'post_token'].map(key => [key, [{ value: 'old' }, { value: 'old' }]]));
  const forms = ['playback', 'system'].map(group => ({
    dataset: { group, label: group === 'system' ? 'Shutdown' : 'Play / Pause' },
    button: { disabled: false },
    querySelector() { return this.button; },
    getAttribute() { return '/commandercody/'; },
    addEventListener(name, callback) { this.submit = callback; },
  }));
  const toast = { textContent: '', className: 'hidden', classList: { add() {} } };
  const timer = { dataset: { seconds: '600' }, textContent: '' };
  const calls = [], redirects = [];
  let complete;
  const pending = new Promise(resolve => { complete = resolve; });
  runInNewContext(source, {
    document: {
      getElementById: id => id === 'toast' ? toast : id === 'sessionRemaining' ? timer : null,
      querySelectorAll: selector => selector === '.js-command-form' ? forms : fields[selector.match(/name="([^"]+)"/)[1]],
      addEventListener() {},
    },
    window: { confirm: () => confirm },
    navigator: {},
    localStorage: { getItem: () => null },
    location: { replace: path => redirects.push(path) },
    FormData: class { constructor(form) { this.form = form; } },
    fetch: async (url, options) => {
      calls.push({ url, options });
      await pending;
      if (fail) throw new Error('network unavailable');
      return {
        ok: status >= 200 && status < 300, status,
        json: async () => ({ ok: status === 200, message: status === 200 ? 'Order queued.' : 'Rejected.', csrf: { csrf_name: 'fresh-name', csrf_value: 'fresh-value' }, post_token: 'fresh-post', session_remaining: 599 }),
      };
    },
    setInterval() {}, setTimeout() {}, clearTimeout() {}, Date, Math, Number, String,
  });
  return { forms, fields, toast, calls, redirects, complete };
}

const submit = form => form.submit({ preventDefault() {} });

test('commands serialize, rotate all tokens and acknowledge without reload', async () => {
  const page = consolePage();
  const first = submit(page.forms[0]);
  assert.equal(page.forms[0].button.disabled, true);
  assert.equal(page.forms[1].button.disabled, true);
  await submit(page.forms[1]);
  assert.equal(page.calls.length, 1);
  assert.equal(page.calls[0].url, '/commandercody/');
  assert.equal(page.calls[0].options.headers.Accept, 'application/json');
  page.complete();
  await first;
  assert.equal(page.toast.textContent, 'Order queued.');
  assert.equal(page.toast.className, 'success');
  assert.deepEqual(page.redirects, []);
  assert.equal(page.forms[0].button.disabled, false);
  assert.deepEqual(page.fields.csrf_name.map(f => f.value), ['fresh-name', 'fresh-name']);
  assert.deepEqual(page.fields.csrf_value.map(f => f.value), ['fresh-value', 'fresh-value']);
  assert.deepEqual(page.fields.post_token.map(f => f.value), ['fresh-post', 'fresh-post']);
  await submit(page.forms[0]);
  assert.equal(page.calls.length, 2, 'A completed intentional tap may be repeated');
});

test('cancelling a power command never sends a request', async () => {
  const page = consolePage({ confirm: false });
  await submit(page.forms[1]);
  assert.equal(page.calls.length, 0);
});

test('network uncertainty shows an error and never retries', async () => {
  const page = consolePage({ fail: true });
  const request = submit(page.forms[0]);
  page.complete();
  await request;
  assert.equal(page.calls.length, 1);
  assert.match(page.toast.textContent, /Confirmation unavailable/);
  assert.deepEqual(page.redirects, []);
});

test('stale requests rotate tokens but require a new user action', async () => {
  const page = consolePage({ status: 409 });
  const request = submit(page.forms[0]);
  page.complete();
  await request;
  assert.equal(page.calls.length, 1);
  assert.equal(page.fields.post_token[0].value, 'fresh-post');
  assert.equal(page.toast.textContent, 'Rejected.');
  assert.equal(page.forms[0].button.disabled, false);
});

test('expired MFA returns to the challenge after the pending response', async () => {
  const page = consolePage({ status: 401 });
  const request = submit(page.forms[0]);
  assert.deepEqual(page.redirects, []);
  page.complete();
  await request;
  assert.deepEqual(page.redirects, ['/commandercody/']);
  assert.equal(page.forms[0].button.disabled, true);
});
