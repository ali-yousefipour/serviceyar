# Existing independent scenarios
- Exact gross, approved deduction components, net, overflow and final rounding: tests/payroll-gross-policy.php; tests/payroll-authorized-basis.php; tests/payroll-shadow-policy.php.
- Dated driver handover and gaps: tests/temporary-driver-segments.php; tests/effective-dated-financial-reconstruction.php.
- Vehicle class/rate effective dates: tests/vehicle-class-effective-dates.php; tests/service-finance-basis.php.
- Discount math, periods, quote and input: backend/tests/student_discount_*_test.php.
- Contract changes and billing: tests/school-service-contract-impact.php; tests/taxi-financial-integration.php; invoice-detail-adjustments and student-invoice-finance-consistency CJS contracts.
- Excel content, archive and localization: tests/xlsx-writer.php; tests/sepand-xlsx.php; tests/excel-localization.php.
Run the manifest via node scripts/test-financial. Static contracts complement runtime fixtures; they do not prove ledger persistence. tests/payroll-basis-db-integration.php and CI transport integration cover a disposable MariaDB database. Never claim these database tests ran when only fixture tests ran.
