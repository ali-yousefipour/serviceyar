const fs = require("node:fs");
const path = require("node:path");
const cp = require("node:child_process");
const root = path.resolve(__dirname, "..");
process.chdir(root);
function run(cmd, args) {
  const r = cp.spawnSync(cmd, args, { stdio: "inherit", shell: false });
  if (r.error) throw r.error;
  if (r.status !== 0) throw new Error(`${cmd} exited ${r.status}`);
}
function git(args) {
  return cp.execFileSync("git", args, {
    encoding: "utf8",
    stdio: ["ignore", "pipe", "pipe"],
  });
}
function files(dir, suffix) {
  return fs.readdirSync(dir, { withFileTypes: true }).flatMap((e) => {
    const p = `${dir}/${e.name}`;
    return e.isDirectory() ? files(p, suffix) : p.endsWith(suffix) ? [p] : [];
  });
}
function tests(list) {
  for (const p of [...new Set(list)])
    run(p.endsWith(".php") ? "php" : process.execPath, [p]);
}
function changed(base) {
  const tracked = base
    ? git(["diff", "--name-only", "-z", `${base}...HEAD`]) +
      git(["diff", "--name-only", "-z", "HEAD"])
    : git(["diff", "--name-only", "-z", "HEAD"]);
  return [
    ...new Set(
      (tracked + git(["ls-files", "--others", "--exclude-standard", "-z"]))
        .split("\0")
        .filter(Boolean),
    ),
  ];
}
function migrationReport(base) {
  const crypto = require("node:crypto");
  const reviews = JSON.parse(
    fs.readFileSync("scripts/migration-reviews.json", "utf8"),
  );
  const all = files("database/migrations", ".sql");
  const seen = new Set();
  for (const p of all) {
    const m = path.basename(p).match(/^(\d{4})_.+\.sql$/);
    if (!m || seen.has(m[1]))
      throw new Error(`Invalid/duplicate migration number: ${p}`);
    seen.add(m[1]);
  }
  const selected = changed(base).filter((p) =>
    /^database\/migrations\/.*\.sql$/.test(p),
  );
  const report = selected.map((p) => {
    if (!fs.existsSync(p))
      return { file: p, deleted: true, reviewRequired: true };
    const sql = fs.readFileSync(p, "utf8");
    const risks = [
      ...sql.matchAll(
        /\b(DROP|TRUNCATE|DELETE|UPDATE|ALTER|INSERT|REPLACE)\b/gi,
      ),
    ].map((m) => m[1].toUpperCase());
    const digest = crypto
      .createHash("sha256")
      .update(sql.replace(/\r\n/g, "\n"))
      .digest("hex");
    const review = reviews[p];
    const reviewed =
      review?.sha256 === digest &&
      Boolean(review.review && review.evidence && review.validation);
    return { file: p, risks: [...new Set(risks)], reviewRequired: !reviewed };
  });
  fs.mkdirSync(".cache/devtools", { recursive: true });
  fs.writeFileSync(
    ".cache/devtools/migrations.json",
    JSON.stringify(report, null, 2),
  );
  console.log(
    `${all.length} migration names checked; ${selected.length} changed. Offline only; no SQL executed.`,
  );
  if (report.some((entry) => entry.reviewRequired))
    throw new Error(
      "Changed migrations require explicit isolated database review; see report.",
    );
}
const manifest = require("./test-manifest.json");
function selectTests(list) {
  const selected = list.filter(
    (p) =>
      /^(tests|backend\/tests)\/.+\.(php|cjs)$/.test(p) && fs.existsSync(p),
  );
  if (
    list.some(
      (p) =>
        /^(backend|frontend|database)\//.test(p) ||
        p === "scripts/test-manifest.json",
    )
  )
    selected.push(...manifest.financial, ...manifest.contracts);
  return [...new Set(selected)];
}
function summarizePlan(value, result = []) {
  if (!value || typeof value !== "object") return result;
  if (value.table_name)
    result.push({
      table: value.table_name,
      access: value.access_type || null,
      key: value.key || null,
      estimatedRows: value.rows_examined_per_scan ?? value.rows ?? null,
      fullScan: value.access_type === "ALL",
    });
  for (const child of Object.values(value))
    if (child && typeof child === "object") summarizePlan(child, result);
  return result;
}
function main(command, args) {
  if (command === "test-financial") return tests(manifest.financial);
  if (command === "verify-api-contracts") return tests(manifest.contracts);
  if (command === "check-migrations") return migrationReport(args[0]);
  if (command === "audit-sql") {
    if (args.length) {
      if (args.length !== 2 || args[0] !== "--plan")
        throw new Error("Usage: node scripts/audit-sql [--plan explain.json]");
      const summary = summarizePlan(
        JSON.parse(fs.readFileSync(args[1], "utf8")),
      );
      if (!summary.length)
        throw new Error("No table nodes in MySQL/MariaDB JSON plan");
      fs.mkdirSync(".cache/devtools", { recursive: true });
      fs.writeFileSync(
        ".cache/devtools/query-plan-summary.json",
        JSON.stringify(summary, null, 2),
      );
      console.log(
        `${summary.length} tables; ${summary.filter((t) => t.fullScan).length} full scans. Summary saved locally; no SQL executed.`,
      );
      return;
    }
    const inventory = files("database/migrations", ".sql").map((p) => ({
      file: p,
      statements: fs
        .readFileSync(p, "utf8")
        .split(";")
        .filter((s) => s.trim()).length,
    }));
    fs.mkdirSync(".cache/devtools", { recursive: true });
    fs.writeFileSync(
      ".cache/devtools/sql-inventory.json",
      JSON.stringify(inventory, null, 2),
    );
    console.log(
      `Offline SQL inventory: ${inventory.length} files; .cache/devtools/sql-inventory.json. No database connection; not a query-plan audit.`,
    );
    return;
  }
  if (command === "test-changed") {
    const list = changed(args[0]);
    const selected = selectTests(list);
    for (const p of list.filter((p) => p.endsWith(".php") && fs.existsSync(p)))
      run("php", ["-l", p]);
    for (const p of list.filter(
      (p) => /\.(js|cjs|mjs)$/.test(p) && fs.existsSync(p),
    ))
      run(process.execPath, ["--check", p]);
    tests(selected);
    console.log(
      `${list.length} changed paths; ${new Set(selected).size} focused tests.`,
    );
    return;
  }
  if (command === "check-quality") {
    run(process.execPath, ["scripts/build-user-guide.cjs", "--check", ...args]);
    run(process.execPath, ["scripts/validate-skills.cjs"]);
    run(process.execPath, ["scripts/devtools-selftest.cjs"]);
    run("git", ["diff", "--check"]);
    for (const p of files("backend", ".php").concat(files("tests", ".php")))
      run("php", ["-l", p]);
    for (const p of files("frontend/assets", ".js"))
      run(process.execPath, ["--check", p]);
    run("php", ["vendor/bin/phpstan", "analyse", "--no-progress"]);
    run("php", [
      "vendor/bin/php-cs-fixer",
      "fix",
      "--dry-run",
      "--diff",
      "--using-cache=no",
    ]);
    run(process.execPath, ["node_modules/eslint/bin/eslint.js", "scripts"]);
    run(process.execPath, [
      "node_modules/prettier/bin/prettier.cjs",
      "--check",
      "scripts",
    ]);
    main("check-migrations", args);
    main("test-financial", []);
    main("verify-api-contracts", []);
    return;
  }
  throw new Error(`Unknown command: ${command}`);
}
module.exports = { main, changed, selectTests, summarizePlan };
