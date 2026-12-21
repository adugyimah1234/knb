import { apiDownload, apiRequest, type PaginatedData } from '@/lib/retail-api'

export type AccountType = 'asset' | 'liability' | 'equity' | 'income' | 'expense'

export type LedgerAccount = {
  id: number
  parent_id: number | null
  code: string
  name: string
  type: AccountType
  currency: string
  is_active: boolean
  parent?: Pick<LedgerAccount, 'id' | 'code' | 'name'> | null
}

export type FiscalPeriod = {
  id: number
  name: string
  starts_on: string
  ends_on: string
  status: 'open' | 'closed'
  creator?: { id: number; name: string } | null
  closer?: { id: number; name: string } | null
}

export type JournalLine = {
  id?: number
  ledger_account_id: number
  currency_code?: string
  debit: string
  credit: string
  description?: string | null
  account?: Pick<LedgerAccount, 'id' | 'code' | 'name'> | null
}

export type JournalEntry = {
  id: number
  entry_number: string
  fiscal_period_id: number
  entry_date: string
  description: string
  status: 'draft' | 'posted'
  reversal_of_id: number | null
  fiscal_period?: Pick<FiscalPeriod, 'id' | 'name'> | null
  creator?: { id: number; name: string } | null
  poster?: { id: number; name: string } | null
  lines: JournalLine[]
}

export type PostingRule = {
  id: number
  event_key: string
  amount_key: string
  side: 'debit' | 'credit'
  ledger_account_id: number
  cost_centre_id: number | null
  is_active: boolean
  account?: Pick<LedgerAccount, 'id' | 'code' | 'name' | 'type'> | null
}

export type CurrencyRecord = {
  code: string
  name: string
  is_base: boolean
  is_active: boolean
}

export type CurrencyRevaluationItem = {
  id: number
  currency_code: string
  exchange_rate: string
  foreign_balance: string
  previous_base_balance: string
  revalued_base_balance: string
  difference_base: string
  account?: Pick<LedgerAccount, 'id' | 'code' | 'name'> | null
}

export type CurrencyRevaluationRun = {
  id: number
  as_of: string
  journal_entry_id: number | null
  journal_entry?: JournalEntry | null
  items: CurrencyRevaluationItem[]
}

export type InventoryValuationSetting = {
  ledger_account_ids: number[]
  configurator?: { id: number; name: string } | null
}

export type InventoryValuationReport = {
  currency: string
  valuation_method: string
  inventory_value: string
  ledger_balance: string
  variance: string
  status: 'reconciled' | 'variance'
  alert: boolean
  unpriced_stock_quantity: string
  inventory_ledger_accounts: { id: number; code: string; name: string; balance: string }[]
  ledger_account_ids: number[]
}

export type InventoryValuationReconciliation = {
  id: number
  reconciliation_date: string
  ledger_account_ids: number[]
  inventory_value: string
  ledger_balance: string
  variance: string
  unpriced_stock_quantity: string
  status: 'reconciled' | 'variance'
  computed_at: string
}

export type TaxReturnReport = {
  period_start: string
  period_end: string
  currency: string
  sales_taxable_base: string
  returns_taxable_base: string
  net_taxable_base: string
  sales_tax: string
  returns_tax: string
  net_tax_due: string
  gra_submission: 'not_submitted'
  rates: {
    code: string
    name: string
    rates: string[]
    sales_taxable_base: string
    returns_taxable_base: string
    taxable_base: string
    sales_tax: string
    returns_tax: string
    output_tax: string
    tax_due: string
  }[]
  note: string
}

export type PostingEvent = {
  id: number
  event_key: string
  source_type: string
  source_id: number
  occurred_on: string
  currency_code: string
  amounts: Record<string, string>
  status: 'pending' | 'posted'
  last_error: string | null
  attempts: number
  journal_entry?: Pick<JournalEntry, 'id' | 'entry_number' | 'status' | 'entry_date'> | null
  created_at: string
}

export type IncomeStatement = {
  from: string
  to: string
  income: string
  expenses: string
  net_income: string
  accounts: { ledger_account_id: number; code: string; name: string; type: AccountType; amount: string }[]
}

export type BalanceSheet = {
  as_of: string
  assets: string
  liabilities: string
  equity: string
  current_earnings: string
  liabilities_and_equity: string
  accounts: { ledger_account_id: number; code: string; name: string; type: AccountType; balance: string }[]
}

