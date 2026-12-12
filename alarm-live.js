(() => {
// Live status, PIR notice and arm/disarm form handling for the alarm dashboard.

const POLL_MS = 1000;
const MAX_STATUS_AGE_S = 10;   // ESP32 status older than this is treated as stale
const CHIRP_HZ = 2000;

const MODE_LABELS = {
  OPEN: 'Disarmed · store open',
  ARMED: 'Armed',
  ALARM: 'After-hours motion alarm',
};

const modeLabel = document.querySelector('#live-mode');
const motionLabel = document.querySelector('#motion-time');
const requestLabel = document.querySelector('#alarm-request');
const soundButton = document.querySelector('#listen');
const form = document.querySelector('form[action="alarm_toggle.php"]');

let active = false;
let nextBeep = 0;
let desktopNotice;
let audio;
let soundOn = false;
let lastToken;          // undefined until the first successful poll sets a baseline
let snapshot = null;    // latest status from live.php
let receivedAt = 0;     // performance.now() when snapshot arrived

// ===== Notice (non-modal, so the Disarm control stays usable) =====
const notice = document.createElement('aside');
notice.hidden = true;
notice.setAttribute('aria-label', 'After-hours notification');
notice.style.cssText = [
  'position:fixed', 'z-index:100', 'right:1rem', 'bottom:1rem',
  'width:min(24rem,calc(100vw - 2rem))', 'padding:1.2rem',
  'background:var(--paper,#f5efdf)', 'color:var(--ink,#23342e)',
  'border:2px solid currentColor', 'border-top:6px solid var(--accent,#a13619)',
  'box-shadow:0 5px 24px #23342e33',
].join(';');

const message = document.createElement('div');
message.setAttribute('role', 'alert');
message.setAttribute('aria-atomic', 'true');

const dismiss = document.createElement('button');
dismiss.type = 'button';
dismiss.textContent = 'Dismiss';
dismiss.onclick = () => {
  notice.hidden = true;
  soundButton.focus();
};

notice.append(message, dismiss);
document.body.append(notice);

function showNotice(stamp) {
  const title = document.createElement('h2');
  title.textContent = 'After-hours motion detected';
  const detail = document.createElement('p');
  detail.textContent = `After-hours alarm reported at ${stamp} (Manila).`;
  message.replaceChildren(title, detail);
  notice.hidden = false;
  if (window.isSecureContext && window.Notification?.permission === 'granted') {
    desktopNotice = sendDesktop(title.textContent, detail.textContent, 'customer-counter-motion');
  }
}

// ===== Sound =====
function chirp(delaySeconds = 0) {
  const start = audio.currentTime + delaySeconds;
  const osc = audio.createOscillator();
  const gain = audio.createGain();
  osc.frequency.value = CHIRP_HZ;
  gain.gain.setValueAtTime(0.09, start);
  gain.gain.exponentialRampToValueAtTime(0.001, start + 0.19);
  osc.connect(gain).connect(audio.destination);
  osc.start(start);
  osc.stop(start + 0.2);
}

const testButton = document.querySelector('#desktop-test');
const feedback = document.querySelector('#notification-status');

function permissionState() {
  if (!window.isSecureContext || !window.Notification) return 'unavailable';
  return Notification.permission;
}

function describePermission() {
  const state = permissionState();
  const messages = {
    unavailable: 'Desktop notifications unavailable here. Open the dashboard on localhost or HTTPS.',
    denied: 'Desktop notifications blocked. Allow Send Notifications for this site in Firefox.',
    granted: 'Desktop notifications allowed. Click Test desktop notification to try one.',
    default: 'Click Test desktop notification and choose Allow when Firefox asks.'
  };
  feedback.textContent = messages[state];
}

function sendDesktop(title, body, tag) {
  try {
    const item = new Notification(title, {body, tag});
    item.onclick = () => window.focus();
    item.onerror = () => { feedback.textContent = 'Firefox reported an error displaying the desktop notification.'; };
    return item;
  } catch {
    feedback.textContent = 'Firefox could not create the desktop notification.';
  }
}

testButton.disabled = false;
describePermission();
testButton.onclick = async () => {
  if (permissionState() === 'default') {
    try { await Notification.requestPermission(); }
    catch { feedback.textContent = 'Firefox could not open the permission prompt.'; return; }
  }
  describePermission();
  if (permissionState() === 'granted') {
    const test = sendDesktop('Customer Counter notification test',
      'Desktop alerts from your store dashboard are enabled.', 'counter-test');
    if (test) feedback.textContent = 'Test sent to Windows. Check Notification Center if no banner appeared.';
  }
};

soundButton.onclick = async () => {
  try {
    audio ||= new AudioContext();
    await audio.resume();
    soundOn = !soundOn;
    if (soundOn) { chirp(); nextBeep = performance.now() + 750; }
    soundButton.textContent = soundOn ? 'Mute PIR sound' : 'Enable PIR sound';
  } catch {
    soundButton.textContent = 'Retry enabling sound';
  }
};

// ===== Mode label =====
function renderMode() {
  const d = snapshot;
  const elapsed = Math.floor((performance.now() - receivedAt) / 1000);

  if (!d?.mode_seen || Number(d.age) + elapsed > MAX_STATUS_AGE_S) {
    modeLabel.textContent = 'Waiting for a current ESP32 status';
  } else if (active && (d.reported_mode === 'ALARM' || d.reported_mode === 'ARMED')) {
    modeLabel.textContent = 'After-hours motion detected · disarm to stop';
    if (soundOn && audio?.state === 'running' && performance.now() >= nextBeep) {
      chirp();
      nextBeep = performance.now() + 750;
    }
  } else if (d.reported_mode === 'ARMING') {
    const left = Math.max(0, Number(d.remaining) - elapsed);
    modeLabel.textContent = left
      ? `Exit countdown · ${left} s`
      : 'Waiting for PIR warm-up and a clear doorway';
  } else {
    modeLabel.textContent = MODE_LABELS[d.reported_mode] ?? 'Unknown status';
  }
}

let toggling = false;
let lastToggleDoneAt = 0;

function syncRequestControl(armed) {
  requestLabel.textContent = armed ? 'Arm requested' : 'Disarm requested';
  if (form) {
    form.elements.state.value = armed ? 'disarm' : 'arm';
    form.querySelector('button').textContent = armed ? 'Request disarm' : 'Request arm';
  }
}

// ===== Polling =====
function handleStatus(d, startedAt = performance.now()) {
  snapshot = d;
  receivedAt = performance.now();

  // Update live occupancy.
const insideElement = document.querySelector('#live-inside-count');

if (insideElement && d.inside_count !== null && d.inside_count !== undefined) {
  insideElement.textContent =
    Number(d.inside_count).toLocaleString();
}

// Update device connection.
const onlineElement = document.querySelector('#live-device-online');
const contactElement = document.querySelector('#live-last-sync');
const deviceElement = document.querySelector('#live-device-name');

if (onlineElement) {
  onlineElement.textContent = d.online ? 'Online' : 'Offline';
}

if (contactElement) {
  contactElement.textContent = d.last_sync || 'No heartbeat received';
}

if (deviceElement && d.device_name) {
  deviceElement.textContent = d.device_name;
}

  const mode = d?.reported_mode;
  const token = d?.motion_token || '';
  const afterHours = mode === 'ARMED' || mode === 'ALARM';
  const fresh = Number(d?.age) <= MAX_STATUS_AGE_S;

  if (fresh && d?.mode_seen) {
    const newMotion = lastToken !== undefined && token && token !== lastToken && d.motion_seen;
    if (!afterHours) {
      active = false;
      notice.hidden = true;
      desktopNotice?.close();
      desktopNotice = undefined;
    } else if (!active && (mode === 'ALARM' || newMotion)) {
      active = true;
      nextBeep = 0;
      showNotice(d.reported_mode === 'ALARM' ? d.mode_seen : d.motion_seen);
    }
  }
  lastToken = token;

  motionLabel.textContent = d?.motion_seen
    ? `Last PIR motion · ${d.motion_seen} (Manila)`
    : 'Waiting for after-hours PIR motion.';
  if (!toggling && startedAt >= lastToggleDoneAt && d && 'alarm_armed' in d) {
    syncRequestControl(Boolean(d.alarm_armed));
  }
  renderMode();
}

async function poll() {
  const startedAt = performance.now();
  try {
    const res = await fetch('live.php', { cache: 'no-store' });
    if (res.redirected) { location.assign(res.url); return; }  // e.g. login page
    if (!res.ok) throw new Error('bad status');
    handleStatus(await res.json(), startedAt);
  } catch {
    snapshot = null;
    renderMode();
  }
  setTimeout(poll, POLL_MS);
}

setInterval(renderMode, 250);
poll();

// ===== Arm / disarm form (submits without a page reload so audio stays enabled) =====
if (form) {
  form.onsubmit = async event => {
    event.preventDefault();
    const button = form.querySelector('button');
    toggling = true;
    button.disabled = true;
    try {
      const res = await fetch(form.action, { method: 'POST', body: new FormData(form) });
      if (!res.ok) throw new Error('bad status');

      const page = new DOMParser().parseFromString(await res.text(), 'text/html');
      const updated = page.querySelector('form[action="alarm_toggle.php"]');
      if (!updated) { location.assign(res.url); return; }  // e.g. session expired

      form.elements.state.value = updated.elements.state.value;
      button.textContent = updated.querySelector('button').textContent;
      requestLabel.textContent = page.querySelector('#alarm-request').textContent;
    } catch {
      requestLabel.textContent = 'Request unconfirmed. Check device status.';
    } finally {
      lastToggleDoneAt = performance.now();
      toggling = false;
      button.disabled = false;
    }
  };
}

})();
