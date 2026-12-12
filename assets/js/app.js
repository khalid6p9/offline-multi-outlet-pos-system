if ('serviceWorker' in navigator) {
  window.addEventListener('load', () => navigator.serviceWorker.register('service-worker.js').catch(() => {}));
}

(function () {
  const input = document.getElementById('globalSearchInput');
  const box = document.getElementById('globalSearchResults');
  const form = document.getElementById('globalSearchForm');
  if (!input || !box || !form) return;

  let timer = null;
  let lastQuery = '';
  let controller = null;

  function escapeHtml(s) {
    return String(s || '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));
  }

  function showEmpty(message) {
    box.innerHTML = `<div class="global-search-empty">${escapeHtml(message)}</div>`;
    box.classList.add('show');
  }

  function render(results, query) {
    if (!query || query.length < 1) {
      box.classList.remove('show');
      box.innerHTML = '';
      return;
    }
    if (!results || !results.length) {
      showEmpty('No result found. Try product name, phone, barcode, invoice, sale, customer or staff name.');
      return;
    }
    box.innerHTML = results.map(item => `
      <a class="global-search-item" href="${escapeHtml(item.url)}">
        <span class="gsi-icon"><i class="bi ${escapeHtml(item.icon || 'bi-search')}"></i></span>
        <span><b>${escapeHtml(item.title)}</b><small>${escapeHtml(item.subtitle)}</small></span>
        <span class="global-search-type">${escapeHtml(item.type)}</span>
      </a>
    `).join('');
    box.classList.add('show');
  }

  async function doSearch() {
    const q = input.value.trim();
    lastQuery = q;
    if (q.length < 1) {
      box.classList.remove('show');
      box.innerHTML = '';
      return;
    }
    showEmpty('Searching...');
    try {
      if (controller) controller.abort();
      controller = new AbortController();
      const res = await fetch(`global_search.php?q=${encodeURIComponent(q)}`, { signal: controller.signal, headers: { 'Accept': 'application/json' } });
      const data = await res.json();
      if (q !== lastQuery) return;
      if (!data.ok) return showEmpty(data.error || 'Search failed.');
      render(data.results, q);
    } catch (err) {
      if (err.name !== 'AbortError') showEmpty('Search failed. Please refresh and try again.');
    }
  }

  input.addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(doSearch, 180);
  });

  input.addEventListener('focus', () => {
    if (input.value.trim().length >= 1) doSearch();
  });

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const first = box.querySelector('.global-search-item');
    if (first) window.location.href = first.getAttribute('href');
    else doSearch();
  });

  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') {
      e.preventDefault();
      input.focus();
      input.select();
    }
    if (e.key === 'Escape') box.classList.remove('show');
  });

  document.addEventListener('click', (e) => {
    if (!form.contains(e.target) && !box.contains(e.target)) box.classList.remove('show');
  });
})();
