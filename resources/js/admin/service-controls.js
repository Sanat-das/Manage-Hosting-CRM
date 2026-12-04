/**
 * Service controls panel — the single driver for the Hosting "Service controls"
 * card. It replaces the old Hyper-V inline driver, the compute inline driver and
 * the generic module-action confirm strip with one self-guarding bundle module.
 *
 * Everything is configured from data-* attributes on [data-service-controls];
 * there are no per-module globals and no capability re-derivation. The console
 * gate is rendered server-side under @can('hosting.manage') and is deliberately
 * not touched here. Bootstrap is an ESM side-effect import in adminlte.js, so
 * window.bootstrap does not exist — confirmations are inline disclosures driven
 * by the data-api, never by bootstrap.Modal / window.bootstrap calls.
 *
 * Nothing touches the DOM at import time. The pure helpers below are exported
 * so a plain `node` can exercise them; every DOM call sits behind
 * initServiceControls(), which no-ops on any page without the panel.
 */

const ROOT_SELECTOR = '[data-service-controls]'

const POLL_INTERVAL_MS = 3000
const FIRST_POLL_DELAY_MS = 800
const RELOAD_DELAY_MS = 1500
const SUCCESS_ALERT_MS = 4000
const COPIED_FEEDBACK_MS = 1800
const CREDS_AUTOHIDE_MS = 5000

const MASKED_PASSWORD = '••••••••'
const RUNNING_REASON = 'An action is already running — please wait.'
const NO_CREDENTIALS_REASON = 'No Administrator credentials are stored for this VM.'
const CONFIRM_MISMATCH = 'Does not match — type the Host/Domain exactly as shown, or cancel.'
const COPIED_LABEL = 'Copied!'
const WORKING_LABEL = 'Working…'
const GENERIC_FAILURE = 'Failed to load credentials.'

/** Actions that open an inline [data-sc-view] instead of acting immediately. */
const VIEW_ACTIONS = new Set(['restart', 'delete', 'reset_password', 'credentials'])

// ---------------------------------------------------------------------------
// Pure helpers
// ---------------------------------------------------------------------------

/**
 * Normalise the vm-status response: some endpoints wrap the presenter payload
 * in { data: {...} }. Only a wrapper carrying vm/can is unwrapped, so a data
 * field that happens to hold something else is left alone.
 * @param {*} payload Parsed response body.
 * @returns {*} The presenter payload.
 */
export function unwrapPayload(payload) {
  if (!payload || typeof payload !== 'object') return payload
  const inner = payload.data
  if (inner && typeof inner === 'object' && (inner.vm || inner.can)) return inner
  return payload
}

/**
 * Append ?refresh=1 (or &refresh=1) to a status URL. An existing refresh flag
 * is replaced rather than duplicated.
 * @param {string} url Base URL.
 * @param {boolean} refresh Whether to add the refresh flag.
 * @returns {string} The URL to fetch.
 */
export function buildStatusUrl(url, refresh) {
  const base = String(url || '')
  if (!refresh) return base
  return base + (base.indexOf('?') === -1 ? '?' : '&') + 'refresh=1'
}

/**
 * Format a seconds counter as mm:ss.
 * @param {number|string} sec Raw seconds.
 * @returns {string} Zero-padded mm:ss.
 */
export function fmtElapsed(sec) {
  const value = Math.max(0, parseInt(sec, 10) || 0)
  const minutes = Math.floor(value / 60)
  const seconds = value % 60
  return (minutes < 10 ? '0' + minutes : '' + minutes) + ':' + (seconds < 10 ? '0' + seconds : '' + seconds)
}

/**
 * Presenter vm object -> pill label and Bootstrap theme token.
 * @param {object|null} vm The vm field of the status payload.
 * @returns {{label: string, theme: string}}
 */
export function vmStateLabel(vm) {
  if (!vm || typeof vm !== 'object') return { label: 'Unknown', theme: 'secondary' }
  if (vm.exists === false) return { label: 'Not created', theme: 'secondary' }
  const raw = vm.state == null ? '' : String(vm.state)
  const low = raw.toLowerCase().trim()
  if (low === 'running') return { label: 'Running', theme: 'success' }
  if (low === 'off') return { label: 'Off', theme: 'secondary' }
  if (low === 'saved') return { label: 'Saved', theme: 'warning' }
  if (raw) return { label: raw, theme: 'secondary' }
  return { label: 'Unknown', theme: 'secondary' }
}

