// Check the published routes, including pages discovered by VitePress outside the intended sections.
export function checkNavigation({ pages, site }) {
  const routes = new Set(pages.map(page => '/' + page.replace(/(^|\/)index\.md$/, '$1').replace(/\.md$/, '')))
  const menu = new Set(['/'])
  function visit(items, section) {
    for (const item of items) {
      if (item.link) {
        if (!item.link.startsWith(section)) {
          throw new Error('Sidebar for ' + section + ' contains a page from another section: ' + item.link)
        }
        if (menu.has(item.link)) throw new Error('Duplicate sidebar entry: ' + item.link)
        menu.add(item.link)
      }
      if (item.items) visit(item.items, section)
    }
  }
  for (const section of site.themeConfig.nav) {
    if (!routes.has(section.link)) throw new Error('Top navigation points to a missing page: ' + section.link)
    const sidebar = site.themeConfig.sidebar[section.link]
    if (!sidebar) throw new Error('Missing section sidebar: ' + section.link)
    visit(sidebar, section.link)
  }
  for (const path of pages) {
    if (!path.split('/').every(part => /^[a-z][a-z0-9-]*(\.md)?$/.test(part))) {
      throw new Error('Documentation paths must use lowercase English slugs: ' + path)
    }
  }
  for (const route of routes) {
    if (!menu.has(route)) throw new Error('Page missing from the section sidebar: ' + route)
  }
  for (const link of menu) {
    if (!routes.has(link)) throw new Error('Sidebar points to a missing page: ' + link)
  }
}
