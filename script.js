// Create accessible password toggles for sign-in, account forms and the device tester.
for (const input of document.querySelectorAll('input[type="password"]')) {
  const wrapper = document.createElement('span');
  wrapper.className = 'password-control';
  const label = input.closest('label');
  input.id ||= 'password-' + Array.from(document.querySelectorAll('input')).indexOf(input);
  if (label) {
    label.htmlFor = input.id;
    const field = document.createElement('span');
    field.className = 'field';
    label.before(field);
    field.append(label, wrapper);
  } else {
    input.before(wrapper);
  }
  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.textContent = 'Show';
  toggle.setAttribute('aria-label', 'Show ' + (input.name === 'api_key' ? 'device key' : 'password'));
  toggle.setAttribute('aria-controls', input.id);
  toggle.setAttribute('aria-pressed', 'false');
  toggle.addEventListener('click', () => {
    const reveal = input.type === 'password';
    input.type = reveal ? 'text' : 'password';
    toggle.textContent = reveal ? 'Hide' : 'Show';
    toggle.setAttribute('aria-pressed', String(reveal));
  });
  wrapper.append(input, toggle);
}

window.addEventListener('pageshow', event => {
  if (event.persisted && document.querySelector('.userbox')) location.reload();
});

const tester = document.querySelector('#tester');
if (tester) tester.addEventListener('submit', async event => {
  event.preventDefault();
  const action = event.submitter?.value;
  if (!action) return;
  const traffic = action === 'ENTRY' || action === 'EXIT';
  const params = new URLSearchParams({api_key: tester.elements.api_key.value});
  if (traffic) params.set('event_type', action);
  const result = document.querySelector('#result');
  const buttons = tester.querySelectorAll('button[type="submit"],button[name="action"]');
  for (const button of buttons) button.disabled = true;
  try {
    const response = await fetch('api/' + (traffic ? 'event' : action) + '.php', {method:'POST', body:params});
    const data = await response.json();
    result.textContent = [data.message, data.alarm].filter(Boolean).join(' · ');
  } catch {
    result.textContent = 'Could not read the server response. Check the records before sending again.';
  } finally {
    for (const button of buttons) button.disabled = false;
  }
});

if (document.querySelector('[data-dashboard]')) {
  const status = document.querySelector('#refresh-status');

  if (status) {
    status.textContent =
      'Live device status and occupancy refresh every second.';
  }
}

if (document.querySelector('[data-dashboard]')) {
  async function refreshOverview() {
    try {
      if (document.hidden) return;
      const response = await fetch(location.href, {cache:'no-store'});
      if (response.redirected) { location.assign(response.url); return; }
      if (!response.ok) throw new Error();
      const page = new DOMParser().parseFromString(await response.text(), 'text/html');
      for (const id of ['traffic-summary', 'alarm-request', 'last-contact', 'alarm-log']) {
        const next = page.getElementById(id);
        document.getElementById(id).replaceChildren(...next.childNodes);
      }
      const control = document.querySelector('form[action="alarm_toggle.php"]');
      const updated = page.querySelector('form[action="alarm_toggle.php"]');
      if (control && updated) {
        control.elements.state.value = updated.elements.state.value;
        control.querySelector('button').textContent = updated.querySelector('button').textContent;
      } else if (Boolean(control) !== Boolean(updated)) location.reload();
      document.querySelector('#refresh-status').textContent = 'Overview refreshes every 15 seconds.';
    } catch {
      document.querySelector('#refresh-status').textContent = 'Refresh failed. Showing the last loaded report.';
    } finally {
      window.setTimeout(refreshOverview, 15000);
    }
  }
  window.setTimeout(refreshOverview, 15000);
}
