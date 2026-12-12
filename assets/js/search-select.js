(function () {
  'use strict';

  function initSearchSelect(root) {
    const input = root.querySelector('[data-search-input]');
    const hidden = root.querySelector('[data-search-value]');
    const menu = root.querySelector('[data-search-menu]');
    const options = Array.from(root.querySelectorAll('.mp-search-option'));
    const emptyText = root.dataset.emptyText || 'No results found';
    if (!input || !hidden || !menu) return;

    let activeIndex = -1;
    let visible = options.slice();
    let empty = null;

    function normalize(v) {
      return String(v || '').toLocaleLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim();
    }

    function openMenu(showAll) {
      root.classList.add('open');
      filterOptions(showAll ? '' : input.value, true);
    }

    function closeMenu() {
      root.classList.remove('open');
      activeIndex = -1;
      options.forEach((o) => o.classList.remove('active'));
    }

    function showEmpty(show) {
      if (show && !empty) {
        empty = document.createElement('div');
        empty.className = 'mp-search-empty';
        empty.innerHTML = '<i class="bi bi-search"></i><span></span>';
        empty.querySelector('span').textContent = emptyText;
        menu.appendChild(empty);
      }
      if (empty) empty.hidden = !show;
    }

    function filterOptions(query, preserveCurrent) {
      const q = normalize(query);
      visible = [];
      options.forEach((option) => {
        const haystack = normalize(option.dataset.search || (option.textContent || ''));
        const matches = !q || haystack.includes(q);
        option.hidden = !matches;
        if (matches) visible.push(option);
      });
      showEmpty(visible.length === 0);
      activeIndex = -1;
      options.forEach((o) => o.classList.remove('active'));
      if (!preserveCurrent && q) hidden.value = '';
    }

    function choose(option) {
      if (!option) return;
      input.value = option.dataset.label || option.textContent.trim();
      hidden.value = option.dataset.value || '';
      options.forEach((o) => o.classList.toggle('selected', o === option));
      closeMenu();
      input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    input.addEventListener('focus', function () {
      openMenu(true);
      setTimeout(() => input.select(), 0);
    });
    input.addEventListener('click', function () {
      if (!root.classList.contains('open')) openMenu(true);
    });
    input.addEventListener('input', function () {
      root.classList.add('open');
      filterOptions(input.value, false);
    });
    input.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowDown') {
        event.preventDefault();
        if (!root.classList.contains('open')) openMenu(true);
        if (!visible.length) return;
        activeIndex = (activeIndex + 1) % visible.length;
      } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        if (!visible.length) return;
        activeIndex = (activeIndex - 1 + visible.length) % visible.length;
      } else if (event.key === 'Enter') {
        if (root.classList.contains('open') && visible.length) {
          event.preventDefault();
          choose(visible[Math.max(0, activeIndex)]);
        }
        return;
      } else if (event.key === 'Escape') {
        closeMenu();
        return;
      } else {
        return;
      }
      visible.forEach((o, i) => o.classList.toggle('active', i === activeIndex));
      visible[activeIndex]?.scrollIntoView({ block: 'nearest' });
    });

    options.forEach((option) => {
      option.addEventListener('mousedown', (event) => event.preventDefault());
      option.addEventListener('click', () => choose(option));
      option.classList.toggle('selected', option.dataset.value === hidden.value);
    });

    document.addEventListener('click', function (event) {
      if (!root.contains(event.target)) closeMenu();
    });

    const form = root.closest('form');
    if (form) {
      form.addEventListener('submit', function (event) {
        if (hidden.value) return;
        filterOptions(input.value, true);
        const exact = visible.find((o) => normalize(o.dataset.label) === normalize(input.value));
        const candidate = exact || (visible.length === 1 ? visible[0] : null);
        if (candidate) {
          choose(candidate);
          return;
        }
        event.preventDefault();
        openMenu(false);
        input.focus();
        input.setCustomValidity('Please select an item from the search results.');
        input.reportValidity();
        setTimeout(() => input.setCustomValidity(''), 1000);
      });
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-search-select]').forEach(initSearchSelect);
  });
})();
