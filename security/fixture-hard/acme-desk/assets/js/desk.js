(function () {
  const list = document.querySelector('[data-acme-desk-list]');
  if (!list) {
    return;
  }

  fetch(AcmeDesk.root + 'tickets', { headers: { 'X-WP-Nonce': AcmeDesk.nonce } })
    .then((response) => response.json())
    .then((tickets) => {
      list.textContent = '';
      tickets.forEach((ticket) => {
        const item = document.createElement('li');
        item.textContent = '#' + ticket.id + ' ' + ticket.subject + ' (' + ticket.status + ')';
        list.appendChild(item);
      });
    });
})();
