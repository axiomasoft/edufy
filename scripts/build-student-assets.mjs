import { execFileSync } from 'node:child_process'
import { cp, mkdir, mkdtempDisposable } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('../', import.meta.url))
if (process.argv.length !== 3) throw new Error('Expected the new Student Vite output directory')
const destination = resolve(process.argv[2])
await using scratch = await mkdtempDisposable(join(tmpdir(), 'edufy-student-vite-'))
const app = 'apps/student'
await mkdir(join(scratch.path, app), { recursive: true })
for (const path of ['package.json', 'package-lock.json', app + '/vite.config.js', app + '/resources']) {
  await cp(join(root, path), join(scratch.path, path), { recursive: true })
}
const options = { cwd: scratch.path, stdio: 'inherit', env: { ...process.env, ASSET_URL: '' } }
execFileSync('npm', ['ci', '--ignore-scripts', '--include=dev', '--no-audit', '--no-fund'], options)
execFileSync('npm', ['run', 'build', '--', '--config', app + '/vite.config.js'], options)

await mkdir(dirname(destination), { recursive: true })
await mkdir(destination)
await cp(join(scratch.path, app, 'public/build'), destination, { recursive: true })
