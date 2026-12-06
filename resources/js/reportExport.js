import { saveCanvasImage, saveCanvasPagesPdf } from './profitLossExport';

function wrap(context, text, width) {
  const lines = [''];
  for (const character of String(text ?? '')) {
    const last = lines.length - 1;
    if (character === '\n' || context.measureText(lines[last] + character).width > width) lines.push(character === '\n' ? '' : character);
    else lines[last] += character;
  }
  return lines;
}

export async function saveStandardReport({ root, company, title, subtitle, summary, generated, filename, format, compact = false }) {
  await document.fonts.ready;
  const tables = [...root.querySelectorAll('table')];
  const columnCount = Math.max(1, ...tables.map(table => Math.max(1, ...[...table.rows].map(row => row.cells.length))));
  const width = compact ? Math.max(1600, columnCount * 115 + 48) : Math.max(1500, columnCount * 180 + 80);
  const height = compact ? Math.round(width * 842 / 595) : 1200;
  const inset = compact ? 24 : 40;
  const padding = compact ? 5 : 12;
  const lineHeight = compact ? 21 : 23;
  let headers = [];
  const pages = [];
  let context;
  let y;
  function page() {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    context = canvas.getContext('2d');
    context.fillStyle = '#fff';
    context.fillRect(0, 0, width, height);
    context.fillStyle = '#6556d9';
    context.fillRect(40, 30, width - 80, 116);
    context.fillStyle = '#fff';
    context.textAlign = 'center';
    context.font = '700 25px Arial, sans-serif';
    context.fillText(company, width / 2, 69, width - 120);
    context.font = '600 20px Arial, sans-serif';
    context.fillText(title, width / 2, 103, width - 120);
    context.font = '15px Arial, sans-serif';
    context.fillText(subtitle, width / 2, 131, width - 120);
    context.fillStyle = '#77778e';
    context.textAlign = 'left';
    context.fillText(`${generated} · ${pages.length + 1}`, 40, height - 25, width - 80);
    pages.push(canvas);
    y = 170;
  }
  function layout(values, header = false) {
    const cellWidth = (width - 2 * inset) / values.length;
    const font = `${header ? '700' : '400'} ${compact ? 19 : 16}px Arial, sans-serif`;
    context.font = font;
    const lines = values.map(value => wrap(context, value, cellWidth - 2 * padding));
    const rowHeight = Math.max(compact ? 28 : 40, Math.max(...lines.map(value => value.length)) * lineHeight + (compact ? 7 : 18));
    return { cellWidth, font, lines, rowHeight, header };
  }
  function draw({ cellWidth, font, lines, rowHeight, header }) {
    context.font = font;
    context.fillStyle = header ? '#edeaff' : '#faf9fe';
    context.fillRect(inset, y, width - 2 * inset, rowHeight);
    context.fillStyle = '#414154';
    lines.forEach((cell, index) => cell.forEach((line, lineIndex) => context.fillText(line, inset + padding + index * cellWidth, y + (compact ? 20 : 26) + lineIndex * lineHeight)));
    context.strokeStyle = '#e7e4f2';
    context.strokeRect(inset, y, width - 2 * inset, rowHeight);
    y += rowHeight;
  }
  function row(current) {
    if (y + current.rowHeight > height - 65) {
      page();
      headers.forEach(draw);
    }
    draw(current);
  }
  const cells = element => [...element.cells].map(cell => (cell.querySelector(compact ? '.report-heading-compact' : '.report-heading-full')?.textContent ?? cell.textContent).trim().replace(/\s+/g, ' '));
  page();
  for (const line of summary) row(layout([line]));
  y += 15;
  for (const table of tables) {
    const ownRows = [...table.rows].filter(element => element.closest('table') === table);
    headers = ownRows.filter(element => element.parentElement.tagName === 'THEAD').map(element => layout(cells(element), true));
    const body = ownRows.filter(element => element.parentElement.tagName !== 'THEAD' && element.cells.length);
    const headerHeight = headers.reduce((total, header) => total + header.rowHeight, 0);
    let remaining = body;
    if (body.length) {
      const first = layout(cells(body[0]));
      if (y + headerHeight + first.rowHeight > height - 65) page();
      headers.forEach(draw);
      draw(first);
      remaining = body.slice(1);
    } else {
      headers.forEach(draw);
    }
    for (const element of remaining) row(layout(cells(element)));
    headers = [];
    y += 20;
  }
  if (format === 'pdf') saveCanvasPagesPdf(pages, filename);
  else for (let index = 0; index < pages.length; index++) await saveCanvasImage(pages[index], pages.length > 1 ? `${filename}-${index + 1}` : filename);
}
