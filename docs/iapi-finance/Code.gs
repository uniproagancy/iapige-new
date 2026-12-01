/** IAPI finance: synchronizes only the three editable day-cost fields in this workbook.
 * @OnlyCurrentDoc
 */
function onEdit(e) {
  if (!e || !e.range || !e.source || e.source.getId() !== '1WFy1bkWy-0FKnYxNFjvmdrs1OBibQwTiYf4GezJUFdQ') return;
  const sh = e.range.getSheet();
  if (![30112027,321055282].includes(sh.getSheetId())) return;
  const firstRow = Math.max(8, e.range.getRow());
  const lastRow = e.range.getLastRow();
  const firstCol = Math.max(8, e.range.getColumn());
  const lastCol = Math.min(10, e.range.getLastColumn());
  if (firstRow > lastRow || firstCol > lastCol) return;
  const lock = LockService.getDocumentLock();
  if (!lock.tryLock(7000)) { e.source.toast('ხარჯი ვერ დამუშავდა. ხელახლა ჩაწერეთ.','IAPI',5); return; }
  try {
    const entered = e.range.getValues();
    const inputFormulas = e.range.getFormulas();
    for (let row=firstRow; row<=lastRow; row++) {
      const day = sh.getRange(row,1).getDisplayValue();
      if (!/^\d{2}\.\d{2}\.\d{4}$/.test(day)) continue;
      for (let col=firstCol; col<=lastCol; col++) {
        const target = iapiExpenseCell_(e.source, sh.getSheetId(), day, col);
        if (!target) continue;
        const value = entered[row-e.range.getRow()][col-e.range.getColumn()];
        const ownFormula = inputFormulas[row-e.range.getRow()][col-e.range.getColumn()];
        if (!ownFormula && value === '') target.clearContent();
        else if (!ownFormula && typeof value === 'number' && Number.isFinite(value) && value >= 0) target.setValue(value);
        else e.source.toast('ხარჯი უნდა იყოს ნულზე მეტი ან ტოლი რიცხვი.','IAPI',5);
        const safeName = target.getSheet().getName().replace(/'/g,"''");
        sh.getRange(row,col).setFormula("='"+safeName+"'!"+target.getA1Notation());
      }
    }
    SpreadsheetApp.flush();
  } finally { lock.releaseLock(); }
}
function iapiExpenseCell_(ss, summaryId, day, col) {
  if (summaryId === 30112027) {
    if (day !== '30.11.2026') return null;
    const month = ss.getSheets().find(s => s.getSheetId() === 30112026);
    if (!month) return null;
    const label = {8:'საწვავი / მძღოლი',9:'რეკლამა / ბუსტი',10:'სხვა დამატებითი ხარჯი'}[col];
    const values = month.getRange(1,1,month.getLastRow(),1).getDisplayValues();
    const at = values.findIndex(r => r[0] === label);
    return at < 0 ? null : month.getRange(at+1,4);
  }
  const parts=day.split('.');
  const months=['იანვარი','თებერვალი','მარტი','აპრილი','მაისი','ივნისი','ივლისი','აგვისტო','სექტემბერი','ოქტომბერი','ნოემბერი','დეკემბერი'];
  const source=ss.getSheetByName(months[Number(parts[1])-1]+' '+parts[2]);
  if (!source) return null;
  const values=source.getRange(1,1,source.getLastRow(),1).getDisplayValues();
  for(let i=1;i<values.length;i++) {
    if(values[i-1][0]==='დღის ჯამი' && values[i][0]===day) return source.getRange(i+1,{8:10,9:11,10:6}[col]);
  }
  return null;
}
