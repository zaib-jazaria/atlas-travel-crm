export async function readXlsxRows(file: File, maxRows = 1000, dateFormat: 'iso' | 'dmy' = 'iso'): Promise<string[][]> {
    if (!file.name.toLowerCase().endsWith('.xlsx')) {
        throw new Error('Choose an .xlsx workbook.');
    }
    if (file.size > 5 * 1024 * 1024) {
        throw new Error('XLSX files must be 5 MB or smaller.');
    }

    const { default: ExcelJS } = await import('exceljs');
    const workbook = new ExcelJS.Workbook();
    await workbook.xlsx.load(await file.arrayBuffer());
    const sheet = workbook.worksheets[0];
    if (!sheet) {
        throw new Error('The workbook has no worksheet.');
    }
    if (sheet.rowCount > maxRows + 1) {
        throw new Error(`Import up to ${maxRows} data rows per batch.`);
    }

    const rows: string[][] = [];
    sheet.eachRow({ includeEmpty: false }, (row) => {
        const values: unknown[] = Array.isArray(row.values) ? row.values.slice(1) : Object.values(row.values);
        rows.push(values.map((value: unknown) => {
            if (value === null || value === undefined) return '';
            if (typeof value === 'object' && value !== null && 'text' in value) return String(value.text ?? '').trim();
            if (typeof value === 'object' && value !== null && 'result' in value) return String(value.result ?? '').trim();
            if (value instanceof Date) {
                if (dateFormat === 'dmy') {
                    const day = String(value.getUTCDate()).padStart(2, '0');
                    const month = String(value.getUTCMonth() + 1).padStart(2, '0');
                    const date = `${day}/${month}/${value.getUTCFullYear()}`;
                    const hours = value.getUTCHours();
                    const minutes = value.getUTCMinutes();
                    return hours || minutes ? `${date} ${String(hours).padStart(2, '0')}:${String(minutes).padStart(2, '0')}` : date;
                }
                return value.toISOString().slice(0, 10);
            }
            return String(value).trim();
        }));
    });
    return rows;
}

export async function downloadXlsxTemplate(headers: string[], filename: string, columnFormats: Record<number, string> = {}): Promise<void> {
    const { default: ExcelJS } = await import('exceljs');
    const workbook = new ExcelJS.Workbook();
    const sheet = workbook.addWorksheet('Import');
    sheet.addRow(headers);
    sheet.getRow(1).font = { bold: true };
    sheet.views = [{ state: 'frozen', ySplit: 1 }];
    for (const [column, format] of Object.entries(columnFormats)) {
        sheet.getColumn(Number(column)).numFmt = format;
    }
    const blob = new Blob([await workbook.xlsx.writeBuffer()], {
        type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    });
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    anchor.click();
    URL.revokeObjectURL(url);
}
