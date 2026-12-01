#!/usr/bin/env node
// Static check: no page-local white foreground on a --bs-primary background.
// Paths resolve from the app root (two levels above this script), not cwd.

import { existsSync, readFileSync, readdirSync } from "node:fs";
import { dirname, join, relative, resolve, sep } from "node:path";
import { fileURLToPath } from "node:url";

const root = resolve(dirname(fileURLToPath(import.meta.url)), "..", "..");
const viewsRoot = join(root, "resources", "views");

const problems = [];
const fail = (message) => problems.push(message);

const primaryBg = /(?:^|[;{])\s*background(?:-color)?\s*:\s*var\(\s*--bs-primary\s*\)(?=\s|;|$)/i;
const whiteFg = /(?:^|[;{])\s*color\s*:\s*(?:var\(\s*--bs-white\s*\)|#(?:fff|ffffff)|white)(?=\s|;|$)/i;
const styleBlock = /<style\b[^>]*>([\s\S]*?)<\/style>/gi;

function lineAt(source, offset) {
  let line = 1;
  for (let i = 0; i < offset; i++) {
    if (source[i] === "\n") line++;
  }
  return line;
}

function bladeFiles(dir) {
  const found = [];
  if (!existsSync(dir)) return found;
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    if (entry.name === "vendor" && entry.isDirectory()) continue;
    const full = join(dir, entry.name);
    if (entry.isDirectory()) found.push(...bladeFiles(full));
    else if (entry.isFile() && entry.name.endsWith(".blade.php")) found.push(full);
  }
  return found;
}

if (!existsSync(viewsRoot)) {
  fail(`page-local contrast: missing views root ${viewsRoot}`);
} else {
  const files = bladeFiles(viewsRoot);
  for (const file of files) {
    const rel = relative(root, file).split(sep).join("/");
    const source = readFileSync(file, "utf8");
    for (const match of source.matchAll(styleBlock)) {
      const contentStart = match.index + match[0].indexOf(">") + 1;
      let cursor = 0;
      for (const block of match[1].split("}")) {
        const blockStart = cursor;
        cursor += block.length + 1;
        if (!primaryBg.test(block) || !whiteFg.test(block)) continue;
        const leading = block.search(/\S/);
        if (leading === -1) continue;
        const line = lineAt(source, contentStart + blockStart + leading);
        fail(`${rel}:${line}: page-local white foreground on --bs-primary background`);
      }
    }
  }
  if (problems.length === 0) {
    console.log(`page-local contrast: PASS (${files.length} views scanned)`);
    process.exit(0);
  }
}

for (const problem of problems) console.error(problem);
console.error(`page-local contrast: FAIL (${problems.length} violation(s))`);
process.exit(1);