export type TrialBalance = {
  as_of: string
  total_debit: string
  total_credit: string
  accounts: {
    ledger_account_id: number
    code: string
    name: string
    type: AccountType
    debit: string
    credit: string
    balance: string
  }[]
}

export type SupplierBill = {
  id: number
  bill_number: string
  supplier_invoice_number: string
  supplier_id: number
  purchase_order_id: number
  bill_date: string
  due_date: string
  currency_code: string
  subtotal: string
  tax_total: string
  total: string
  amount_paid: string
  amount_credited: string
  amount_due: string
  status: 'draft' | 'approved' | 'partially_paid' | 'paid' | 'settled'
  supplier?: { id: number; name: string }
  purchase_order?: { id: number; order_number: string }
  debit_notes?: SupplierDebitNote[]
}

export type SupplierDebitNote = {
  id: number
  debit_note_number: string
  supplier_reference: string
  counter_account_id: number
  issued_on: string
  amount: string
  reason: string
  status: 'draft' | 'approved'
  counter_account?: Pick<LedgerAccount, 'id' | 'code' | 'name'>
}

export type PayablesAging = {
  as_of: string
  bills: {
    supplier_bill_id: number
    bill_number: string
    supplier_invoice_number: string
    supplier_id: number
    supplier_name: string
    bill_date: string
    due_date: string
    currency_code: string
    total: string
    paid: string
    credited: string
    outstanding: string
    days_past_due: number
    bucket: 'current' | 'days_1_30' | 'days_31_60' | 'days_61_90' | 'days_over_90'
  }[]
  totals: {
    currency_code: string
    current: string
    days_1_30: string
    days_31_60: string
    days_61_90: string
    days_over_90: string
    total: string
  }[]
}

export type FixedAsset = {
  id: number
  asset_number: string
  fixed_asset_account_id: number
  accumulated_depreciation_account_id: number
  name: string
  category: string | null
  acquisition_date: string
  cost: string
  residual_value: string
  useful_life_months: number
  depreciation_method: 'straight_line' | 'reducing_balance'
  reducing_balance_rate: string | null
  currency_code: string
  accumulated_depreciation: string
  status: 'draft' | 'active' | 'disposed'
  asset_account?: Pick<LedgerAccount, 'id' | 'code' | 'name'>
  approver?: { id: number; name: string } | null
  acquisition_journal?: Pick<JournalEntry, 'id' | 'entry_number' | 'entry_date' | 'status'> | null
}

export type FixedAssetDepreciationRun = {
  id: number
  period_end: string
  status: string
  journal_entry?: Pick<JournalEntry, 'id' | 'entry_number' | 'entry_date' | 'status'> | null
  items_count: number
}

export type RecurringJournal = {
  id: number
  name: string
  description: string
  frequency: 'monthly' | 'quarterly' | 'annually'
  starts_on: string
  ends_on: string | null
  next_run_on: string | null
  is_active: boolean
  lines: {
    id: number
    ledger_account_id: number
    currency_code: string
    debit: string
    credit: string
    description: string | null
    account?: Pick<LedgerAccount, 'id' | 'code' | 'name'> | null
  }[]
}

export type BankLedgerAccount = {
  id: number
  name: string
  bank_name: string
  account_name: string
  account_number_masked: string | null
  branch: string | null
  currency: string
  ledger_account_id: number
  ledger_account?: Pick<LedgerAccount, 'id' | 'code' | 'name'>
  current_balance: string
  is_active: boolean
}

export type BankStatement = {
  id: number
  bank_account_id: number
  statement_reference: string
  period_start: string
  period_end: string
  opening_balance: string
  closing_balance: string
  status: 'imported' | 'reconciled'
  lines_count?: number
  matched_lines_count?: number
  lines?: BankStatementLine[]
}

export type BankStatementLine = {
  id: number
  transaction_date: string
  amount: string
  reference: string | null
  description: string | null
  journal_entry_line_id: number | null
  journal_entry_line?: {
    id: number
    entry?: Pick<JournalEntry, 'id' | 'entry_number' | 'entry_date' | 'description' | 'status'>
  } | null
}

export type JournalAttachment = {
  id: number
  journal_entry_id: number
  original_name: string
  mime_type: string
  size_bytes: number
  uploader?: { id: number; name: string } | null
  created_at: string
}

export const getLedgerAccounts = () => apiRequest<PaginatedData<LedgerAccount>>('/accounting/accounts?per_page=100')

