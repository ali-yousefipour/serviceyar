'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const vm=require('node:vm');

const source=fs.readFileSync('frontend/assets/operations.js','utf8');
const dateLine=source.split(/\r?\n/).find(line=>line.startsWith('const dateText='));
assert.ok(dateLine,'shared date formatter exists');
const context={persianDigits:value=>String(value??'').replace(/[0-9]/g,d=>'۰۱۲۳۴۵۶۷۸۹'[Number(d)])};
vm.runInNewContext(dateLine+';this.dateText=dateText;',context);

const rendered=context.dateText('2026-03-21');
assert.match(rendered,/۱۴۰۵/,'Gregorian API dates render with the Solar Hijri year');
assert.doesNotMatch(rendered,/2026|03|21/,'visible date digits are Persian and the Gregorian date is hidden');
assert.equal(context.dateText('1405-01-02'),'۱۴۰۵/۰۱/۰۲','already-Jalali dates retain their calendar and use Persian digits');
assert.equal(context.dateText(null),'—','missing dates stay distinct from a real date');

assert.match(source,/const yearDisplay=\(\)=>persianDigits\(year\(\)\)/,'academic years have a Persian display formatter');
assert.match(source,/label\.textContent='ماه'/,'payroll month title does not append the calendar name');
assert.match(source,/yearLabel\.textContent='سال'/,'payroll year title does not append the calendar name');
assert.match(source,/value="'\+persianDigits\(jy\)\+'"/,'payroll year input displays Persian numerals');
assert.match(source,/Number\(ServiceYarDates\.digits\(\$\('jalaliYear'\)\.value\)\)/,'Persian year input is normalized before calendar calculations');
assert.doesNotMatch(source,/aria-label="تاریخ (?:شروع|پایان) صدور به شمسی"|تاریخ سررسید شمسی/,'date titles do not repeat the calendar name');
assert.match(source,/تاریخ شروع صدور/,'invoice date filters keep distinct accessible start labels');
const assistantCss=fs.readFileSync('frontend/guide/assistant-widget.css','utf8');
assert.match(assistantCss,/\.sy-assistant-launcher\{[^}]*bottom:max\(76px,calc\(env\(safe-area-inset-bottom\)/,'mobile assistant launcher clears bottom actions');
console.log('Shared UI dates, payroll years and labels use Persian Solar Hijri display.');
