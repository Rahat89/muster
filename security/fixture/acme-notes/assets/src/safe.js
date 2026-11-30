export function clearBox() {
  const box = document.querySelector('#acme-search-term');
  box.innerHTML = '';
  box.textContent = new URLSearchParams(window.location.search).get('q') || '';
}

export function rememberTab(name) {
  localStorage.setItem('acme_last_tab', name);
}
