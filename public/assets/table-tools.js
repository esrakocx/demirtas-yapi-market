(function () {
  function norm(text) {
    return (text || '').toLocaleLowerCase('tr-TR').trim();
  }

  function enhanceTable(wrapper) {
    if (wrapper.dataset.searchReady === '1') return;
    const table = wrapper.querySelector('table');
    const tbody = table ? table.querySelector('tbody') : null;
    if (!table || !tbody) return;

    const dataRows = Array.from(tbody.querySelectorAll('tr'));
    if (dataRows.length === 0) return;

    wrapper.dataset.searchReady = '1';

    const colCount =
      table.querySelectorAll('thead th').length ||
      (dataRows[0] ? dataRows[0].children.length : 1);

    const toolbar = document.createElement('div');
    toolbar.className = 'table-toolbar';

    const input = document.createElement('input');
    input.type = 'search';
    input.className = 'table-search-input';
    input.placeholder = 'Tabloda ara...';
    input.setAttribute('aria-label', 'Tabloda ara');

    const searchBtn = document.createElement('button');
    searchBtn.type = 'button';
    searchBtn.className = 'btn btn-sm table-search-btn';
    searchBtn.textContent = 'Ara';

    const clearBtn = document.createElement('button');
    clearBtn.type = 'button';
    clearBtn.className = 'btn btn-sm btn-outline table-clear-btn';
    clearBtn.textContent = 'Temizle';
    clearBtn.style.display = 'none';

    const countBadge = document.createElement('span');
    countBadge.className = 'table-count-badge';
    countBadge.textContent = `${dataRows.length} kayıt`;

    const emptyRow = document.createElement('tr');
    emptyRow.className = 'table-empty-row';
    emptyRow.style.display = 'none';
    const emptyCell = document.createElement('td');
    emptyCell.colSpan = colCount;
    emptyCell.textContent = 'Aramanızla eşleşen kayıt bulunamadı.';
    emptyRow.appendChild(emptyCell);
    tbody.appendChild(emptyRow);

    function applyFilter() {
      const q = norm(input.value);
      let visible = 0;

      dataRows.forEach(function (row) {
        if (!q) {
          row.style.display = '';
          visible++;
          return;
        }
        const matched = norm(row.textContent).includes(q);
        row.style.display = matched ? '' : 'none';
        if (matched) visible++;
      });

      emptyRow.style.display = visible === 0 ? '' : 'none';
      clearBtn.style.display = q ? '' : 'none';
      countBadge.textContent = q
        ? `${visible} / ${dataRows.length} kayıt`
        : `${dataRows.length} kayıt`;
    }

    input.addEventListener('input', applyFilter);
    input.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        applyFilter();
      } else if (e.key === 'Escape') {
        input.value = '';
        applyFilter();
      }
    });
    searchBtn.addEventListener('click', applyFilter);
    clearBtn.addEventListener('click', function () {
      input.value = '';
      applyFilter();
      input.focus();
    });

    toolbar.appendChild(input);
    toolbar.appendChild(searchBtn);
    toolbar.appendChild(clearBtn);
    toolbar.appendChild(countBadge);

    wrapper.parentNode.insertBefore(toolbar, wrapper);
  }

  function init() {
    document.querySelectorAll('.table-scroll').forEach(enhanceTable);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
