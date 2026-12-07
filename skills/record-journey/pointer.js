// A pointer and a click ring for headless recordings, which show no cursor of their own.
// Add it as an init script on the browser context before the first page opens.
(() => {
  if (window.__journeyPointer) return
  window.__journeyPointer = true
  const start = () => {
    const pointer = document.createElement('div')
    pointer.setAttribute('aria-hidden', 'true')
    pointer.style.cssText =
      'position:fixed;left:0;top:0;width:36px;height:36px;margin:-5px 0 0 -5px;z-index:2147483647;pointer-events:none;' +
      'filter:drop-shadow(0 0 6px rgba(255,176,0,.95)) drop-shadow(0 1px 2px rgba(0,0,0,.6));' +
      'transition:transform 60ms linear;transform:translate(-100px,-100px);' +
      "background:url(\"data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='36' height='36' viewBox='0 0 22 22'>" +
      "<path d='M3 2l15 8-6.5 1.8L9 18z' fill='%23111' stroke='%23fff' stroke-width='1.6' stroke-linejoin='round'/></svg>\") no-repeat"
    const place = () => (document.body || document.documentElement).appendChild(pointer)
    place()
    const move = e => {
      if (!pointer.isConnected) place()
      pointer.style.transform = `translate(${e.clientX}px,${e.clientY}px)`
    }
    const ring = e => {
      const r = document.createElement('div')
      r.setAttribute('aria-hidden', 'true')
      r.style.cssText =
        `position:fixed;left:${e.clientX - 26}px;top:${e.clientY - 26}px;width:52px;height:52px;border-radius:50%;` +
        'border:4px solid #ffb000;background:rgba(255,176,0,.25);box-shadow:0 0 0 2px rgba(0,0,0,.35);z-index:2147483646;pointer-events:none;' +
        'opacity:.95;transform:scale(.4);transition:transform 420ms ease-out,opacity 420ms ease-out'
      ;(document.body || document.documentElement).appendChild(r)
      requestAnimationFrame(() => {
        r.style.transform = 'scale(1.5)'
        r.style.opacity = '0'
      })
      setTimeout(() => r.remove(), 480)
    }
    window.addEventListener('mousemove', move, true)
    window.addEventListener('mousedown', ring, true)
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start)
  else start()
})()
