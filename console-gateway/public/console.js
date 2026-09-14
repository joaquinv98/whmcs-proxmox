const status = document.getElementById('status');
const keys = document.getElementById('keys');
const close = document.getElementById('close');
// Remove the bearer grant before importing/requesting anything else from this page.
let grant = location.hash.slice(1);
history.replaceState(null, '', '/');
let rfb;
try {
  if (!grant) throw new Error();
  const { default: RFB } = await import('/novnc/core/rfb.js');
  const response = await fetch('/api/launch', {
    method: 'POST', credentials: 'same-origin', cache: 'no-store',
    headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ grant }),
  });
  grant = '';
  if (!response.ok) throw new Error();
  const launch = await response.json();
  rfb = new RFB(document.getElementById('screen'), `wss://${location.host}${launch.wsPath}`, {
    credentials: { password: launch.vncPassword }, wsProtocols: ['binary'],
  });
  delete launch.vncPassword;
  rfb.scaleViewport = true;
  rfb.resizeSession = false;
  rfb.addEventListener('connect', () => {
    status.textContent = 'Conectado'; keys.disabled = close.disabled = false;
  });
  rfb.addEventListener('disconnect', () => {
    status.textContent = 'Consola cerrada. Abrí una nueva desde tu servicio.';
    keys.disabled = close.disabled = true;
  });
  rfb.addEventListener('securityfailure', () => {
    status.textContent = 'No se pudo conectar. Abrí una nueva consola desde tu servicio.';
  });
  keys.addEventListener('click', () => rfb.sendCtrlAltDel());
  close.addEventListener('click', () => rfb.disconnect());
  window.addEventListener('pagehide', () => rfb.disconnect(), { once: true });
} catch {
  grant = '';
  status.textContent = 'El enlace no está disponible o venció. Abrí una nueva consola desde tu servicio.';
}
