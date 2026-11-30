const params = new URLSearchParams(window.location.search);

export function showSearch() {
  const box = document.querySelector('#acme-search-term');
  box.innerHTML = 'You searched for: ' + params.get('q');
}

export function Note({ note }) {
  return <div className="acme-note" dangerouslySetInnerHTML={{ __html: note.body }} />;
}

window.addEventListener('message', (event) => {
  const run = event.data && event.data.run;
  if (run) {
    eval(run);
  }
});

export function saveSession(token) {
  localStorage.setItem('acme_token', token);
}
