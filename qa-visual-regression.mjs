import fs from 'node:fs'
import path from 'node:path'
import { chromium } from 'playwright'

const BASE_URL = (process.env.QA_BASE_URL || 'http://managehosting.local').replace(/\/+$/, '')
const CHROME_PATH = process.env.QA_CHROME_PATH || chromium.executablePath()
const ADMIN_EMAIL = process.env.QA_ADMIN_EMAIL || 'admin@localhost.com'
const ADMIN_PASSWORD = process.env.QA_ADMIN_PASSWORD || 'Admin@123'
const VIEWPORTS = [1440, 768, 390]
const HEIGHT = 900
const RUN_ID = new Date().toISOString().replace(/[:.]/g, '-')
const OUT_DIR = path.resolve('storage/qa-visual-regression')

const GUEST_PAGES = [
  { id: 'client-login', label: 'Client login', url: '/', role: 'guest', dark: true },
  { id: 'staff-login', label: 'Staff login', url: '/login', role: 'guest' },
  { id: 'register', label: 'Register', url: '/register', role: 'guest' },
  { id: 'forgot-password', label: 'Forgot password', url: '/forgot-password', role: 'guest' },
]

const ADMIN_PAGES = [
  { id: 'admin-dashboard', label: 'Admin dashboard', url: '/admin/dashboard', role: 'admin', dark: true },
  { id: 'admin-customers', label: 'Admin customers', url: '/admin/customers', role: 'admin' },
  { id: 'admin-orders', label: 'Admin orders', url: '/admin/orders', role: 'admin' },
  { id: 'admin-settings', label: 'Admin settings', url: '/admin/settings', role: 'admin' },
]

const checks = []
const screenshots = []

function absoluteUrl(url) {
  return new URL(url, `${BASE_URL}/`).href
}

async function openPage(context, theme) {
  const page = await context.newPage()
  const errors = { consoleErrors: [], pageErrors: [], httpErrors: [] }

  page.on('console', (msg) => {
    if (msg.type() === 'error') errors.consoleErrors.push(msg.text())
  })
  page.on('pageerror', (err) => errors.pageErrors.push(err.message))
  page.on('response', (res) => {
    if (res.status() >= 400) errors.httpErrors.push({ status: res.status(), url: res.url() })
  })

  await page.addInitScript((value) => {
    try {
      localStorage.setItem('adminlte.colorMode', value)
    } catch (e) {
      // Storage can be blocked; the cookie below carries the preference.
    }
    document.addEventListener('adminlte:charts-ready', () => {
      window.__qaChartsReady = true
    })
  }, theme)
  await context.addCookies([{ name: 'mh_theme', value: theme, url: BASE_URL }])

  return { page, errors }
}

async function waitForAppReady(page) {
  try {
    await page.waitForFunction(() => {
      if (document.readyState === 'loading') return false
      if (!document.documentElement.hasAttribute('data-bs-theme')) return false

      const charts = document.querySelectorAll('[data-apexchart]')
      if (Array.from(charts).some((el) => !el.apexChart)) return false

      const grids = document.querySelectorAll('table[data-grid-resizable]')
      if (Array.from(grids).some((table) =>
        !table.hasAttribute('data-grid-ready') && !table.classList.contains('grid-resizable'))) return false

      return true
    }, null, { timeout: 8000 })
    return null
  } catch (err) {
    const state = await page.evaluate(() => {
      const charts = Array.from(document.querySelectorAll('[data-apexchart]'))
      const grids = Array.from(document.querySelectorAll('table[data-grid-resizable]'))
      return {
        chartsTotal: charts.length,
        chartsReady: charts.filter((el) => el.apexChart).length,
        event: !!window.__qaChartsReady,
        gridsTotal: grids.length,
        gridsReady: grids.filter((table) =>
          table.hasAttribute('data-grid-ready') || table.classList.contains('grid-resizable')).length,
        theme: document.documentElement.getAttribute('data-bs-theme'),
        readyState: document.readyState,
      }
    }).catch(() => null)
    if (!state) return `readiness timeout: diagnostic unavailable (${err.message})`
    return `readiness timeout: charts ${state.chartsReady}/${state.chartsTotal} rendered (event=${state.event ? 1 : 0}); grids ${state.gridsReady}/${state.gridsTotal} ready; theme=${state.theme || 'missing'}; readyState=${state.readyState}`
  }
}

