const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = name => fs.readFileSync(path.join(__dirname, '../../mediawiki/extensions/CentralAuth/modules', name), 'utf8');

function run({ named = false, hint = true, edited = false, data = {}, recent = false }) {
  const config = { wgUserName: named ? 'Example' : null, wgNozomiAutoLogin: hint, wgArticlePath: '/w/$1' };
  const hooks = new Map();
  const calls = [];
  const jq = () => ({ html() {}, addClass() {} });
  jq.getJSON = () => ({ then: cb => cb(data) });
  const sandbox = {
    mw: {
      config: { get: key => config[key] ?? null },
      hook: key => ({ add: cb => hooks.set(key, cb), fire: () => hooks.get(key)?.() }),
      loader: { load: url => calls.push(url.split('&_=')[0]), using: (_, cb) => cb() },
    },
    require: () => ({ startURL: '/w/Special:CentralAutoLogin/start?type=script&usesul3=1' }),
    localStorage: { getItem: () => Date.now() + 86400000 },
    sessionStorage: { getItem: () => recent ? Date.now() + 10000 : null, setItem() {} },
    location: { href: 'https://test.nozomi.wiki/', reload: () => calls.push('refresh') },
    document: { addEventListener: (_, cb) => { if (edited) cb(); }, querySelector: () => null },
    URL, $: jq,
  };
  vm.runInNewContext(source('ext.centralauth.centralautologin.js'), sandbox);
  if (calls.length) vm.runInNewContext(source('inline/autologin.js'), sandbox);
  return calls;
}

test('named users skip checks and the stock anonymous cache still works outside Nozomi', () => {
  assert.deepEqual(run({ named: true }), []);
  assert.deepEqual(run({ hint: null }), []);
});
test('a fresh hint overrides the anonymous cache and refreshes only on local success', () => {
  const start = '/w/Special:CentralAutoLogin/start?type=script&usesul3=1';
  const data = { toolslist: 'Example' };
  assert.deepEqual(run({}), [start]);
  assert.deepEqual(run({ data }), [start, 'refresh']);
  assert.deepEqual(run({ data, edited: true }), [start]);
  assert.deepEqual(run({ data, recent: true }), [start]);
});
