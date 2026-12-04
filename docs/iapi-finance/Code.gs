/** IAPI finance: synchronizes only the three editable day-cost fields in this workbook.
 * @OnlyCurrentDoc
 */
function onEdit(e) {
  if (!e || !e.range || !e.source || e.source.getId() !== '1WFy1bkWy-0FKnYxNFjvmdrs1OBibQwTiYf4GezJUFdQ') return;
  const sh = e.range.getSheet();
  if (iapiCheckPaymentFilter_(e)) return;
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

const IAPI_DECEMBER_METHOD_PICKER = 'IAPI_December_Payment_Filter';
const IAPI_METHOD_PROMPT = 'აირჩიე მეთოდი';
const IAPI_TRANSFER_BANKS = [
  ['საბანკო გადარიცხვა — საქართველოს ბანკი', 'საქართველოს|საქ[. ]*ბანკ|[—–-] *საქ[. ]*$|(^|[^a-z])bog([^a-z]|$)'],
  ['საბანკო გადარიცხვა — თიბისი', 'თიბის|თბს|(^|[^a-z])tbc([^a-z]|$)'],
  ['საბანკო გადარიცხვა — კრედო', 'კრედო|(^|[^a-z])credo([^a-z]|$)'],
];

function iapiSheetString_(value) {
  return '"' + String(value).replace(/"/g, '""') + '"';
}

function iapiCheckPaymentFilter_(e) {
  const selector = e.source.getRangeByName(IAPI_DECEMBER_METHOD_PICKER);
  if (!selector || e.range.getNumRows() !== 1 || e.range.getNumColumns() !== 1
      || selector.getSheet().getSheetId() !== e.range.getSheet().getSheetId()
      || selector.getA1Notation() !== e.range.getA1Notation()) return false;

  const filter = selector.getSheet().getFilter();
  if (!filter) {
    e.source.toast('გადახდის ფილტრი ვერ გაიხსნა.');
    return true;
  }
  const choice = String(e.value || '');
  const column = selector.getColumn();
  if (!choice || choice === IAPI_METHOD_PROMPT) {
    filter.removeColumnFilterCriteria(column);
    return true;
  }

  const row = filter.getRange().getRow() + 1;
  const shown = 'TO_TEXT($F' + row + ')';
  const code = 'LOWER(TRIM(TO_TEXT($Y' + row + ')))';
  const order = 'REGEXMATCH(TO_TEXT($T' + row + '),"^delivery:")';
  const bank = IAPI_TRANSFER_BANKS.find(item => item[0] === choice);
  const predicate = bank
    ? 'AND(OR(' + code + '="transfer",REGEXMATCH(' + shown + ',"^საბანკო გადარიცხვა")),REGEXMATCH(LOWER(' + shown + '),' + iapiSheetString_(bank[1]) + '))'
    : 'EXACT(' + shown + ',' + iapiSheetString_(choice) + ')';
  const condition = '=OR(NOT(' + order + '),' + predicate + ')';
  filter.setColumnFilterCriteria(column, SpreadsheetApp.newFilterCriteria().whenFormulaSatisfied(condition).build());
  return true;
}

function onOpen(e) {
  if (!e || !e.source) return;
  const selector = e.source.getRangeByName(IAPI_DECEMBER_METHOD_PICKER);
  if (!selector) return;
  const sheet = selector.getSheet();
  const start = selector.getRow() + 1;
  const height = sheet.getLastRow() - start + 1;
  if (height < 1) return;

  const methods = sheet.getRange(start, 6, height, 1).getDisplayValues();
  const orderIds = sheet.getRange(start, 20, height, 1).getDisplayValues();
  const codes = sheet.getRange(start, 25, height, 1).getDisplayValues();
  const choices = new Set();
  for (let i = 0; i < height; i++) {
    const name = methods[i][0].trim();
    if (!name || !orderIds[i][0].startsWith('delivery:')) continue;
    const code = codes[i][0].trim().toLowerCase();
    const bank = code === 'transfer' || name.startsWith('საბანკო გადარიცხვა')
      ? IAPI_TRANSFER_BANKS.find(item => new RegExp(item[1]).test(name.toLowerCase()))
      : null;
    choices.add(bank ? bank[0] : name);
  }
  const current = selector.getDisplayValue();
  if (current && current !== IAPI_METHOD_PROMPT) choices.add(current);
  const items = [IAPI_METHOD_PROMPT, ...Array.from(choices).sort((a, b) => a.localeCompare(b, 'ka'))];
  const prior = selector.getDataValidation();
  const existing = prior ? prior.getCriteriaValues()[0] : null;
  if (Array.isArray(existing) && existing.length === items.length && items.every(item => existing.includes(item))) return;
  selector.setDataValidation(SpreadsheetApp.newDataValidation().requireValueInList(items, true).setAllowInvalid(false).build());
}
