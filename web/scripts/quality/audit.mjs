#!/usr/bin/env node
/**
 * Security problems published about the npm packages in package-lock.json. CI runs it beside `composer audit`, which does
 * the same for PHP.
 *
 *   node scripts/quality/audit.mjs
 *
 * A high or critical one fails the push, smaller ones are only shown. One that can't be helped yet is accepted in
 * package.json, by its GHSA number and with the reason:  "audit": { "ignore": { "GHSA-…": "why it doesn't touch us" } }
 *
 * When npm's list can't be asked, the check says so and lets the push through: a fault of theirs says nothing about ours.
 */
import { spawnSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

const accepted = JSON.parse(readFileSync('package.json', 'utf8')).audit?.ignore ?? {};
const { stdout } = spawnSync('npm', ['audit', '--package-lock-only', '--json'], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
let report = null;

try {
    report = JSON.parse(stdout);
} catch {
    // Not an answer; said below.
}

if (!report?.auditReportVersion) {
    console.log(`npm: the list of security problems couldn't be asked, so its packages weren't checked this time. ${report?.message ?? ''}`);
    process.exit(0);
}

const problems = new Map();

for (const [name, { via }] of Object.entries(report.vulnerabilities)) {
    for (const problem of via.filter((cause) => typeof cause === 'object')) {
        problems.set(problem.url, { name, id: problem.url.split('/').pop(), ...problem });
    }
}

const isSerious = ({ severity }) => !['info', 'low', 'moderate'].includes(severity);
const line = ({ name, range, severity, title, url }) => `  ${name} ${range} (${severity}): ${title} ${url}`;
const open = [...problems.values()].filter(({ id }) => !(id in accepted));
const serious = open.filter(isSerious);
const smaller = open.filter((problem) => !isSerious(problem));
const known = [...problems.values()].filter(({ id }) => id in accepted);
const past = Object.keys(accepted).filter((id) => !known.some((problem) => problem.id === id));

console.log(`npm: ${report.metadata.dependencies.total} packages, ${problems.size} published security problems.`);

if (smaller.length > 0) {
    console.log(`Smaller ones:\n${smaller.map(line).join('\n')}`);
}

if (known.length > 0) {
    console.log(`Accepted in package.json:\n${known.map((problem) => `${line(problem)}\n    because: ${accepted[problem.id]}`).join('\n')}`);
}

if (past.length > 0) {
    console.log(`Accepted in package.json and no longer there, so take them out: ${past.join(', ')}`);
}

if (serious.length > 0) {
    console.error(`\n${serious.length} serious one(s). Update the packages (npm update), or accept them in package.json with the reason:`);
    console.error(serious.map(line).join('\n'));
    process.exit(1);
}
