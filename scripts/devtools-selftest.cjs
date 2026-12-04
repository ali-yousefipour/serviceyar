const assert = require("node:assert/strict");
const { selectTests, changed } = require("./devtools.cjs");
const manifest = require("./test-manifest.json");
assert.deepEqual(selectTests(["docs/FINANCIAL-RULES.md"]), []);
assert.deepEqual(selectTests(["tests/solar-date.cjs"]), [
  "tests/solar-date.cjs",
]);
assert.ok(
  selectTests(["backend/src/Domain/PayrollEngine.php"]).includes(
    "tests/payroll-gross-policy.php",
  ),
);
assert.ok(
  selectTests(["frontend/assets/app.js"]).includes(
    "tests/tenant-identifier-contract.cjs",
  ),
);
assert.ok(
  selectTests(["database/migrations/9999_test.sql"]).includes(
    "tests/payroll-gross-policy.php",
  ),
);
assert.ok(
  selectTests(["scripts/test-manifest.json"]).length >=
    manifest.financial.length,
);
assert.ok(!selectTests(["tests/deleted.php"]).includes("tests/deleted.php"));
assert.throws(
  () => changed("refs/heads/nonexistent-serviceyar-selftest"),
  /Command failed/,
);
console.log(
  "Changed-file routing: docs, direct tests, shared code, migrations, deleted files and invalid base verified.",
);

const { summarizePlan } = require("./devtools.cjs");
assert.deepEqual(
  summarizePlan({
    query_block: {
      nested_loop: [
        { table: { table_name: "fixture", access_type: "ALL", rows: 42 } },
      ],
    },
  }),
  [
    {
      table: "fixture",
      access: "ALL",
      key: null,
      estimatedRows: 42,
      fullScan: true,
    },
  ],
);
assert.deepEqual(
  summarizePlan({
    query_block: {
      table: {
        table_name: "indexed",
        access_type: "ref",
        key: "agency_id",
        rows_examined_per_scan: 2,
      },
    },
  }),
  [
    {
      table: "indexed",
      access: "ref",
      key: "agency_id",
      estimatedRows: 2,
      fullScan: false,
    },
  ],
);
assert.deepEqual(summarizePlan(null), []);