export const getCurrencies = () => apiRequest<CurrencyRecord[]>('/currencies')

export const createLedgerAccount = (payload: { code: string; name: string; type: AccountType; currency?: string }) =>
  apiRequest<LedgerAccount>('/accounting/accounts', {
    method: 'POST',
    body: JSON.stringify(payload)
  })

export const getFiscalPeriods = () => apiRequest<PaginatedData<FiscalPeriod>>('/accounting/periods?per_page=100')

export const createFiscalPeriod = (payload: Pick<FiscalPeriod, 'name' | 'starts_on' | 'ends_on'>) =>
  apiRequest<FiscalPeriod>('/accounting/periods', {
    method: 'POST',
    body: JSON.stringify(payload)
  })

export const closeFiscalPeriod = (periodId: number) =>
  apiRequest<FiscalPeriod>(`/accounting/periods/${periodId}/close`, {
    method: 'POST',
    body: JSON.stringify({})
  })

export const createYearEndClose = (periodId: number, retainedEarningsAccountId: number) =>
  apiRequest<JournalEntry>(`/accounting/periods/${periodId}/year-end-close`, {
    method: 'POST',
    body: JSON.stringify({ retained_earnings_account_id: retainedEarningsAccountId })
  })

export const getJournalEntries = (status?: JournalEntry['status']) => {
  const search = new URLSearchParams({ per_page: '50' })

  if (status) search.set('status', status)

  return apiRequest<PaginatedData<JournalEntry>>(`/accounting/journals?${search.toString()}`)
}

export const createJournalEntry = (
  payload: {
    fiscal_period_id: number
    entry_date: string
    description: string
    lines: JournalLine[]
  },
  idempotencyKey: string
) =>
  apiRequest<JournalEntry>('/accounting/journals', {
    method: 'POST',
    headers: { 'Idempotency-Key': idempotencyKey },
    body: JSON.stringify(payload)
  })

export const postJournalEntry = (journalId: number) =>
  apiRequest<JournalEntry>(`/accounting/journals/${journalId}/post`, {
    method: 'POST',
    body: JSON.stringify({})
  })

export const getPostingRules = (eventKey: PostingRule['event_key']) =>
  apiRequest<PostingRule[]>(`/accounting/posting-rules?event_key=${eventKey}`)

export const createPostingRule = (payload: {
  event_key: PostingRule['event_key']
  amount_key: string
  side: PostingRule['side']
  ledger_account_id: number
}) =>
  apiRequest<PostingRule>('/accounting/posting-rules', {
    method: 'POST',
    body: JSON.stringify(payload)
  })

export const updatePostingRule = (ruleId: number, payload: { ledger_account_id?: number; is_active?: boolean }) =>
  apiRequest<PostingRule>(`/accounting/posting-rules/${ruleId}`, {
    method: 'PATCH',
    body: JSON.stringify(payload)
  })

export const getPostingEvents = (status?: PostingEvent['status']) => {
  const search = new URLSearchParams({ per_page: '50' })

  if (status) search.set('status', status)

  return apiRequest<PaginatedData<PostingEvent>>(`/accounting/posting-events?${search.toString()}`)
}

export const retryPostingEvent = (eventId: number) =>
  apiRequest<PostingEvent>(`/accounting/posting-events/${eventId}/retry`, {
    method: 'POST',
    body: JSON.stringify({})
  })

export const getCurrencyRevaluations = () =>
  apiRequest<CurrencyRevaluationRun[]>('/accounting/currency-revaluations')

export const createCurrencyRevaluation = (payload: {
  as_of: string
  fx_gain_account_id: number
  fx_loss_account_id: number
}) =>
  apiRequest<CurrencyRevaluationRun>('/accounting/currency-revaluations', {
    method: 'POST',
    body: JSON.stringify(payload)
  })

export const getInventoryValuationSettings = () =>
  apiRequest<InventoryValuationSetting | null>('/accounting/inventory-valuation/settings')

export const saveInventoryValuationSettings = (ledgerAccountIds: number[]) =>
  apiRequest<InventoryValuationSetting>('/accounting/inventory-valuation/settings', {
    method: 'PUT',
    body: JSON.stringify({ ledger_account_ids: ledgerAccountIds })
  })

export const getInventoryValuation = (ledgerAccountIds?: number[]) => {
  const search = new URLSearchParams()

  ledgerAccountIds?.forEach(id => search.append('ledger_account_ids[]', String(id)))
  const query = search.toString()

  return apiRequest<InventoryValuationReport>(`/accounting/reports/inventory-valuation${query ? `?${query}` : ''}`)
}