async function loadPage(context, url, width, theme) {
  const { page, errors } = await openPage(context, theme)
  await page.setViewportSize({ width, height: HEIGHT })
  await page.goto(absoluteUrl(url), { waitUntil: 'domcontentloaded', timeout: 60000 })
  await page.waitForLoadState('load', { timeout: 15000 }).catch(() => {})
  const readyError = await waitForAppReady(page)
  return { page, errors, readyError }
}

async function metrics(page) {
  return page.evaluate(() => ({
    innerWidth: window.innerWidth,
    scrollWidth: document.documentElement.scrollWidth,
    bodyScrollWidth: document.body.scrollWidth,
    theme: document.documentElement.getAttribute('data-bs-theme'),
  }))
}

const SCREENSHOT_NAME = /^(.+)-(\d{4}-\d{2}-\d{2}T\d{2}-\d{2}-\d{2}-\d{3}Z)\.png$/
const KEEP_RUN_IDS = 3

function pruneOldScreenshots() {
  try {
    const byRun = new Map()
    for (const entry of fs.readdirSync(OUT_DIR, { withFileTypes: true })) {
      if (!entry.isFile()) continue
      const match = SCREENSHOT_NAME.exec(entry.name)
      if (!match) continue
      const runId = match[2]
      if (!byRun.has(runId)) byRun.set(runId, [])
      byRun.get(runId).push(entry.name)
    }

    const runIds = [...new Set([RUN_ID, ...byRun.keys()])].sort().reverse()
    const keep = new Set(runIds.slice(0, KEEP_RUN_IDS))
    for (const runId of runIds) {
      if (keep.has(runId)) continue
      for (const name of byRun.get(runId)) {
        fs.unlinkSync(path.join(OUT_DIR, name))
      }
    }
  } catch (err) {
    console.warn(`QA visual regression: screenshot pruning skipped (${err.message})`)
  }
}

async function capture(page, id) {
  const file = path.join(OUT_DIR, `${id}-${RUN_ID}.png`)
  await page.screenshot({ path: file, fullPage: true })
  screenshots.push(file)
  return path.relative(process.cwd(), file).replace(/\\/g, '/')
}

function finishCheck(check) {
  if (check.httpErrors?.length) check.failures.push(`http errors: ${check.httpErrors.length}`)
  if (check.consoleErrors?.length) check.failures.push(`console errors: ${check.consoleErrors.length}`)
  if (check.pageErrors?.length) check.failures.push(`page errors: ${check.pageErrors.length}`)
  if (check.readinessError) check.failures.push(check.readinessError)
  check.passed = check.failures.length === 0
  checks.push(check)
  return check
}

async function runPageCheck(context, pageDef, width) {
  const id = `${pageDef.id}-${width}-light`
  const check = {
    id,
    page: pageDef.label,
    url: pageDef.url,
    role: pageDef.role,
    viewport: width,
    theme: 'light',
    failures: [],
  }

  let page
  try {
    const loaded = await loadPage(context, pageDef.url, width, 'light')
    page = loaded.page
    check.readinessError = loaded.readyError
    check.consoleErrors = loaded.errors.consoleErrors
    check.pageErrors = loaded.errors.pageErrors
    check.httpErrors = loaded.errors.httpErrors
    check.finalUrl = page.url()

    Object.assign(check, await metrics(page))
    check.overflowPassed = check.scrollWidth <= check.innerWidth
    if (!check.overflowPassed) {
      check.failures.push(`horizontal overflow: scrollWidth ${check.scrollWidth} > innerWidth ${check.innerWidth}`)
    }

    check.screenshot = await capture(page, id)
  } catch (err) {
    check.failures.push(`execution error: ${err.message}`)
  } finally {
    if (page) await page.close().catch(() => {})
  }

  return finishCheck(check)
}

async function toggleToDark(page, check) {
  const before = await page.evaluate(() => document.documentElement.getAttribute('data-bs-theme'))
  if (before === 'dark') {
    if (!check.themeToggle) check.themeToggle = { before, after: before }
    return
  }

  if (check.role === 'admin') {
    await page.locator('#bd-theme').click()
    await page.locator('button[data-bs-theme-value="dark"]').click()
  } else {
    await page.locator('.theme-switch__btn[data-bs-theme-value="dark"]').click()
  }
  await page.waitForFunction(
    () => document.documentElement.getAttribute('data-bs-theme') === 'dark',
    null,
    { timeout: 5000 }
  ).catch(() => {})
  const after = await page.evaluate(() => document.documentElement.getAttribute('data-bs-theme'))
  check.themeToggle = { before, after }
  if (after !== 'dark' || before === after) {
    check.failures.push(`theme toggle failed: data-bs-theme ${before} -> ${after}`)
  }
}