/**
 * Exact Host/Domain match used to arm a typed confirmation.
 * @param {string} value What the operator typed.
 * @param {string} expected Host/Domain the controller validates against.
 * @returns {boolean}
 */
export function isConfirmMatch(value, expected) {
  return String(value == null ? '' : value).trim() === String(expected == null ? '' : expected)
}

// ---------------------------------------------------------------------------
// Bootstrap
// ---------------------------------------------------------------------------

/**
 * Wire every service-controls panel on the page. Safe with no panel present,
 * before or after DOMContentLoaded, and safe to call more than once.
 * @param {Document|Element} [scope] Where to search; the document by default.
 * @returns {void}
 */
export function initServiceControls(scope = document) {
  if (!scope || typeof scope.querySelectorAll !== 'function') return
  const roots = scope.matches && scope.matches(ROOT_SELECTOR)
    ? [scope]
    : Array.from(scope.querySelectorAll(ROOT_SELECTOR))
  roots.forEach((root) => initRoot(root))
}

function initRoot(root) {
  if (root.dataset.scReady === 'true') return
  root.dataset.scReady = 'true'

  const config = readConfig(root)
  const els = collectElements(root)
  createController(root, config, els).boot()
}

function readConfig(root) {
  const data = root.dataset
  const csrfMeta = document.querySelector('meta[name="csrf-token"]')
  return {
    statusUrl: data.statusUrl || '',
    actionUrl: data.actionUrl || '',
    credentialsUrl: data.credentialsUrl || '',
    moduleSlug: data.moduleSlug || '',
    confirmExpected: data.confirmExpected || '',
    csrf: (csrfMeta && csrfMeta.getAttribute('content')) || '',
  }
}

function collectElements(root) {
  const one = (selector) => root.querySelector(selector)
  return {
    statePill: one('[data-sc-state-pill]'),
    progress: one('[data-sc-progress]'),
    progressBar: one('[data-sc-progress-bar]'),
    progressLabel: one('[data-sc-progress-label]'),
    progressElapsed: one('[data-sc-progress-elapsed]'),
    progressMessage: one('[data-sc-progress-message]'),
    notice: one('[data-sc-notice]'),
    feedback: one('[data-sc-feedback]'),
    triggers: Array.from(root.querySelectorAll('[data-sc-action]')),
    forms: Array.from(root.querySelectorAll('[data-sc-form]')),
    views: Array.from(root.querySelectorAll('[data-sc-view]')),
    credsUsername: one('[data-sc-creds-username]'),
    credsPassword: one('[data-sc-creds-password]'),
    credsShow: one('[data-sc-creds-show]'),
    credsCopy: one('[data-sc-creds-copy]'),
    credsFeedback: one('[data-sc-creds-feedback]'),
    credsError: one('[data-sc-creds-error]'),
  }
}

// ---------------------------------------------------------------------------
// Controller — all mutable state lives in this closure, never on window
// ---------------------------------------------------------------------------

