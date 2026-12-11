const assert = require('node:assert/strict');
const { test } = require('node:test');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function maps() {
  const context = { window: {}, setTimeout, clearTimeout, AbortController };
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../dist/explore.js'), 'utf8'), context);
  return context.window.AqerExplore;
}

const bounds = south => ({ south, west: 44, north: south + 1, east: 45 });

test('viewport debounces bursts, aborts work on moves, and drops late delivery', async () => {
  const { viewportLoader } = maps();
  const started = [], applied = [], waiters = [];
  const loader = viewportLoader((range, page, signal) => new Promise(resolve => {
    started.push({ range, page, signal, resolve });
    waiters.shift()?.();
  }), { loading() {}, loaded: result => applied.push(result), failed: assert.fail }, 2);
  const next = () => new Promise(resolve => waiters.push(resolve));
  const first = next();
  for (let i = 0; i < 30; i++) loader.schedule(bounds(i));
  await first;
  assert.equal(started.length, 1);
  assert.equal(started[0].range.south, 29);
  loader.cancel();
  assert.equal(started[0].signal.aborted, true);
  const fresh = next();
  loader.schedule(bounds(30));
  await fresh;
  started[0].resolve('obsolete');
  started[1].resolve('current');
  await new Promise(resolve => setImmediate(resolve));
  assert.deepEqual(applied, ['current']);
  assert.equal(loader.schedule(bounds(30)), false);
  const more = next();
  loader.schedule(bounds(30), 2);
  await more;
  started[2].resolve('next page');
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(loader.schedule(bounds(30)), false);
  loader.cancel();
});

test('the viewport wraps the date line and clusters listings on the visible world copy', () => {
  const { viewportBounds, clusterViewport } = maps();
  const result = viewportBounds({
    getWest: () => 178, getEast: () => 188, getSouth: () => 14.121234, getNorth: () => 15.109876,
  });
  assert.deepEqual({ ...result }, { west: 178, east: -172, south: 14.12123, north: 15.10988 });
  const items = [{ location: [15, 179.95] }, { location: [15, -179.95] }, { location: [17, -176] }];
  const project = ([lat, lon]) => ({ x: (lon - 179) * 30, y: (lat - 15) * 30 });
  const groups = [...clusterViewport(items, project, 180, 11)];
  assert.equal(groups.length, 2);
  assert.equal(groups[0].items.length, 2);
  assert.ok(groups[0].points[1][1] > 180);
  assert.equal([...clusterViewport(items, project, 180, 18)].length, 3);
});