async function runDarkCheck(context, pageDef, width = 1440) {
  const id = `${pageDef.id}-${width}-dark`
  const check = {
    id,
    page: pageDef.label,
    url: pageDef.url,
    role: pageDef.role,
    viewport: width,
    theme: 'dark',
    failures: [],
  }

  let page
  try {
    const loaded = await loadPage(context, pageDef.url, width, 'light')
    page = loaded.page
    check.readinessError = loaded.readyError
    check.consoleErrors = loaded.errors.consoleErrors
    check.pageErrors = loaded.errors.pageErrors
    check.httpErrors = loaded.errors.httpErrors
    check.finalUrl = page.url()

    await toggleToDark(page, check)

    Object.assign(check, await metrics(page))
    check.overflowPassed = check.scrollWidth <= check.innerWidth
    if (!check.overflowPassed) {
      check.failures.push(`horizontal overflow in dark mode: scrollWidth ${check.scrollWidth} > innerWidth ${check.innerWidth}`)
    }

    check.screenshot = await capture(page, id)
  } catch (err) {
    check.failures.push(`execution error: ${err.message}`)
  } finally {
    if (page) await page.close().catch(() => {})
  }

  return finishCheck(check)
}

async function runInteractionCheck(context, definition, width = 1440, theme = 'light') {
  const { id: baseId, label, url, interact } = definition
  const id = `${baseId}-${width}-${theme}`
  const check = {
    id,
    page: label,
    url,
    role: 'admin',
    viewport: width,
    theme,
    failures: [],
  }

  let page
  try {
    const loaded = await loadPage(context, url, width, 'light')
    page = loaded.page
    check.readinessError = loaded.readyError
    check.consoleErrors = loaded.errors.consoleErrors
    check.pageErrors = loaded.errors.pageErrors
    check.httpErrors = loaded.errors.httpErrors

    if (theme === 'dark') await toggleToDark(page, check)

    await interact(page, check)

    const postInteractionError = await waitForAppReady(page)
    if (postInteractionError) {
      check.readinessError = check.readinessError
        ? `${check.readinessError}; ${postInteractionError}`
        : postInteractionError
    }
    if (theme === 'dark') await toggleToDark(page, check)
    check.finalUrl = page.url()

    const finalMetrics = await metrics(page)
    Object.assign(check, finalMetrics)
    check.overflowPassed = check.scrollWidth <= check.innerWidth
    if (!check.overflowPassed) {
      check.failures.push(`horizontal overflow: scrollWidth ${check.scrollWidth} > innerWidth ${check.innerWidth}`)
    }
    if (theme === 'dark' && finalMetrics.theme !== 'dark') {
      check.failures.push(`dark theme lost before capture: data-bs-theme ${finalMetrics.theme ?? 'missing'}`)
    }

    check.screenshot = await capture(page, id)
  } catch (err) {
    check.failures.push(`execution error: ${err.message}`)
  } finally {
    if (page) await page.close().catch(() => {})
  }

  return finishCheck(check)
}

async function adminCustomersFilter(page, check) {
  const rows = page.locator('table[data-grid-key] tbody tr')
  check.rowsBefore = await rows.count()

  await page.fill('input[name="search"]', 'qa-no-such-customer-zz9')
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30000 }).catch(() => {}),
    page.locator('form.grid-toolbar').getByRole('button', { name: 'Filter', exact: true }).click(),
  ])
  await page.waitForURL((url) => url.searchParams.has('search'), { timeout: 15000 }).catch(() => {})

  check.rowsAfter = await rows.count()
  check.emptyState = await page.locator('.mh-empty-state').count()

  if (!new URL(page.url()).searchParams.has('search')) {
    check.failures.push('filter did not produce a search query parameter')
  }
  if (check.rowsAfter === check.rowsBefore && check.emptyState === 0) {
    check.failures.push(`filter changed neither rows (${check.rowsBefore} -> ${check.rowsAfter}) nor empty state`)
  }
}

