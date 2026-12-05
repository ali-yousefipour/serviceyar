const fs = require("node:fs");
const assert = require("node:assert/strict");
const path = require("node:path");
const skills = fs.readdirSync(".agents/skills");
assert.equal(skills.length, 9);
for (const name of skills) {
  const dir = path.join(".agents/skills", name);
  const text = fs
    .readFileSync(path.join(dir, "SKILL.md"), "utf8")
    .replace(/\r\n/g, "\n");
  assert.match(
    text,
    new RegExp(`^---\\nname: ${name}\\ndescription: .+\\n---\\n`),
  );
  assert.ok(text.length < 2500, `${name}: entrypoint too large`);
  assert.ok(!text.includes("TODO"), `${name}: unfinished instructions`);
  for (const ref of text.matchAll(/references\/[a-z-]+\.md/g))
    assert.ok(fs.existsSync(path.join(dir, ref[0])));
}
assert.ok(fs.statSync("AGENTS.md").size < 2500);
const manifest = require("./test-manifest.json");
for (const list of Object.values(manifest)) {
  assert.equal(new Set(list).size, list.length);
  for (const p of list) assert.ok(fs.existsSync(p), p);
}
console.log(
  "Nine skills, references, AGENTS.md and executable test manifests validated.",
);
