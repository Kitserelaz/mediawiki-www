const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = name => fs.readFileSync(path.join(__dirname, '../../mediawiki/extensions/CentralAuth/modules', name), 'utf8');

// Old HTML can outlive a deploy. Even with the previous "hinted" flag,
// CentralAuth must not force a client-side page refresh.
function run({ named = false, cachedAnon = false, data = {} }) {
  const config = { wgUserName: named ? 'Example' : null, wgNozomiAutoLogin: true, wgArticlePath: '/w/$1' };
  const calls = [];
  const jq = () => ({ html() {}, addClass() {} });
  jq.getJSON = () => ({ then: cb => cb(data) });
  const sandbox = {
    mw: {
      config: { get: key => config[key] ?? null },
      hook: key => ({ fire: () => calls.push(key) }),
      loader: { load: url => calls.push(url), using: (_, cb) => cb() },
    },
    require: () => ({ startURL: '/w/Special:CentralAutoLogin/start?type=script&usesul3=1' }),
    localStorage: { getItem: () => cachedAnon ? Date.now() + 86400000 : null },
    location: { href: 'https://test.nozomi.wiki/', reload: () => assert.fail('unexpected refresh') },
    document: { cookie: '' },
    URL, $: jq,
  };
  vm.runInNewContext(source('ext.centralauth.centralautologin.js'), sandbox);
  if (calls.length) vm.runInNewContext(source('inline/autologin.js'), sandbox);
  return calls;
}

test('stock CentralAuth skips signed-in and cached anonymous sessions', () => {
  assert.deepEqual(run({ named: true }), []);
  assert.deepEqual(run({ cachedAnon: true }), []);
});
test('old HTML cannot trigger a Nozomi refresh on a background login', () => {
  assert.deepEqual(run({ data: { toolslist: 'Example' } }), [
    '/w/Special:CentralAutoLogin/start?type=script&usesul3=1', 'centralauth-p-personal-reset',
  ]);
});
