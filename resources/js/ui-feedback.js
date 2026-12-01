/**
 * Unified, token-driven toast notifications.
 *
 * One fixed stack lives on the document for the whole session; every notify()
 * call adds an independent alert that can be dismissed on its own. Colours come
 * from Bootstrap's alert classes, which are themed by the shared CSS tokens.
 */

const VALID_TYPES = new Set(['success', 'error', 'warning', 'info'])
const ALERT_THEME = { success: 'success', info: 'info', warning: 'warning', error: 'danger' }

let stack = null

function stackElement() {
  if (stack && stack.isConnected) return stack

  stack = document.createElement('div')
  stack.className = 'ui-toast-stack'
  stack.setAttribute('role', 'region')
  stack.setAttribute('aria-label', 'Notifications')
  stack.style.cssText = [
    'position:fixed',
    'bottom:1rem',
    'right:1rem',
    'z-index:var(--z-toast)',
    'display:flex',
    'flex-direction:column',
    'gap:0.5rem',
    'width:min(24rem, calc(100vw - 2rem))',
    'pointer-events:none',
  ].join(';')
  document.body.appendChild(stack)

  return stack
}

function removeToast(toast, timer) {
  if (!toast.isConnected) return
  if (timer !== null) window.clearTimeout(timer)
  toast.remove()
}

/**
 * Show a toast. `action` is an optional `{ label, onClick }` button — admin
 * chat uses it to offer a Retry on a failed send.
 */
export function notify({
  type = 'info',
  message = '',
  delay = 3500,
  autoDismiss = true,
  action = null,
} = {}) {
  const kind = VALID_TYPES.has(type) ? type : 'info'
  const toast = document.createElement('div')
  toast.className = `alert alert-${ALERT_THEME[kind]} alert-dismissible fade show ui-toast d-flex align-items-center`
  toast.setAttribute('role', 'alert')
  toast.setAttribute('aria-live', kind === 'error' || kind === 'warning' ? 'assertive' : 'polite')
  toast.setAttribute('aria-atomic', 'true')
  toast.style.pointerEvents = 'auto'

  const text = document.createElement('span')
  text.className = 'flex-grow-1'
  text.textContent = String(message ?? '')
  toast.appendChild(text)

  let timer = null
  const dismiss = () => removeToast(toast, timer)

  const close = document.createElement('button')
  close.type = 'button'
  close.className = 'btn-close flex-shrink-0 ms-3'
  close.setAttribute('aria-label', 'Dismiss notification')
  close.addEventListener('click', dismiss)
  toast.appendChild(close)

  if (action && typeof action.onClick === 'function') {
    const button = document.createElement('button')
    button.type = 'button'
    button.className = 'btn btn-sm btn-outline-secondary flex-shrink-0 ms-2'
    button.textContent = action.label || 'Retry'
    button.addEventListener('click', () => {
      const run = action.onClick
      dismiss()
      run()
    })
    toast.insertBefore(button, close)
  }

  stackElement().appendChild(toast)

  if (autoDismiss && Number.isFinite(delay) && delay > 0) {
    timer = window.setTimeout(dismiss, delay)
  }

  return toast
}

// Blade pages with inline <script> blocks cannot import an ESM module, and the
// Vite entry loads this file once for the whole app. Expose the same function
// there so those pages share one stack instead of rolling their own toasts.
window.HostVexaNotify = notify
