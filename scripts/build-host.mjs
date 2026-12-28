// Builds the static frontend, adds the PHP backend and admin panel, and zips
// the result for upload to a shared host (public_html).
import { spawnSync } from 'node:child_process'
import { cpSync, existsSync, readdirSync, rmSync, statSync, utimesSync } from 'node:fs'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('..', import.meta.url))
const out = fileURLToPath(new URL('../dist-host', import.meta.url))
const host = fileURLToPath(new URL('../host', import.meta.url))
const zip = fileURLToPath(new URL('../hesamkanban-host.zip', import.meta.url))

function run(cmd, args, opts = {}) {
  const r = spawnSync(cmd, args, { cwd: root, stdio: 'inherit', ...opts })
  if (r.status !== 0) process.exit(r.status ?? 1)
}

// 1. Frontend (React + Vite) as plain static files.
const viteBin = fileURLToPath(new URL('../node_modules/vite/bin/vite.js', import.meta.url))
run(process.execPath, [viteBin, 'build', '--config', 'vite.host.config.ts'])

// 2. PHP API, admin panel, .htaccess and the empty data/ folder.
cpSync(host, out, { recursive: true, force: true })

// Zip needs timestamps after 1980; some checked-out files carry 1970.
function touch(dir) {
  const now = new Date()
  for (const entry of readdirSync(dir, { withFileTypes: true })) {
    const path = join(dir, entry.name)
    if (entry.isDirectory()) touch(path)
    if (statSync(path).mtimeMs < 315532800000) utimesSync(path, now, now)
  }
}
touch(out)

// 3. Zip the contents of dist-host/ so they can be extracted in public_html.
if (existsSync(zip)) rmSync(zip, { force: true })
if (process.platform === 'win32') {
  const ps = [
    "$ErrorActionPreference='Stop'",
    `$src=(Resolve-Path '${out}').Path`,
    `$items=Get-ChildItem -LiteralPath $src -Force | ForEach-Object { $_.FullName }`,
    `Compress-Archive -Path $items -DestinationPath '${zip}' -Force`,
  ].join('; ')
  run('powershell.exe', ['-NoProfile', '-ExecutionPolicy', 'Bypass', '-Command', ps])
} else {
  run('zip', ['-qr', zip, '.'], { cwd: out })
}

console.log('\nHost build ready:')
console.log('  folder: dist-host/')
console.log('  zip:    hesamkanban-host.zip')
