import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const rootDir = path.resolve(__dirname, '..');
const pkg = JSON.parse(fs.readFileSync(path.join(rootDir, 'package.json'), 'utf8'));
const version = pkg.version || '1.0.0';

const distRoot = path.join(rootDir, 'dist');
const stageDir = path.join(distRoot, 'snapsay');
const zipPath = path.join(distRoot, `snapsay-${version}.zip`);

const copyEntries = [
  'snapsay.php',
  'uninstall.php',
  'readme.txt',
  'LICENSE',
  'composer.json',
  'composer.lock',
  'includes',
  'templates',
  'languages',
  'build',
];

function copyRecursive(src, dest) {
  const stat = fs.statSync(src);
  if (stat.isDirectory()) {
    fs.mkdirSync(dest, { recursive: true });
    for (const entry of fs.readdirSync(src)) {
      if (entry === '.vite' || entry === '.DS_Store') {
        continue;
      }
      copyRecursive(path.join(src, entry), path.join(dest, entry));
    }
    return;
  }
  fs.mkdirSync(path.dirname(dest), { recursive: true });
  fs.copyFileSync(src, dest);
}

console.log(`Building clean WordPress.org release package for snapsay ${version}...`);

// 1. Clean staging directory.
fs.rmSync(stageDir, { recursive: true, force: true });
fs.rmSync(zipPath, { force: true });
fs.mkdirSync(stageDir, { recursive: true });

// 2. Copy production files only (never node_modules, tests, dev configs, or dotfiles).
for (const entry of copyEntries) {
  const src = path.join(rootDir, entry);
  if (fs.existsSync(src)) {
    copyRecursive(src, path.join(stageDir, entry));
  }
}

// 3. Install production-only Composer dependencies into staged vendor/.
const composerBin = process.platform === 'win32' ? 'composer.bat' : 'composer';
execFileSync(
  composerBin,
  ['install', '--no-dev', '--optimize-autoloader', '--classmap-authoritative', '--no-interaction', '--no-progress'],
  { cwd: stageDir, stdio: 'inherit', shell: process.platform === 'win32' },
);

// Keep composer.json (required by WordPress.org Plugin Check when vendor/ is bundled); remove lock & non-runtime docs.
fs.rmSync(path.join(stageDir, 'composer.lock'), { force: true });
for (const docFile of ['AGENTS.md', 'CLAUDE.md']) {
  fs.rmSync(path.join(stageDir, 'vendor', 'woocommerce', 'action-scheduler', docFile), { force: true });
}

// 4. Create distributable ZIP archive.
if (process.platform === 'win32') {
  execFileSync(
    'powershell',
    [
      '-NoProfile',
      '-Command',
      `Compress-Archive -Path '${stageDir}' -DestinationPath '${zipPath}' -Force`,
    ],
    { stdio: 'inherit' },
  );
} else {
  execFileSync('zip', ['-rq', zipPath, 'snapsay'], { cwd: distRoot, stdio: 'inherit' });
}

const zipSizeKb = (fs.statSync(zipPath).size / 1024).toFixed(1);
console.log(`Created ${zipPath} (${zipSizeKb} KB)`);
