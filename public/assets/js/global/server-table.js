// A list that the server sends one page at a time. It looks and behaves like
// the client-side lists (see table.js), including CSV of every matching row.
function serverTable(selector, columns) {
    const BATCH = 1000;

    // The text a cell shows. The server sends HTML-escaped values.
    function cellText(column, row) {
        const value = column.render ? column.render(null, 'display', row) : row[column.data];

        return new DOMParser().parseFromString(String(value ?? ''), 'text/html').body.textContent.trim();
    }

    function csvLine(values) {
        return values.map((value) => '"' + value.replace(/"/g, '""') + '"').join(',');
    }

    function download(dt, lines) {
        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8' }));
        link.download = document.title.replace(/[^a-zA-Z0-9_¡-￿\.,\-_ !\(\)]/g, '').trim() + '.csv';
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    }

    // Fetches the matching rows in batches, with the current search and sort.
    // The table on screen is not touched.
    async function exportAllRows(e, dt) {
        const button = this;
        const params = dt.ajax.params();
        const lines = [csvLine(dt.columns().header().toArray().map((cell) => cell.textContent.trim()))];

        button.processing(true);
        button.disable();

        try {
            for (let start = 0, total = 1; start < total; start += BATCH) {
                const page = await $.getJSON(window.location.href, { ...params, start, length: BATCH });

                if (page.error || !Array.isArray(page.data)) {
                    throw new Error('export failed');
                }

                total = page.recordsFiltered;
                page.data.forEach((row) => lines.push(csvLine(columns.map((column) => cellText(column, row)))));
            }

            download(dt, lines);
        } catch (error) {
            alert('The CSV could not be downloaded. Please try again.');
        } finally {
            button.processing(false);
            button.enable();
        }
    }

    return $(selector).DataTable({
        dom: 'Bfrtip',
        responsive: true,
        autoWidth: false,
        processing: true,
        serverSide: true,
        searchDelay: 400,
        ajax: window.location.href,
        columns: columns.map((column) => Object.assign({ name: column.data || 'action', defaultContent: '' }, column)),
        buttons: [{ extend: 'csv', action: exportAllRows }, 'colvis'],
    });
}