export const getInventoryValuationReconciliations = () =>
  apiRequest<InventoryValuationReconciliation[]>('/accounting/reports/inventory-valuation/reconciliations')

export const getTaxReturnReport = (periodStart: string, periodEnd: string) => {
  const search = new URLSearchParams({ period_start: periodStart, period_end: periodEnd })

  return apiRequest<TaxReturnReport>(`/accounting/reports/tax-return?${search.toString()}`)
}

export const getSupplierBills = () =>
  apiRequest<PaginatedData<SupplierBill>>('/accounting/supplier-bills?per_page=100')

export const createSupplierBill = (payload: {
  supplier_id: number
  purchase_order_id: number
  supplier_invoice_number: string
  bill_date: string
  due_date: string
  tax_total: string
  lines: { purchase_receipt_item_id: number; quantity: string }[]
}) =>
  apiRequest<SupplierBill>('/accounting/supplier-bills', { method: 'POST', body: JSON.stringify(payload) })

export const approveSupplierBill = (billId: number) =>
  apiRequest<SupplierBill>(`/accounting/supplier-bills/${billId}/approve`, { method: 'POST', body: '{}' })

export const settleSupplierBill = (
  billId: number,
  payload: {
    settled_on: string
    method: 'bank_transfer' | 'cash' | 'mobile_money' | 'card' | 'other'
    reference?: string
    amount: string
    ledger_account_id: number
  }
) =>
  apiRequest(`/accounting/supplier-bills/${billId}/settlements`, {
    method: 'POST',
    body: JSON.stringify(payload)
  })

export const createSupplierDebitNote = (
  billId: number,
  payload: { supplier_reference: string; counter_account_id: number; issued_on: string; amount: string; reason: string }
) =>
  apiRequest<SupplierDebitNote>(`/accounting/supplier-bills/${billId}/debit-notes`, {
    method: 'POST',
    body: JSON.stringify(payload)
  })

export const approveSupplierDebitNote = (billId: number, debitNoteId: number) =>
  apiRequest<SupplierDebitNote>(
    `/accounting/supplier-bills/${billId}/debit-notes/${debitNoteId}/approve`,
    { method: 'POST', body: '{}' }
  )

export const getPayablesAging = () => apiRequest<PayablesAging>('/accounting/reports/payables-aging')

export const getFixedAssets = () =>
  apiRequest<PaginatedData<FixedAsset>>('/accounting/fixed-assets?per_page=100')

export const createFixedAsset = (payload: {
  name: string
  category?: string
  acquisition_date: string
  cost: string
  residual_value: string
  useful_life_months: number
  depreciation_method: FixedAsset['depreciation_method']
  reducing_balance_rate?: string
  currency_code: string
  fixed_asset_account_id: number
  accumulated_depreciation_account_id: number
  depreciation_expense_account_id: number
  funding_account_id: number
}) =>
  apiRequest<FixedAsset>('/accounting/fixed-assets', { method: 'POST', body: JSON.stringify(payload) })

export const approveFixedAsset = (assetId: number) =>
  apiRequest<FixedAsset>(`/accounting/fixed-assets/${assetId}/approve`, { method: 'POST', body: '{}' })

export const disposeFixedAsset = (
  assetId: number,
  payload: {
    disposed_on: string
    proceeds: string
    proceeds_account_id: number
    gain_account_id: number
    loss_account_id: number
  }
) =>
  apiRequest<FixedAsset>(`/accounting/fixed-assets/${assetId}/dispose`, {
    method: 'POST',
    body: JSON.stringify(payload)
  })

export const getFixedAssetDepreciationRuns = () =>
  apiRequest<PaginatedData<FixedAssetDepreciationRun>>('/accounting/fixed-assets/depreciation-runs?per_page=50')

export const runFixedAssetDepreciation = (periodEnd: string) =>
  apiRequest<FixedAssetDepreciationRun>('/accounting/fixed-assets/depreciation-runs', {
    method: 'POST',
    body: JSON.stringify({ period_end: periodEnd })
  })

export const getRecurringJournals = () =>
  apiRequest<PaginatedData<RecurringJournal>>('/accounting/recurring-journals?per_page=100')

