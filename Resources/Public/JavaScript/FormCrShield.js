/**
 * Required JavaScript for challenge/response spam protection
 *
 * Challenge/response: the challenge is solved after the configured delay and the response is written to the
 * challenge/response field. Field value format (base64 encoded):
 * - challenge (rendered by the server): method|expiration|hmac|delay
 * - response (set by this script):      method|expiration|response
 *
 * Replay protection (optional): if the form has the attribute data-crshield-nonce-url (last page of the form), a
 * single-use nonce is fetched right before the form is submitted and written to the nonce field. Forms submitted
 * by other scripts (e.g. AJAX) can opt out of the submit handling with the form attribute
 * data-crshield-submit="manual" and call `await window.FormCrShield.prepare(form)` before reading the form data
 * (see README.md).
 */
(() => {
  // Prevent duplicate handlers, if the script is included more than once
  if (window.FormCrShield) {
    return
  }

  const SUBMIT_LOCK_TIME = 10000
  const NONCE_FETCH_TIMEOUT = 5000

  const processed = new WeakSet()
  // Form => function, which writes a fresh nonce to the nonce field of the form
  const nonceHandlers = new WeakMap()

  const sleep = ms => new Promise(resolve => setTimeout(resolve, ms))

  function solve (method, challenge) {
    if (method === '2') {
      return [...challenge].reverse().join('')
    }
    return challenge.replace(/[a-z]/gi, char =>
      String.fromCharCode(char.charCodeAt(0) + (char.toUpperCase() <= 'M' ? 13 : -13))
    )
  }

  function protectChallenge (field) {
    let parts
    try {
      parts = atob(field.value).split('|')
    } catch {
      return
    }

    const [method = '1', expiration, challenge, delay] = parts
    if (delay === undefined) {
      // The response has already been calculated, but server side validation may have failed
      return
    }

    setTimeout(() => {
      field.value = btoa([method, expiration, solve(method, challenge)].join('|'))
    }, delay * 1000)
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
        const response = await fetch(url, { cache: 'no-store', signal: AbortSignal.timeout?.(NONCE_FETCH_TIMEOUT) })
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
   * (__currentPage), so its name/value is added as hidden input for this submission. The prototype method is
   * used, since form.submit may be shadowed by a form field named "submit".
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

  /**
   * Returns the nonce field of the form. A summary page does not render the nonce field, so it is created with the
   * name of the form state field as template.
   */
  function getNonceField (form) {
    const field = form.querySelector('[id$="-cr-nonce"]')
    const stateField = form.querySelector('input[name$="[__state]"]')
    if (field || !stateField) {
      return field
    }
    const name = stateField.name.replace(/\[__state\]$/, '[cr-nonce]')
    return form.appendChild(Object.assign(document.createElement('input'), { type: 'hidden', name }))
  }

  function protectSubmission (form) {
    const nonceUrl = form.dataset.crshieldNonceUrl
    const field = getNonceField(form)
    if (!field) {
      return
    }

    // Resolves true, if a nonce has been written to the nonce field
    nonceHandlers.set(form, async () => {
      const nonce = await fetchNonce(nonceUrl)
      if (nonce) {
        field.value = nonce
      }
      return nonce !== null
    })
  }

  // Forms with a pending submission. Each submission needs its own nonce, so double submissions are prevented.
  let lockedForms = new WeakSet()
  // Fallback for browsers without SubmitEvent.submitter
  const lastSubmitters = new WeakMap()

  document.addEventListener('click', event => {
    const submitter = event.target.closest?.('button, input[type="submit"], input[type="image"]')
    if (submitter?.form) {
      lastSubmitters.set(submitter.form, submitter)
    }
  })

  // The listener is registered on the document, so submit handlers of the form itself (e.g. custom validation)
  // run first and a prevented submission is respected
  document.addEventListener('submit', async event => {
    const form = event.target
    const attachNonce = nonceHandlers.get(form)
    const submitter = event.submitter ?? lastSubmitters.get(form)
    // Going back to a previous step (formnovalidate) does not finish the form, so no nonce is required
    if (!attachNonce || event.defaultPrevented || form.dataset.crshieldSubmit === 'manual' || submitter?.formNoValidate) {
      return
    }

    event.preventDefault()
    if (lockedForms.has(form)) {
      return
    }
    lockedForms.add(form)
    setTimeout(() => lockedForms.delete(form), SUBMIT_LOCK_TIME)

    // Submit even without nonce, so the user gets the server response instead of a form doing nothing
    await attachNonce()
    submit(form, submitter)
  })

  // Reset the locks, when the page is restored from the back/forward cache
  window.addEventListener('pageshow', event => {
    if (event.persisted) {
      lockedForms = new WeakSet()
    }
  })

  function init () {
    document.querySelectorAll('[id$="-cr-field"], form[data-crshield-nonce-url]').forEach(element => {
      if (processed.has(element)) {
        return
      }
      processed.add(element)
      if (element instanceof HTMLFormElement) {
        protectSubmission(element)
      } else {
        protectChallenge(element)
      }
    })
  }

  /**
   * Public API for forms submitted by other scripts
   */
  window.FormCrShield = Object.freeze({
    // Processes forms and fields added after page load (e.g. form replaced by an AJAX response)
    init,

    // Writes a fresh nonce to the nonce field of the form. Resolves true, if the form can be submitted (nonce
    // written or form does not require a nonce), otherwise false.
    prepare (form) {
      const attachNonce = nonceHandlers.get(form)
      if (attachNonce) {
        return attachNonce()
      }
      return Promise.resolve(!form.hasAttribute('data-crshield-nonce-url'))
    }
  })

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init)
  } else {
    init()
  }
})()
