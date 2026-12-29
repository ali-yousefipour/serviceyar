const fs = require('node:fs');
const assert = require('node:assert/strict');

const source = fs.readFileSync('backend/src/Domain/MonthlyStatements.php', 'utf8');
const start = source.indexOf('$membershipSource=$hasHistory?\'');
const end = source.indexOf("':'service_students';", start);
assert.ok(start >= 0 && end > start, 'period-scoped membership query is present');
const query = source.slice(start, end);

assert.match(query, /FROM service_students ss\s+WHERE NOT EXISTS\s*\(/,
  'legacy memberships without dated history remain eligible');
assert.match(query, /dated\.service_id=ss\.service_id AND dated\.student_id=ss\.student_id/,
  'the presence of dated history is checked for the exact student and service');
assert.match(query, /OR EXISTS\s*\([\s\S]*?period\.effective_from<=:histto_current[\s\S]*?period\.effective_to>=:histfrom_current/,
  'dated current memberships must overlap the requested month');
assert.match(query, /SELECT service_id,student_id FROM service_assignment_effective_dates\s+WHERE agency_id=:histagency_history AND effective_from<=:histto_history\s+AND \(effective_to IS NULL OR effective_to>=:histfrom_history\)/,
  'historical memberships overlapping the month remain reportable');

console.log('Monthly statement membership period contract passed.');