function createController(root, config, els) {
  let pollTimer = null
  let firstPollTimer = null
  let alertTimer = null
  let credsCopiedTimer = null
  let credsHideTimer = null
  let busy = false
  let sawRunning = false
  let lastStatus = null
  let credsStored = false
  let credsCached = null
  let credsVisible = false
  let open = null // { action, view, trigger, input, submit, form, feedback, label }

  function isReducedMotion() {
    return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches)
  }

  function reveal(el, shown) {
    if (!el) return
    el.hidden = !shown
    el.classList.toggle('d-none', !shown)
  }

  function setFeedback(kind, text) {
    const el = els.feedback
    if (!el) return
    el.textContent = text || ''
    if (text) el.setAttribute('data-sc-tone', kind || 'info')
    else el.removeAttribute('data-sc-tone')
    reveal(el, !!text)
  }

  function showAlert(kind, text) {
    if (alertTimer) {
      clearTimeout(alertTimer)
      alertTimer = null
    }
    setFeedback(kind, text)
    // Success messages are transient; errors stay until the next poll/action.
    if (text && kind === 'success' && !isReducedMotion()) {
      alertTimer = setTimeout(() => {
        alertTimer = null
        setFeedback('', '')
      }, SUCCESS_ALERT_MS)
    }
  }

  function setPill(vm) {
    const el = els.statePill
    if (!el) return
    const pill = vmStateLabel(vm)
    el.textContent = pill.label
    Array.from(el.classList).forEach((className) => {
      if (className.indexOf('text-bg-') === 0) el.classList.remove(className)
    })
    el.classList.add('text-bg-' + pill.theme)
    if (vm && vm.state != null) el.setAttribute('data-sc-state', String(vm.state).toLowerCase().trim())
    else el.removeAttribute('data-sc-state')
  }

  function setProgressValues(action) {
    if (els.progressLabel) els.progressLabel.textContent = action.stage_label || action.stage || 'Working…'
    if (els.progressBar) {
      const value = Math.max(0, Math.min(100, parseInt(action.progress, 10) || 0))
      els.progressBar.style.width = value + '%'
      els.progressBar.setAttribute('aria-valuenow', String(value))
    }
    if (els.progressElapsed) els.progressElapsed.textContent = fmtElapsed(action.elapsed || 0)
    if (els.progressMessage) els.progressMessage.textContent = action.message || ''
  }

  function setProgressShown(shown) {
    const el = els.progress
    if (!el) return
    reveal(el, shown)
    el.classList.toggle('is-open', shown)
    el.setAttribute('aria-hidden', shown ? 'false' : 'true')
  }

  function setTitle(button, text) {
    if (!button) return
    if (text) button.setAttribute('title', text)
    else button.removeAttribute('title')
  }

  function updateButtons(can, reasons, running) {
    els.triggers.forEach((button) => {
      const action = button.getAttribute('data-sc-action')
      if (!action) return
      if (action === 'retry') {
        button.disabled = busy
        return
      }
      if (action === 'credentials') {
        // No can key exists for credentials — its gate is credentials.stored.
        button.disabled = busy || running || !credsStored
        setTitle(button, busy ? RUNNING_REASON : (running ? RUNNING_REASON : (!credsStored ? NO_CREDENTIALS_REASON : '')))
        return
      }
      const canThis = !!can[action]
      const reason = String(reasons[action] || '')
      button.disabled = busy || running || !canThis
      setTitle(button, busy || running ? RUNNING_REASON : reason)
      if (reason) button.setAttribute('data-sc-reason', reason)
      else button.removeAttribute('data-sc-reason')
    })
  }

  function applyStatus(status) {
    if (!status || typeof status !== 'object') return
    lastStatus = status

    const action = status.action || null
    const vm = status.vm || null
    const can = status.can || {}
    const reasons = status.reasons || {}
    const running = !!(action && action.running)
    if (running) sawRunning = true

    setPill(vm)

    if (els.notice) {
      const notice = status.notice || null
      const text = notice && notice.text ? String(notice.text) : ''
      els.notice.textContent = text
      if (text) els.notice.setAttribute('data-sc-tone', notice.severity || 'info')
      else els.notice.removeAttribute('data-sc-tone')
      reveal(els.notice, !!text)
    }

    if (running) {
      setProgressShown(true)
      setProgressValues(action)
    } else if (!busy) {
      setProgressShown(false)
    }

    // The presenter always sends credentials; only trust it when present.
    if (status.credentials && typeof status.credentials === 'object') {
      credsStored = !!status.credentials.stored
    }

    updateButtons(can, reasons, running)
  }

  function handleTerminal(action) {
    stopPolling()
    if (action) {
      if (action.status === 'failed') {
        showAlert('error', action.error || action.message || 'Action failed.')
      } else if (action.status === 'completed') {
        const message = String(action.message || 'Done.')
        showAlert(message.toLowerCase().indexOf('failed to start') !== -1 ? 'warning' : 'success', message)
      }
    }
    if (sawRunning) setTimeout(() => location.reload(), RELOAD_DELAY_MS)
  }

  function stopPolling() {
    if (pollTimer) {
      clearInterval(pollTimer)
      pollTimer = null
    }
    if (firstPollTimer) {
      clearTimeout(firstPollTimer)
      firstPollTimer = null
    }
  }

  function startPolling() {
    stopPolling()
    sawRunning = true
    pollTimer = setInterval(pollOnce, POLL_INTERVAL_MS)
    firstPollTimer = setTimeout(pollOnce, FIRST_POLL_DELAY_MS)
  }

  function requestStatus(refresh, terminal) {
    return fetch(buildStatusUrl(config.statusUrl, refresh), {
      method: 'GET',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    }).then((res) => parseJsonResponse(res)).then((raw) => {
      const payload = unwrapPayload(raw)
      if (!payload || typeof payload !== 'object' || (!payload.vm && !payload.can)) {
        throw new Error('Empty status response')
      }
      applyStatus(payload)

      const action = payload.action || null
      const running = !!(action && action.running)
      if (running) {
        // Keep the loop alive; the next tick re-reads progress.
        return payload
      }
      if (terminal) handleTerminal(action)
      return payload
    })
  }

  function pollOnce() {
    // Transient poll failures never stop the loop — only a terminal action
    // state or an explicit navigation does that.
    return requestStatus(false, true).catch(() => undefined)
  }

  function refreshStatusOnce() {
    // Retry is a read-only refresh: terminal=false never runs handleTerminal,
    // so it cannot take the reload path. A running action restarts the loop.
    return requestStatus(true, false).then((payload) => {
      setFeedback('', '')
      if (payload && payload.action && payload.action.running) startPolling()
      return payload
    }).catch((err) => {
      showAlert('error', (err && err.message) ? err.message : 'Failed to refresh status.')
    })
  }

  function parseJsonResponse(res) {
    return res.text().then((text) => {
      let data = null
      try {
        data = JSON.parse(text)
      } catch (e) {
        data = null
      }
      if (!res.ok) {
        let msg = (data && (data.message || data.error)) || 'Request failed (' + res.status + ').'
        if (data && data.errors && typeof data.errors === 'object') {
          const first = Object.values(data.errors)[0]
          if (Array.isArray(first) && first[0]) msg = first[0]
        }
        throw new Error(msg)
      }
      if (!data) throw new Error('Empty response from server.')
      return data
    })
  }

  function setBusy(on) {
    busy = !!on
    updateButtons((lastStatus && lastStatus.can) || {}, (lastStatus && lastStatus.reasons) || {}, false)
  }

  function setSubmitBusy(state, on) {
    if (!state || !state.submit) return
    if (on) {
      if (!state.label) state.label = state.submit.textContent.trim()
      state.submit.disabled = true
      state.submit.textContent = WORKING_LABEL
    } else if (state.label) {
      state.submit.textContent = state.label
      state.submit.disabled = !isConfirmMatch(state.input ? state.input.value : '', config.confirmExpected)
    }
  }

  function handleActionResponse(action, data) {
    const ok = data.ok !== undefined ? !!data.ok : (data.success !== undefined ? !!data.success : true)
    if (!ok) {
      showAlert('error', data.message || data.error || 'Action failed.')
      busy = false
      setProgressShown(false)
      return
    }

    const message = data.message || data.msg || ''
    // Queued verb (202): stay on the progress strip and poll to completion.
    if (data.started) {
      busy = false
      closeView(false)
      setProgressShown(true)
      setProgressValues({ stage_label: message || WORKING_LABEL, progress: 4 })
      showAlert('success', message || WORKING_LABEL)
      startPolling()
      return
    }

    busy = false
    setProgressShown(false)
    showAlert('success', message || 'Done.')
    setTimeout(() => location.reload(), RELOAD_DELAY_MS)
  }

  function failAction(err) {
    const msg = (err && err.message) ? err.message : 'Network error.'
    showAlert('error', msg)
    busy = false
    setProgressShown(false)
    applyStatus(lastStatus)
  }

  function postAction(action, form, state) {
    if (busy) return
    busy = true
    setBusy(true)
    setSubmitBusy(state, true)
    setProgressShown(true)
    setProgressValues({ stage_label: WORKING_LABEL, progress: 4, message: '' })

    const body = new FormData(form || undefined)
    body.append('module_slug', config.moduleSlug)
    body.append('action', action)

    const url = (form && form.getAttribute('action')) || config.actionUrl
    fetch(url, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': config.csrf,
        'X-Requested-With': 'XMLHttpRequest',
      },
      credentials: 'same-origin',
      body,
    }).then((res) => parseJsonResponse(res)).then((data) => {
      handleActionResponse(action, data)
    }).catch((err) => {
      failAction(err)
    }).then(() => {
      setSubmitBusy(state, false)
      setBusy(false)
    })
  }

  function runDirectAction(action) {
    if (busy) return
    busy = true
    setBusy(true)
    setProgressShown(true)
    setProgressValues({
      stage_label: action === 'start' ? 'Starting the VM…' : 'Stopping the VM…',
      progress: 4,
      message: '',
    })

    const body = new FormData()
    body.append('module_slug', config.moduleSlug)
    body.append('action', action)

    fetch(config.actionUrl, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'X-CSRF-TOKEN': config.csrf,
        'X-Requested-With': 'XMLHttpRequest',
      },
      credentials: 'same-origin',
      body,
    }).then((res) => parseJsonResponse(res)).then((data) => {
      busy = false
      handleActionResponse(action, data)
    }).catch((err) => {
      failAction(err)
    })
  }

  // --- Inline disclosure / typed confirmation ------------------------------

  function defaultSubmitLabel(state) {
    return state.label || ''
  }

  function resetConfirmView(state) {
    if (state.input) state.input.value = ''
    if (state.feedback) state.feedback.textContent = ''
    if (state.submit) {
      state.submit.disabled = true
      if (state.label) state.submit.textContent = defaultSubmitLabel(state)
    }
  }

  function syncConfirm(state) {
    if (!state || !state.input) return false
    const matches = isConfirmMatch(state.input.value, config.confirmExpected)
    if (state.submit) state.submit.disabled = busy || !matches
    if (matches && state.feedback) state.feedback.textContent = ''
    return matches
  }

  function focusFirst(view) {
    if (!view) return
    const candidates = view.querySelectorAll('input:not([type="hidden"]), select, textarea, button, a[href]')
    for (const el of candidates) {
      if (!el.disabled && el.offsetParent !== null) {
        try {
          el.focus()
        } catch (e) {
          /* focus is an enhancement */
        }
        return
      }
    }
  }

  function findView(action, trigger) {
    const viaAria = trigger && trigger.getAttribute('aria-controls')
    if (viaAria) {
      const target = document.getElementById(viaAria)
      if (target && root.contains(target) && target.getAttribute('data-sc-view') === action) return target
    }
    return els.views.find((view) => view.getAttribute('data-sc-view') === action) || null
  }

  function openView(action, trigger) {
    if (open && open.action === action) {
      closeView(true)
      return
    }
    const view = findView(action, trigger)
    if (!view) return
    if (open) closeView(false)

    els.views.forEach((other) => {
      other.hidden = other !== view
    })

    const input = view.querySelector('[data-sc-confirm-input]')
    const submit = view.querySelector('[data-sc-confirm-submit]')
    const feedback = view.querySelector('[data-sc-feedback]') || els.feedback
    const form = view.querySelector('[data-sc-form]') || (input && input.closest('[data-sc-form]'))
    const state = { action, view, trigger, input, submit, form, feedback, label: submit ? submit.textContent.trim() : '' }

    resetConfirmView(state)
    view.hidden = false
    view.setAttribute('aria-hidden', 'false')
    if (trigger) trigger.setAttribute('aria-expanded', 'true')
    open = state
    if (action === 'credentials') resetCredsView()
    focusFirst(view)
  }

  function closeView(returnFocus) {
    if (!open) return
    const state = open
    open = null
    state.view.hidden = true
    state.view.setAttribute('aria-hidden', 'true')
    if (state.trigger) state.trigger.setAttribute('aria-expanded', 'false')
    if (state.input) state.input.value = ''
    if (state.feedback && state.feedback !== els.feedback) state.feedback.textContent = ''
    if (state.submit) {
      state.submit.disabled = true
      if (state.label) state.submit.textContent = state.label
    }
    if (returnFocus && state.trigger && document.contains(state.trigger) && !state.trigger.disabled) {
      try {
        state.trigger.focus()
      } catch (e) {
        /* focus is an enhancement */
      }
    }
  }

  // --- Credentials reveal ---------------------------------------------------

  function clearCredsError() {
    if (!els.credsError) return
    els.credsError.textContent = ''
    reveal(els.credsError, false)
  }

  function showCredsError(message) {
    if (!els.credsError) return
    els.credsError.textContent = message || GENERIC_FAILURE
    reveal(els.credsError, true)
  }

  function showCopied() {
    if (!els.credsFeedback) return
    els.credsFeedback.textContent = COPIED_LABEL
    reveal(els.credsFeedback, true)
    if (credsCopiedTimer) clearTimeout(credsCopiedTimer)
    credsCopiedTimer = setTimeout(() => reveal(els.credsFeedback, false), COPIED_FEEDBACK_MS)
  }

  function setCredsVisible(on, password) {
    credsVisible = !!on
    if (els.credsPassword) {
      els.credsPassword.value = on ? (password || '') : MASKED_PASSWORD
      els.credsPassword.style.letterSpacing = on ? 'normal' : '0.15em'
    }
    if (els.credsShow) {
      const label = on ? 'Hide password' : 'Show password'
      els.credsShow.setAttribute('title', label)
      els.credsShow.setAttribute('aria-label', label)
      els.credsShow.dataset.scShowing = on ? 'true' : 'false'
    }
    if (credsHideTimer) {
      clearTimeout(credsHideTimer)
      credsHideTimer = null
    }
    if (on) credsHideTimer = setTimeout(() => setCredsVisible(false, ''), CREDS_AUTOHIDE_MS)
  }

  function fetchCredentials() {
    if (credsCached !== null) return Promise.resolve(credsCached)
    return fetch(config.credentialsUrl, {
      method: 'GET',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      credentials: 'same-origin',
    }).then((res) => res.json().catch(() => null)).then((data) => {
      // A reveal is audited server-side; unknown states answer 422.
      if (!res.ok || !data || data.ok !== true) {
        throw new Error((data && data.message) ? data.message : NO_CREDENTIALS_REASON)
      }
      credsCached = { username: data.username || 'Administrator', password: data.password || '' }
      return credsCached
    })
  }

  function resetCredsView() {
    setCredsVisible(false, '')
    clearCredsError()
    reveal(els.credsFeedback, false)
  }

  function invalidateCreds() {
    credsCached = null
    resetCredsView()
  }

  function copyText(text, done) {
    const finish = done || (() => undefined)
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(text).then(finish, () => {
        legacyCopy(text)
        finish()
      })
      return
    }
    legacyCopy(text)
    finish()
  }

  function legacyCopy(text) {
    const area = document.createElement('textarea')
    area.value = text
    area.style.cssText = 'position:fixed;opacity:0'
    document.body.appendChild(area)
    area.select()
    try {
      document.execCommand('copy')
    } catch (e) {
      /* no clipboard API — nothing else to try */
    }
    document.body.removeChild(area)
  }

  // --- Events ---------------------------------------------------------------

  function onTriggerClick(trigger) {
    if (busy) return
    const action = trigger.getAttribute('data-sc-action')
    if (!action) return
    // A submit button that merely carries an action name belongs to its form.
    if (trigger.closest('[data-sc-form]')) return

    if (action === 'retry') {
      refreshStatusOnce()
      return
    }
    if (action === 'start' || action === 'stop') {
      runDirectAction(action)
      return
    }
    if (action === 'create') {
      const createForm = els.forms.find((form) => form.getAttribute('data-sc-form-action') === 'create')
      if (createForm && typeof createForm.requestSubmit === 'function') {
        createForm.requestSubmit()
        return
      }
      if (createForm) {
        createForm.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
        return
      }
      runDirectAction(action)
      return
    }
    if (VIEW_ACTIONS.has(action)) openView(action, trigger)
  }

  function onSubmit(form, event) {
    const action = form.getAttribute('data-sc-form-action') || ''
    if (!form.checkValidity()) return // let the browser explain
    event.preventDefault()

    const formState = open && open.form === form ? open : {
      input: form.querySelector('[data-sc-confirm-input]'),
      submit: form.querySelector('[data-sc-confirm-submit]'),
      form,
    }
    const input = formState.input
    if (input && !isConfirmMatch(input.value, config.confirmExpected)) {
      if (formState.feedback) formState.feedback.textContent = CONFIRM_MISMATCH
      try {
        input.focus()
      } catch (e) {
        /* focus is an enhancement */
      }
      return
    }

    if (action === 'reset_password') {
      // The cached reveal is stale once a reset completes; drop it so the next
      // reveal re-fetches and the button gate follows the server's new state.
      invalidateCreds()
    }
    postAction(action, form, formState)
  }

  function bindEvents(scopeRoot, controller) {
    scopeRoot.addEventListener('click', (event) => {
      const target = event.target
      if (!target || typeof target.closest !== 'function') return

      const cancel = target.closest('[data-sc-view-cancel], [data-sc-cancel], [data-sc-view-close], [data-sc-dismiss]')
      if (cancel && open && open.view.contains(cancel)) {
        event.preventDefault()
        closeView(true)
        return
      }

      const trigger = target.closest('[data-sc-action]')
      if (trigger && scopeRoot.contains(trigger)) {
        event.preventDefault()
        controller.onTriggerClick(trigger)
        return
      }

      if (els.credsShow && target.closest('[data-sc-creds-show]') === els.credsShow) {
        event.preventDefault()
        if (credsVisible) {
          setCredsVisible(false, '')
          return
        }
        clearCredsError()
        fetchCredentials().then((cred) => {
          if (!cred.password) {
            showCredsError(NO_CREDENTIALS_REASON)
            return
          }
          if (els.credsUsername) els.credsUsername.value = cred.username
          setCredsVisible(true, cred.password)
        }).catch((err) => {
          showCredsError((err && err.message) ? err.message : GENERIC_FAILURE)
        })
        return
      }

      if (els.credsCopy && target.closest('[data-sc-creds-copy]') === els.credsCopy) {
        event.preventDefault()
        clearCredsError()
        fetchCredentials().then((cred) => {
          if (!cred.password) {
            showCredsError(NO_CREDENTIALS_REASON)
            return
          }
          copyText(cred.password, showCopied)
        }).catch((err) => {
          showCredsError((err && err.message) ? err.message : GENERIC_FAILURE)
        })
      }
    })

    scopeRoot.addEventListener('input', (event) => {
      const input = event.target
      if (!input || !input.hasAttribute || !input.hasAttribute('data-sc-confirm-input')) return
      if (open && open.input === input) syncConfirm(open)
    })

    scopeRoot.addEventListener('focusout', (event) => {
      const input = event.target
      if (!input || !input.hasAttribute || !input.hasAttribute('data-sc-confirm-input')) return
      if (!open || open.input !== input || !open.feedback) return
      const typed = String(input.value || '').trim()
      if (typed !== '' && !isConfirmMatch(typed, config.confirmExpected)) {
        open.feedback.textContent = CONFIRM_MISMATCH
      }
    })

    scopeRoot.addEventListener('submit', (event) => {
      const form = event.target
      if (!form || !form.hasAttribute || !form.hasAttribute('data-sc-form')) return
      controller.onSubmit(form, event)
    })

    document.addEventListener('keydown', (event) => {
      if (event.key !== 'Escape' && event.key !== 'Esc') return
      if (!open || !scopeRoot.contains(open.view)) return
      event.preventDefault()
      closeView(true)
    })

    window.addEventListener('beforeunload', stopPolling)
  }

  function progressIndicatesRunning() {
    const el = els.progress
    if (!el) return false
    // The partial renders this strip visible only while an action is running
    // (`@if (! $scAction['running']) hidden @endif`). Visibility is therefore a
    // reliable server-rendered signal, unlike a merely-present panel.
    return !el.hidden && !el.classList.contains('d-none')
  }

  function boot() {
    // Initial state is server-rendered. Only resume polling when the server
    // says an action is in flight (or an optional initial payload asks for it).
    let initial = null
    const raw = root.getAttribute('data-sc-status')
    if (raw) {
      try {
        initial = JSON.parse(raw)
      } catch (e) {
        initial = null
      }
    }
    if (initial) applyStatus(unwrapPayload(initial))
    const serverPolling = root.getAttribute('data-sc-polling') === 'true'
    const initialRunning = !!(initial && initial.action && initial.action.running)
    if (serverPolling || initialRunning || progressIndicatesRunning()) {
      startPolling()
    }
  }

  const controller = { boot, onTriggerClick, onSubmit, openView, closeView, syncConfirm, applyStatus, startPolling, stopPolling }
  bindEvents(root, controller)
  return controller
}

// ---------------------------------------------------------------------------
// Bootstrap — degrades to a no-op where there is no document or no panel.
// ---------------------------------------------------------------------------

if (typeof document !== 'undefined') {
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => initServiceControls())
  } else {
    initServiceControls()
  }
}
