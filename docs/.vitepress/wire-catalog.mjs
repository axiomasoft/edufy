import { readFileSync, readdirSync } from 'node:fs'
import { dirname, join, relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('../../', import.meta.url))
const contracts = join(root, 'contracts')
const repository = 'https://github.com/axiomasoft/edufy/blob/main/'
const marker = '<!-- wire-contract-catalog -->'

function directories(path) {
  return readdirSync(path, { withFileTypes: true })
    .filter(entry => entry.isDirectory())
    .map(entry => entry.name)
    .sort()
}

function readJson(file) {
  return JSON.parse(readFileSync(file, 'utf8'))
}

function source(label, file) {
  const path = relative(root, file).split('/').map(encodeURIComponent).join('/')
  return `[${label}](${repository}${path})`
}

function consumers(services, kind, id) {
  const matches = services.filter(service => service.consumes[kind].includes(id))
  return matches.map(service => service.id).join(', ') || 'None declared'
}

function operationRows(registry, services) {
  const { operations } = readJson(registry)
  return [...operations].sort((left, right) => left.id.localeCompare(right.id)).map(op => {
    const request = source(`\`${op.id}\``, resolve(dirname(registry), op.request))
    const endpoint = `\`${op.method} ${op.path}\``
    return `| ${request} | ${endpoint} | ${op.kind} | ${op.status} | ${consumers(services, 'http', op.id)} |`
  })
}

function eventRows(directory, services) {
  const rows = []
  for (const name of directories(directory)) {
    const eventDirectory = join(directory, name)
    for (const file of readdirSync(eventDirectory).filter(file => /^v\d+\.schema\.json$/.test(file)).sort()) {
      const schemaFile = join(eventDirectory, file)
      const { properties } = readJson(schemaFile)
      const id = properties.name.const
      const schema = source(`\`${id}\``, schemaFile)
      rows.push(`| ${schema} | ${properties.version.const} | ${consumers(services, 'events', id)} |`)
    }
  }
  return rows
}

function inventory() {
  const apps = join(root, 'apps')
  const services = directories(apps).map(id => readJson(join(apps, id, 'service.json')))
  const sections = []
  let operations = 0
  let events = 0
  for (const owner of services.filter(service => service.kind === 'owner')) {
    const directory = join(contracts, owner.id)
    const heading = owner.id === 'ai' ? 'AI' : owner.id[0].toUpperCase() + owner.id.slice(1)
    sections.push(`## ${heading}`, '')
    const http = join(directory, 'http')
    for (const version of directories(http)) {
      const registry = join(http, version, 'operations.json')
      const rows = operationRows(registry, services)
      operations += rows.length
      sections.push(`### Operations ${version}`, '', source('Operation registry', registry), '',
        '| Request schema | Endpoint | Kind | Declared status | Consumers |',
        '| --- | --- | --- | --- | --- |', ...rows, '')
    }
    const rows = directories(directory).includes('events') ? eventRows(join(directory, 'events'), services) : []
    if (rows.length) {
      events += rows.length
      sections.push('### Events', '', '| Event schema | Version | Consumers |', '| --- | --- | --- |', ...rows, '')
    }
  }
  return [`The registries contain **${operations} HTTP operations** and **${events} event schemas**.`, '', ...sections].join('\n')
}

export function wireCatalog(markdown) {
  markdown.core.ruler.before('normalize', 'wire-catalog', state => {
    if (state.src.includes(marker)) {
      state.src = state.src.replace(marker, inventory())
    }
  })
}
