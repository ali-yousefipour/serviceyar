'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const policy=fs.readFileSync('backend/src/Domain/PayrollDatedTariffPolicy.php','utf8');
const operations=fs.readFileSync('backend/src/Domain/OperationsService.php','utf8');

assert.match(policy,/public static function reconcile\(PDO \$pdo,int \$uid,int \$aid,\?string \$effectiveFrom=null\)/);
assert.match(policy,/if\(\$effectiveFrom!==null&&!OperationsService::validDate\(\$effectiveFrom\)\)/);
assert.match(policy,/if\(\$effectiveFrom!==null\)\{\$periodSql\.=' AND period_to>=\?'\;\$periodParams\[\]=\$effectiveFrom\;\}/);
assert.equal((operations.match(/self::reconcileAssignmentPayroll\(\$p,\$uid,\$aid,\$effectiveFrom\)/g)||[]).length,2);
assert.match(operations,/private static function reconcileAssignmentPayroll\(PDO \$pdo,int \$user,int \$agency,\?string \$effectiveFrom\):\?array[\s\S]*?PayrollDatedTariffPolicy::reconcile\(\$pdo,\$user,\$agency,\$effectiveFrom\)/);
console.log('Dated payroll reconciliation skips periods ending before the effective date: OK');
