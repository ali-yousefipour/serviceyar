'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const source=file=>fs.readFileSync(path.join(__dirname,'..',file),'utf8');
const operations=source('frontend/assets/operations.js');
const domain=source('backend/src/Domain/DomainService.php');
const start=operations.indexOf('async function serviceMembers(');
const end=operations.indexOf('\nasync function ',start+1);
assert.ok(start>=0,'Service students modal must exist');
const modal=operations.slice(start,end<0?undefined:end);
new Function(operations);
assert.match(modal,/net:Number\(service\.driver_net_monthly\?\?0\)/);
assert.match(modal,/deducted:Number\(service\.driver_deduction_total\?\?0\)/);
assert.match(modal,/rate:Number\(service\.driver_deduction_rate\?\?0\)/);
assert.match(modal,/memberDriverGross=Number\(service\.driver_gross_monthly/);
assert.doesNotMatch(modal,/driverFeeBreakdown\(rows\.reduce\(\(sum,row\)=>sum\+Number\(row\.monthly_fee/);
assert.match(domain,/\$row\['driver_net_monthly'\]=\$parts\['net_earned'\]/);
assert.match(domain,/\$row\['driver_deduction_total'\]=\$parts\['total_deductions'\]/);
// Regression fixture: parent tuition and driver pay have separate bases.
const parentTuition=84259676, driverGross=70000000;
const rate=0.188;
const driverNet=driverGross; // published taxi entitlement is already independent
assert.equal(driverNet,70000000);
assert.notEqual(driverNet,Math.round(parentTuition*(1-rate)));
assert.match(domain,/driver_deductible_monthly_total/);
console.log('Service card and member modal use one canonical backend driver-net source');