async function adminSettingsTab(page, check) {
  const tabs = page.locator('#settings-tabs-nav [role="tab"]')
  check.tabCount = await tabs.count()
  if (check.tabCount < 2) {
    check.failures.push(`expected at least 2 settings tabs, found ${check.tabCount}`)
    return
  }

  const target = tabs.nth(1)
  const targetId = await target.getAttribute('id')
  const targetControls = await target.getAttribute('aria-controls')
  check.targetTab = {
    id: targetId,
    controls: targetControls,
    label: (await target.innerText()).trim(),
    selectedBefore: await target.getAttribute('aria-selected'),
  }

  // Never click #save-all-btn: only the tab button is activated.
  await target.click()
  const activated = await page.waitForFunction(({ id, controls }) => {
    const tab = document.getElementById(id)
    const pane = document.getElementById(controls)
    return tab?.getAttribute('aria-selected') === 'true'
      && !!pane && pane.classList.contains('show') && pane.classList.contains('active')
  }, { id: targetId, controls: targetControls }, { timeout: 5000 }).then(() => true).catch(() => false)

  check.targetState = {
    activated,
    selectedAfter: await target.getAttribute('aria-selected'),
    paneClasses: await page.locator(`[id="${targetControls}"]`).getAttribute('class'),
    paneVisible: await page.locator(`[id="${targetControls}"]`).isVisible(),
  }

  if (check.targetState.selectedAfter !== 'true') {
    check.failures.push(`second tab aria-selected is ${check.targetState.selectedAfter}, expected true`)
  }
  if (!activated || !check.targetState.paneVisible || !check.targetState.paneClasses?.includes('active')) {
    check.failures.push(`target pane not active/visible (activated=${activated}, classes=${check.targetState.paneClasses}, visible=${check.targetState.paneVisible})`)
  }
}

async function login(context) {
  const check = {
    id: 'admin-login',
    page: 'Admin login',
    url: '/login',
    role: 'admin',
    viewport: 1440,
    theme: 'light',
    failures: [],
  }

  let page
  try {
    const loaded = await loadPage(context, '/login', 1440, 'light')
    page = loaded.page
    check.readinessError = loaded.readyError
    check.consoleErrors = loaded.errors.consoleErrors
    check.pageErrors = loaded.errors.pageErrors
    check.httpErrors = loaded.errors.httpErrors

    await page.fill('#email', ADMIN_EMAIL)
    await page.fill('#password', ADMIN_PASSWORD)
    if (await page.locator('#math_captcha').count()) {
      const label = await page.locator('label[for="math_captcha"]').innerText()
      const match = label.match(/(\d+)\s*([+-])\s*(\d+)/)
      if (match) {
        const a = Number(match[1])
        const b = Number(match[3])
        await page.fill('#math_captcha', String(match[2] === '+' ? a + b : a - b))
      }
    }

    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded', timeout: 30000 }).catch(() => {}),
      page.locator('form button[type="submit"]').first().click(),
    ])
    await page.waitForURL('**/admin/dashboard', { timeout: 15000 }).catch(() => {})
    check.finalUrl = page.url()
    if (!check.finalUrl.includes('/admin/dashboard')) {
      check.failures.push(`login did not reach admin dashboard (landed on ${check.finalUrl})`)
    }
  } catch (err) {
    check.failures.push(`execution error: ${err.message}`)
  } finally {
    if (page) await page.close().catch(() => {})
  }

  return finishCheck(check)
}

function md(value) {
  return String(value ?? '').replace(/\|/g, '\\|').replace(/\r?\n/g, ' ')
}

function writeReport(summary) {
  fs.mkdirSync(OUT_DIR, { recursive: true })

  const report = {
    generatedAt: new Date().toISOString(),
    runId: RUN_ID,
    baseURL: BASE_URL,
    chromePath: CHROME_PATH,
    viewports: VIEWPORTS,
    summary,
    checks,
    screenshots,
  }
  fs.writeFileSync(path.join(OUT_DIR, 'report.json'), `${JSON.stringify(report, null, 2)}\n`)

  const rows = checks.map((check) => {
    const result = check.passed ? 'PASS' : `FAIL — ${md(check.failures.join('; '))}`
    return `| ${md(check.id)} | ${md(check.viewport)} | ${md(check.theme)} | ${md(check.innerWidth)} | ${md(check.scrollWidth)} | ${md(check.bodyScrollWidth)} | ${check.consoleErrors?.length ?? 0} | ${check.pageErrors?.length ?? 0} | ${check.httpErrors?.length ?? 0} | ${result} |`
  })

  const markdown = [
    '# QA visual regression',
    '',
    `- Run: ${report.generatedAt}`,
    `- Base URL: ${BASE_URL}`,
    `- Chrome: ${CHROME_PATH}`,
    `- Viewports: ${VIEWPORTS.join(', ')}`,
    `- Summary: **${summary.total} total, ${summary.passed} passed, ${summary.failed} failed**`,
    '',
    '| Check | Width | Theme | innerWidth | scrollWidth | bodyScrollWidth | Console errors | Page errors | HTTP 4xx/5xx | Result |',
    '| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |',
    ...rows,
    '',
    '## Screenshots',
    '',
    ...screenshots.map((file) => `- \`${path.relative(process.cwd(), file).replace(/\\/g, '/')}\``),
    '',
  ].join('\n')

  fs.writeFileSync(path.join(OUT_DIR, 'REPORT.md'), markdown)
  return {
    json: path.join(OUT_DIR, 'report.json'),
    md: path.join(OUT_DIR, 'REPORT.md'),
  }
}

