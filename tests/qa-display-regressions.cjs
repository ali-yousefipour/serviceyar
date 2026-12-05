'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');
const src=fs.readFileSync('frontend/assets/operations.js','utf8');
const line=src.split(/\r?\n/).find(s=>s.trimStart().startsWith('const detailValue=f=>'));
assert.ok(line);
const context={key:'students',r:{fee_source:'taxi',school_id:2088,score:4.5,annual_months:8.5},detailSchool:{name:'مدرسه آزمون'},
 val:(r,f)=>r[f.replace(/[A-Z]/g,c=>'_'+c.toLowerCase())],
 fieldOptions:()=>[['taxi','تعرفه تاکسیرانی']],percent:v=>Number(v).toLocaleString('fa-IR',{maximumFractionDigits:3})};
vm.runInNewContext(line+';this.detailValue=detailValue;',context);
assert.equal(context.detailValue('feeSource'),'تعرفه تاکسیرانی');
assert.equal(context.detailValue('schoolId'),'مدرسه آزمون');
assert.equal(context.detailValue('score'),'۴٫۵');
assert.equal(context.detailValue('annualMonths'),'۸٫۵ ماه');
console.log('Student details preserve named references, tariff source and fractional scores');
