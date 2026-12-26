import { defineConfig, type DefaultTheme } from 'vitepress'
import { checkNavigation } from './navigation.mjs'
import { wireCatalog } from './wire-catalog.mjs'

const sections = [
  { text: 'Product', link: '/product/' },
  { text: 'Architecture', link: '/architecture/' },
  { text: 'Development', link: '/development/' },
  { text: 'Operations', link: '/operations/' },
  { text: 'AI', link: '/ai/' },
]

function group(text: string, directory: string, pages: [string, string][]): DefaultTheme.SidebarItem {
  return {
    text,
    collapsed: false,
    items: pages.map(([text, slug]) => ({ text, link: directory + slug })),
  }
}

export default defineConfig({
  lang: 'en-US',
  buildEnd: checkNavigation,
  // MiniSearch assigns document IDs in insertion order. Keep release artifact hashes reproducible.
  buildConcurrency: process.env.VITEPRESS_PRIVATE_DOCS === '1' ? 1 : undefined,
  router: { prefetchLinks: process.env.VITEPRESS_PRIVATE_DOCS !== '1' },
  title: 'Edufy',
  description: 'School workflows, service architecture and engineering guides.',
  base: process.env.VITEPRESS_BASE || '/',
  markdown: {
    config: md => md.use(wireCatalog),
  },
  themeConfig: {
    privateDocumentation: process.env.VITEPRESS_PRIVATE_DOCS === '1',
    nav: sections,
    search: { provider: 'local' },
    outline: [2, 3],
    sidebar: {
      '/product/': [
        { text: 'Product overview', link: '/product/' },
        group('Learning', '/product/learning/', [
          ['Student workspace', 'workspace'],
          ['Text and voice sessions', 'text-and-voice'],
          ['Learning materials', 'materials'],
        ]),
        group('School operations', '/product/school/', [
          ['Enrollment and transfers', 'enrollment'],
          ['Teaching and assessment', 'teaching'],
          ['Student record changes', 'student-record-changes'],
          ['Clubs and staff vetting', 'clubs'],
          ['Reports and oversight', 'reporting'],
        ]),
        group('Community and commerce', '/product/services/', [
          ['Community and moderation', 'community'],
          ['Complaints and appeals', 'complaints-and-appeals'],
          ['Ministry oversight', 'ministry-oversight'],
          ['Marketplace and billing', 'commerce'],
        ]),
        { text: 'Glossary', link: '/product/glossary' },
        { text: 'Access and privacy', link: '/product/access-and-privacy' },
      ],
      '/architecture/': [
        { text: 'Architecture overview', link: '/architecture/' },
        group('Services', '/architecture/services/', [
          ['Service ownership', 'ownership'],
          ['Application runtime', 'runtime'],
        ]),
        group('Integration', '/architecture/integration/', [
          ['HTTP operations', 'http'],
          ['Identity and scope', 'identity-and-scope'],
          ['Event delivery', 'events'],
        ]),
        group('Data', '/architecture/data/', [
          ['Storage and isolation', 'storage'],
          ['Platform catalogs', 'platform'],
        ]),
        group('Decisions', '/architecture/decisions/', [
          ['Service applications', 'service-applications'],
          ['Service cells', 'service-cells'],
          ['AI runtime ownership', 'ai-runtime'],
          ['School process ownership', 'school-processes'],
        ]),
        group('Reference', '/architecture/reference/', [
          ['Service manifest', 'service-manifest'],
          ['Module registry', 'module-map'],
          ['Wire catalog', 'wire-catalog'],
          ['Package integrations', 'integrations'],
          ['Package integrations matrix', 'package-integrations-matrix'],
          ['File transfer and binding', 'file-transfer'],
          ['Education data terminology', 'education-data'],
        ]),
      ],
      '/development/': [
        { text: 'Developer guide', link: '/development/' },
        group('Workspace', '/development/workspace/', [
          ['Local setup', 'setup'],
          ['Local environment', 'local-environment'],
          ['Changing a module', 'module-changes'],
          ['Maintaining the documentation', 'documentation'],
        ]),
        group('Testing', '/development/testing/', [
          ['Test suites', 'suites'],
          ['Continuous integration', 'continuous-integration'],
        ]),
        { text: 'CI pipeline', link: '/development/ci' },
      ],
      '/operations/': [
        { text: 'Operations overview', link: '/operations/' },
        group('Releases', '/operations/releases/', [
          ['Image admission', 'admission'],
          ['Production environment and secrets', 'environment'],
          ['Deployment', 'deployment'],
        ]),
        { text: 'PostgreSQL 16 to 19 upgrade', link: '/operations/pg16-to-pg19-upgrade-runbook' },
        group('Runbooks', '/operations/runbooks/', [
          ['First administrator and school', 'bootstrap'],
          ['Runtime signals', 'runtime-signals'],
          ['Database access', 'database-access'],
          ['Recover file storage after PITR', 'files-recovery'],
          ['Health and recovery', 'health-and-recovery'],
        ]),
      ],
      '/ai/': [
        { text: 'AI overview', link: '/ai/' },
        group('Working with agents', '/ai/working-with-agents/', [
          ['Build a module context pack', 'module-context'],
          ['Trace and verify a change', 'change-workflow'],
        ]),
        group('Application', '/ai/application/', [
          ['Agent runs and approval', 'run-lifecycle'],
          ['Paid execution', 'paid-execution'],
          ['Privacy lifecycle', 'privacy-lifecycle'],
          ['Tutoring and safety', 'tutoring-and-safety'],
          ['Integration boundaries', 'integration-boundaries'],
          ['Evaluate AI behavior', 'evaluation'],
        ]),
      ],
    },
  },
})
