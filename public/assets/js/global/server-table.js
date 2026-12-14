// A list that the server sends one page at a time. It looks and behaves like
// the client-side lists (see table.js), including CSV of every matching row.
function serverTable(selector, columns) {
    function exportAllRows(e, dt, button, config) {
        const self = this;

        dt.one('preXhr.dt', function (event, settings, data) {
            data.start = 0;
            data.length = -1;
        });
        dt.one('draw.dt', function () {
            $.fn.dataTable.ext.buttons.csvHtml5.action.call(self, e, dt, button, config);
            // Back to the page the user was on.
            setTimeout(() => dt.ajax.reload(null, false), 0);
        });
        dt.ajax.reload(null, false);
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
