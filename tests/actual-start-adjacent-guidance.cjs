const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('frontend/assets/operations.js', 'utf8');
const begin = source.indexOf('function actualStartAdjacentPriorPeriod(');
const end = source.indexOf('\nasync function actualServiceStartReview(', begin);
assert.ok(begin >= 0 && end > begin, 'The adjacent-period helper is available to the review UI.');
const helper = source.slice(begin, end);
const context = { module: { exports: {} } };
vm.runInNewContext(`${helper}\nmodule.exports=actualStartAdjacentPriorPeriod;`, context);
const find = context.module.exports;

const current = { service_id: 7, effective_from: '2026-11-23' };
const previous = { service_id: 7, effective_from: '2026-09-23', effective_to: '2026-11-22' };
const conflicts = [{ period: previous }];

assert.equal(find(current, conflicts, '2026-09-23').period, previous,
  'An earlier date already covered by the immediately preceding period is explained.');
assert.equal(find(current, [{ period: { ...previous, service_id: 8 } }], '2026-09-23'), null,
  'A different service is not described as an adjacent period of the selected service.');
assert.equal(find({ ...current, effective_from: '2026-11-24' }, conflicts, '2026-09-23'), null,
  'A gap between periods is not described as continuous service.');
assert.equal(find(current, conflicts, '2026-11-23'), null,
  'A proposed date outside the previous period does not trigger the guidance.');
assert.match(source, /نیازی به عقب‌بردن شروع دوره فعلی نیست/,
  'The review explains that the date is already recorded and why changing it would overlap.');

console.log('Adjacent same-service periods are clearly explained without loosening overlap blocks.');
