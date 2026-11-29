// Build from the working tree's documentation and registries, including new, nonignored sources.
import { execFileSync } from 'node:child_process'
import { cp, lstat, mkdir, mkdtemp, realpath, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('../', import.meta.url))
const destination = process.argv[2]
if (!destination) throw new Error('Expected a new directory for the VitePress distribution')
const scratch = await mkdtemp(join(tmpdir(), 'edufy-private-docs-'))
try {
  const paths = execFileSync('git', [
    '-C', root, 'ls-files', '--cached', '--others', '--exclude-standard', '-z', '--',
    'docs/**/*.md', 'docs/*.md', 'docs/.vitepress/*.mts', 'docs/.vitepress/*.mjs',
    'docs/.vitepress/theme', 'docs/public', 'docs/package.json', 'docs/package-lock.json',
    'apps/*/service.json', 'contracts/**/*.json',
  ], { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 }).split('\0').filter(Boolean)
  for (const path of paths) {
    const source = resolve(root, path)
    const stat = await lstat(source).catch(error => {
      if (error.code !== 'ENOENT') throw error
      return null // Deleted from the working tree, but still present in the Git index.
    })
    if (!stat) continue
    if (!stat.isFile() || await realpath(source) !== source) throw new Error('Unsafe documentation input: ' + path)
    await mkdir(dirname(join(scratch, path)), { recursive: true })
    await cp(source, join(scratch, path))
  }
  const docs = join(scratch, 'docs')
  execFileSync('npm', ['ci', '--no-audit', '--no-fund'], { cwd: docs, stdio: 'inherit' })
  execFileSync('npm', ['run', 'build'], {
    cwd: docs,
    env: { ...process.env, VITEPRESS_BASE: '/documentation/', VITEPRESS_PRIVATE_DOCS: '1' },
    stdio: 'inherit',
  })
  await cp(join(docs, '.vitepress/dist'), destination, { recursive: true, force: false, errorOnExist: true })
} finally {
  await rm(scratch, { recursive: true, force: true })
}
