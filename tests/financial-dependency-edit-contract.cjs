'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const read=p=>fs.readFileSync(path.join(__dirname,'..',p),'utf8');
const ui=read('frontend/assets/operations.js'),api=read('backend/public/index.php'),
  service=read('backend/src/Domain/FinancialDependencyReview.php'),
  domain=read('backend/src/Domain/DomainService.php'),
  html=read('frontend/index.html'),
  migration=read('database/migrations/0174_financial_dependency_change_audit.sql');
new Function(ui);
assert.match(api,/\/api\/v1\/finance\/dependency-preview/);
assert.match(api,/FinancialDependencyReview::preview/);
assert.match(domain,/FinancialDependencyReview::authorizeSave/);
assert.match(domain,/FinancialDependencyReview::recordApproval/);
assert.match(service,/hash_equals\(\$review\['previewFingerprint'\]/);
assert.match(service,/FINANCIAL_DEPENDENCY_CONFIRMATION_REQUIRED/);
assert.match(service,/FINANCIAL_DEPENDENCY_WORKFLOW_REQUIRED/);
assert.match(service,/financial_dependency_change_audit/);
assert.match(service,/Authorization::requireAgencyAccess/);
assert.match(ui,/confirmFinancialDependencyReview/);
assert.match(ui,/dependencyReason/);
assert.match(ui,/confirmDependencyImpact:true/);
assert.match(ui,/finance\/dependency-preview/);
assert.match(html,/financial-dependency-review\.css\?v=__BUILD_ID__/);
assert.match(migration,/financial_dependency_change_audit/);
console.log('Financial dependency-aware edit contract passed');
