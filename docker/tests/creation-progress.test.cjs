const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname,
  '../../mediawiki/extensions/SkyWikiMagic/resources/creationProgress.js'), 'utf8');

function run(supported = true) {
  const status = {};
  const timers = new Map();
  const events = {};
  const navigation = [];
  const config = { wgSkyWikiCreationDestination: 'https://new.example', wgSkyWikiCreationEvents: '/events' };
  class EventSource {
    static CLOSED = 2;
    constructor(url) {
      assert.equal(url, '/events');
      events.source = this;
    }
    addEventListener(name, listener) { events[name] = listener; }
    close() { this.readyState = EventSource.CLOSED; }
  }
  const window = {
    EventSource: supported ? EventSource : undefined,
    setTimeout(fn, ms) { timers.set(ms, fn); return ms; },
    clearTimeout(ms) { timers.delete(ms); },
    location: { replace: url => navigation.push(url), reload: () => navigation.push('refresh') },
  };
  vm.runInNewContext(source, {
    window, EventSource: window.EventSource,
    document: { getElementById: id => id === 'skywiki-creation-status' ? status : null },
    mw: { config: { get: key => config[key] }, msg: key => key },
  });
  return { events, timers, navigation, status };
}

test('waits for readiness, then redirects without a link', () => {
  const { events, timers, navigation, status } = run();
  timers.get(30000)();
  assert.equal(status.textContent, 'createnewwiki-progress-delayed');
  assert.deepEqual(navigation, []);
  events.ready();
  assert.deepEqual(navigation, ['https://new.example']);
  assert.equal(timers.size, 0);
});

test('expired tickets stop without redirecting or refreshing', () => {
  const { events, timers, navigation, status } = run();
  events.expired();
  assert.equal(status.textContent, 'createnewwiki-progress-unavailable');
  assert.equal(timers.size, 0);
  assert.deepEqual(navigation, []);
});

test('refreshes after five seconds only for missing or permanently closed streams', () => {
  const missing = run(false);
  missing.timers.get(5000)();
  assert.deepEqual(missing.navigation, ['refresh']);
  const { events, timers, navigation } = run();
  events.error();
  assert.equal(timers.has(5000), false);
  events.source.close();
  events.error();
  timers.get(5000)();
  assert.deepEqual(navigation, ['refresh']);
});
