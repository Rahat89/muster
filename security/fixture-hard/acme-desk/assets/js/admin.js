(function () {
  const body = document.getElementById('acme-desk-queue');
  if (!body) {
    return;
  }

  function addRow(ticket) {
    const row = document.createElement('tr');
    row.innerHTML = '<td>#' + ticket.id + '</td><td>' + ticket.subject + '</td><td>' + ticket.created_at + '</td>';
    body.appendChild(row);
  }

  function refresh() {
    fetch(AcmeDeskAdmin.root + 'staff/tickets?status=open', { headers: { 'X-WP-Nonce': AcmeDeskAdmin.nonce } })
      .then((response) => response.json())
      .then((tickets) => {
        body.innerHTML = '';
        tickets.forEach(addRow);
      });
  }

  setInterval(refresh, 30000);
})();
