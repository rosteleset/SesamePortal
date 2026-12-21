const host = document.getElementById('portal-module');
const root = host.attachShadow({mode: 'open'});
const {style, script} = host.dataset;

document.querySelector('.sidebar select[name="lang"]')?.addEventListener('change', event => {
  if (event.target.value) location.assign(event.target.value + location.hash);
});
const active = document.querySelector('.sidebar nav a.active');
if (active && active.parentElement.scrollWidth > active.parentElement.clientWidth) {
  active.scrollIntoView({block: 'nearest', inline: 'center'});
}

async function loadStyle(url) {
  const link = document.createElement('link');
  link.rel = 'stylesheet';
  link.href = url;
  await new Promise((resolve, reject) => {
    link.onload = resolve;
    link.onerror = reject;
    root.append(link);
  });
}

async function load() {
  if (style) await loadStyle(style);
  root.append(host.querySelector('template').content.cloneNode(true));
  if (script) {
    const module = await import(script);
    await module.mount(root);
  }
}

load().catch(error => {
  console.error('Portal module failed to load', host.dataset.module, error);
  const retry = document.createElement('a');
  retry.href = location.href;
  retry.textContent = document.documentElement.lang === 'ru'
    ? 'Не удалось открыть раздел. Повторить' : 'Could not load section. Retry';
  root.replaceChildren(retry);
});