export const createRecurringJournal = (payload: {
  name: string
  description: string
  frequency: RecurringJournal['frequency']
  starts_on: string
  ends_on?: string
  lines: {
    ledger_account_id: number
    currency_code: string
    debit: string
    credit: string
    description?: string
  }[]
}) =>
  apiRequest<RecurringJournal>('/accounting/recurring-journals', { method: 'POST', body: JSON.stringify(payload) })

export const updateRecurringJournal = (journalId: number, isActive: boolean) =>
  apiRequest<RecurringJournal>(`/accounting/recurring-journals/${journalId}`, {
    method: 'PATCH',
    body: JSON.stringify({ is_active: isActive })
  })

export const generateRecurringJournal = (journalId: number) =>
  apiRequest<JournalEntry>(`/accounting/recurring-journals/${journalId}/generate`, {
    method: 'POST',
    body: '{}'
  })

export const getJournalAttachments = (journalId: number) =>
  apiRequest<PaginatedData<JournalAttachment>>(`/accounting/journals/${journalId}/attachments?per_page=100`)

export const uploadJournalAttachment = (journalId: number, file: File) => {
  const formData = new FormData()

  formData.set('file', file)

  return apiRequest<JournalAttachment>(`/accounting/journals/${journalId}/attachments`, {
    method: 'POST',
    body: formData
  })
}

export const downloadJournalAttachment = (journalId: number, attachmentId: number) =>
  apiDownload(`/accounting/journals/${journalId}/attachments/${attachmentId}/download`)

export const getBankLedgerAccounts = () =>
  apiRequest<PaginatedData<BankLedgerAccount>>('/accounting/bank-accounts?active=1&per_page=100')

export const createBankLedgerAccount = (payload: {
  name: string
  bank_name: string
  account_name: string
  account_number?: string
  branch?: string
  currency: string
  ledger_account_id: number
}) =>
  apiRequest<BankLedgerAccount>('/accounting/bank-accounts', { method: 'POST', body: JSON.stringify(payload) })

export const getBankStatements = (bankAccountId: number) =>
  apiRequest<PaginatedData<BankStatement>>(
    `/accounting/bank-accounts/${bankAccountId}/statements?per_page=100`
  )

export const importBankStatement = async (
  bankAccountId: number,
  payload: {
    statement_reference: string
    period_start: string
    period_end: string
    opening_balance: string
    closing_balance: string
    statement_file: File
  }
) => {
  const formData = new FormData()

  formData.set('statement_reference', payload.statement_reference)
  formData.set('period_start', payload.period_start)
  formData.set('period_end', payload.period_end)
  formData.set('opening_balance', payload.opening_balance)
  formData.set('closing_balance', payload.closing_balance)
  formData.set('statement_file', payload.statement_file)

  return apiRequest<BankStatement>(`/accounting/bank-accounts/${bankAccountId}/statements/import`, {
    method: 'POST',
    body: formData
  })
}

export const getBankStatement = (statementId: number) =>
  apiRequest<BankStatement>(`/accounting/bank-statements/${statementId}`)

export const matchBankStatementLine = (statementId: number, lineId: number, journalEntryLineId: number) =>
  apiRequest<BankStatementLine>(`/accounting/bank-statements/${statementId}/lines/${lineId}/match`, {
    method: 'POST',
    body: JSON.stringify({ journal_entry_line_id: journalEntryLineId })
  })

export const reconcileBankStatement = (statementId: number) =>
  apiRequest<BankStatement>(`/accounting/bank-statements/${statementId}/reconcile`, {
    method: 'POST',
    body: '{}'
  })

export const getBankLedgerJournalEntries = (
  ledgerAccountId: number,
  from: string,
  to: string
) => {
  const search = new URLSearchParams({
    ledger_account_id: String(ledgerAccountId),
    from,
    to,
    status: 'posted',
    per_page: '100'
  })

  return apiRequest<PaginatedData<JournalEntry>>(`/accounting/journals?${search.toString()}`)
}

export const getIncomeStatement = (from: string, to: string) => {
  const search = new URLSearchParams({ from, to })

  return apiRequest<IncomeStatement>(`/accounting/reports/income-statement?${search.toString()}`)
}

export const getBalanceSheet = (asOf: string) =>
  apiRequest<BalanceSheet>(`/accounting/reports/balance-sheet?as_of=${encodeURIComponent(asOf)}`)

export const getTrialBalance = (asOf: string) =>
  apiRequest<TrialBalance>(`/accounting/reports/trial-balance?as_of=${encodeURIComponent(asOf)}`)
