/**
 * Required JavaScript for challenge/response spam protection
 *
 * The challenge is solved after the configured delay. Right before the form is submitted, a single-use
 * nonce is fetched and appended to the response. Field value format (base64 encoded):
 * - challenge (rendered by the server): method|expiration|hmac|delay
 * - response (set by this script):      method|expiration|response|nonce
 *
 * Forms submitted by other scripts (e.g. AJAX) can opt out of the submit handling with the form attribute
 * data-crshield-submit="manual" and call `await window.FormCrShield.prepare(form)` before reading the
 * form data (see README.md).
 */
(() => {
  // Prevent duplicate submit handlers, if the script is included more than once
  if (window.FormCrShield) {
    return
  }

  const SUBMIT_LOCK_TIME = 10000
  const NONCE_FETCH_TIMEOUT = 5000

  // Form => function, which attaches a fresh nonce to the challenge/response field of the form
  const nonceHandlers = new WeakMap()
  const protectedFields = new WeakSet()

  const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))
  const isNonce = value => /^[a-f0-9]{64}$/.test(value)

  function solve (method, challenge) {
    if (method === '2') {
      return [...challenge].reverse().join('')
    }
    return challenge.replace(/[a-z]/gi, char =>
      String.fromCharCode(char.charCodeAt(0) + (char.toUpperCase() <= 'M' ? 13 : -13))
    )
  }

  function decode (value) {
    try {
      return atob(value).split('|')
    } catch {
      return []
    }
  }

  /**
   * Network errors, timeouts and server errors are retried, client errors (e.g. 403, 429) are not
   */
  async function fetchNonce (url) {
    for (const delay of [0, 500, 1000]) {
      if (delay) {
        await sleep(delay)
      }
      try {
        const response = await fetch(url, { cache: 'no-store', signal: AbortSignal.timeout(NONCE_FETCH_TIMEOUT) })
        if (response.ok) {
          return (await response.json()).nonce ?? null
        }
        if (response.status < 500) {
          return null
        }
      } catch {
        // Network error or timeout, retry
      }
    }
    return null
  }

  /**
   * form.submit() does not include the clicked button, which ext:form needs for the step navigation
   * (__currentPage), so its name/value is added as hidden input for this submission. The prototype method
   * is used, since form.submit may be shadowed by a form field named "submit".
   */
  function submit (form, submitter) {
    const input = submitter?.name
      ? Object.assign(document.createElement('input'), { type: 'hidden', name: submitter.name, value: submitter.value })
      : null
    if (input) {
      form.append(input)
    }
    HTMLFormElement.prototype.submit.call(form)
    input?.remove()
  }

  function protect (field) {
    if (protectedFields.has(field)) {
      return
    }
    protectedFields.add(field)

    const form = field.form
    const nonceUrl = field.dataset.nonceUrl
    const parts = decode(field.value)
    if (!form || !nonceUrl || parts.length !== 4) {
      return
    }

    const [method, expiration, challenge, delayOrNonce] = parts
    let response = null
    let locked = false

    const setResponse = value => {
      response = value
      field.dataset.crState = 'solved'
    }

    // An already solved response (form redisplayed, e.g. after a server side validation error) is kept,
    // its nonce is replaced on submit
    if (isNonce(delayOrNonce)) {
      setResponse(challenge)
    } else {
      setTimeout(() => setResponse(solve(method, challenge)), delayOrNonce * 1000)
    }

    // Resolves true if a nonce has been attached. Before the delay has passed, no nonce is attached.
    const attachNonce = async () => {
      if (response === null) {
        return false
      }
      const nonce = await fetchNonce(nonceUrl)
      if (!nonce) {
        return false
      }
      field.value = btoa([method, expiration, response, nonce].join('|'))
      return true
    }
    nonceHandlers.set(form, attachNonce)

    form.addEventListener('submit', async event => {
      // Before the delay has passed, the unsolved challenge is submitted (and rejected by the server)
      if (event.defaultPrevented || response === null || form.dataset.crshieldSubmit === 'manual') {
        return
      }

      event.preventDefault()
      if (locked) {
        // Prevent double submissions, since each submission needs its own nonce
        return
      }
      locked = true
      setTimeout(() => { locked = false }, SUBMIT_LOCK_TIME)

      await attachNonce()
      // Submit even without nonce, so the user gets the server response instead of a form doing nothing
      submit(form, event.submitter)
    })
  }

  /**
   * Public API for forms submitted by other scripts
   */
  const init = () => document.querySelectorAll('[id$="-cr-field"]').forEach(protect)

  window.FormCrShield = Object.freeze({
    // Protects challenge/response fields added after page load (e.g. form replaced by an AJAX response)
    init,

    // Resolves true, if the form can be submitted (a nonce has been attached, or the form does not contain
    // a challenge/response field), otherwise false
    prepare (form) {
      const attachNonce = nonceHandlers.get(form)
      if (attachNonce) {
        return attachNonce()
      }
      return Promise.resolve(!form.querySelector('[id$="-cr-field"]'))
    }
  })

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init)
  } else {
    init()
  }
})()