async function main() {
  fs.mkdirSync(OUT_DIR, { recursive: true })
  pruneOldScreenshots()
  const browser = await chromium.launch({
    executablePath: CHROME_PATH,
    headless: true,
    args: ['--no-sandbox'],
  })

  try {
    // QA-only header: suppresses Laravel Boost's double-injected browser logger
    // (duplicate $wire/logger copies and their pageerrors). App code is untouched.
    const qaHeaders = { 'x-livewire-navigate': '1' }
    const guestContext = await browser.newContext({ extraHTTPHeaders: qaHeaders })
    const adminContext = await browser.newContext({ extraHTTPHeaders: qaHeaders })

    for (const pageDef of GUEST_PAGES) {
      for (const width of VIEWPORTS) {
        await runPageCheck(guestContext, pageDef, width)
      }
    }

    const auth = await login(adminContext)
    for (const pageDef of ADMIN_PAGES) {
      for (const width of VIEWPORTS) {
        await runPageCheck(adminContext, pageDef, width)
      }
    }

    await runDarkCheck(guestContext, GUEST_PAGES.find((page) => page.id === 'client-login'))
    await runDarkCheck(guestContext, GUEST_PAGES.find((page) => page.id === 'client-login'), 390)
    await runDarkCheck(adminContext, ADMIN_PAGES.find((page) => page.id === 'admin-dashboard'))
    await runDarkCheck(adminContext, ADMIN_PAGES.find((page) => page.id === 'admin-dashboard'), 390)

    const scheduledDarkIds = new Set(checks.map((check) => check.id))
    for (const pageDef of ADMIN_PAGES) {
      for (const width of [768, 390]) {
        if (scheduledDarkIds.has(`${pageDef.id}-${width}-dark`)) continue
        await runDarkCheck(adminContext, pageDef, width)
      }
    }

    await runInteractionCheck(adminContext, {
      id: 'admin-customers-filter',
      label: 'Admin customers filter',
      url: '/admin/customers',
      interact: adminCustomersFilter,
    })
    await runInteractionCheck(adminContext, {
      id: 'admin-customers-filter',
      label: 'Admin customers filter',
      url: '/admin/customers',
      interact: adminCustomersFilter,
    }, 768, 'light')
    await runInteractionCheck(adminContext, {
      id: 'admin-customers-filter',
      label: 'Admin customers filter',
      url: '/admin/customers',
      interact: adminCustomersFilter,
    }, 390, 'dark')
    await runInteractionCheck(adminContext, {
      id: 'admin-settings-tab',
      label: 'Admin settings tab',
      url: '/admin/settings',
      interact: adminSettingsTab,
    })
    await runInteractionCheck(adminContext, {
      id: 'admin-settings-tab',
      label: 'Admin settings tab',
      url: '/admin/settings',
      interact: adminSettingsTab,
    }, 768, 'light')
    await runInteractionCheck(adminContext, {
      id: 'admin-settings-tab',
      label: 'Admin settings tab',
      url: '/admin/settings',
      interact: adminSettingsTab,
    }, 390, 'dark')

    if (!auth.passed) {
      for (const check of checks) {
        if (check.role === 'admin' && check.id !== 'admin-login' && check.passed) {
          check.passed = false
          check.failures.push('skipped: admin login failed')
        }
      }
    }

    await guestContext.close()
    await adminContext.close()
  } finally {
    await browser.close()
  }

  const failed = checks.filter((check) => !check.passed)
  const summary = { total: checks.length, passed: checks.length - failed.length, failed: failed.length }
  const paths = writeReport(summary)

  console.log(`QA visual regression: TOTAL ${summary.total} | PASSED ${summary.passed} | FAILED ${summary.failed}`)
  for (const check of failed) {
    console.log(`  FAIL ${check.id}: ${check.failures.join('; ')}`)
  }
  console.log(`Report: ${paths.json}`)
  console.log(`Report: ${paths.md}`)
  console.log(`Screenshots: ${OUT_DIR}`)

  if (summary.failed > 0) process.exitCode = 1
}

main().catch((err) => {
  console.error(`QA visual regression aborted: ${err.stack || err.message}`)
  process.exitCode = 1
})
