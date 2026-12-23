'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import {
  AlertCircle,
  BookOpenCheck,
  CalendarDays,
  Check,
  CircleDollarSign,
  ClipboardList,
  Download,
  LoaderCircle,
  Paperclip,
  Plus,
  RefreshCw,
  Scale,
  TriangleAlert
} from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle
} from '@/components/ui/dialog'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { ApiError, clearAccessToken, getAccessToken } from '@/lib/retail-api'
import AccountingBankPanel from './accounting-bank-panel'
import AccountingClosePanel from './accounting-close-panel'
import AccountingCompliancePanel from './accounting-compliance-panel'
import AccountingOperationsPanel from './accounting-operations-panel'
import {
  closeFiscalPeriod,
  createFiscalPeriod,
  createJournalEntry,
  createLedgerAccount,
  createPostingRule,
  downloadJournalAttachment,
  getBalanceSheet,
  getFiscalPeriods,
  getIncomeStatement,
  getJournalEntries,
  getJournalAttachments,
  getLedgerAccounts,
  getPostingEvents,
  getPostingRules,
  getTrialBalance,
  postJournalEntry,
  retryPostingEvent,
  uploadJournalAttachment,
  updatePostingRule,
  type AccountType,
  type BalanceSheet,
  type FiscalPeriod,
  type IncomeStatement,
  type JournalEntry,
  type JournalAttachment,
  type LedgerAccount,
  type PostingEvent,
  type PostingRule,
  type TrialBalance
} from '@/lib/accounting-api'

const accountTypes: { value: AccountType; label: string }[] = [
  { value: 'asset', label: 'Asset' },
  { value: 'liability', label: 'Liability' },
  { value: 'equity', label: 'Equity' },
  { value: 'income', label: 'Income' },
  { value: 'expense', label: 'Expense' }
]

const salesPostingAmounts = [
  ['payment_cash', 'Cash received'],
  ['payment_mobile_money', 'Mobile money received'],
  ['payment_card', 'Card received'],
  ['payment_online', 'Online payment received'],
  ['accounts_receivable', 'Accounts receivable'],
  ['sales_subtotal', 'Sales revenue'],
  ['sales_tax', 'Sales tax payable'],
  ['cost_of_goods_sold', 'Cost of goods sold'],
  ['inventory_asset', 'Inventory asset']
] as const

const payrollPostingAmounts = [
  ['payroll_gross', 'Gross payroll'],
  ['payroll_employee_deductions', 'Employee deductions'],
  ['payroll_employer_contributions_expense', 'Employer contribution expense'],
  ['payroll_employer_contribution_payable', 'Employer contribution payable'],
  ['payroll_net_paid', 'Net payroll paid']
] as const

const localDate = (date: Date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')

  return `${year}-${month}-${day}`
}

const blankPeriod = () => {
  const today = new Date()

  return {
    name: `FY ${today.getFullYear()}`,
    starts_on: localDate(new Date(today.getFullYear(), 0, 1)),
    ends_on: localDate(new Date(today.getFullYear(), 11, 31))
  }
}

const blankAccount = () => ({ code: '', name: '', type: 'asset' as AccountType, currency: '' })

const blankJournal = () => ({
  fiscal_period_id: '',
  entry_date: localDate(new Date()),
  description: '',
  debit_account_id: '',
  credit_account_id: '',
  amount: ''
})

const blankRule = () => ({
  event_key: 'sale_paid' as PostingRule['event_key'],
  amount_key: '',
  side: 'debit' as PostingRule['side'],
  ledger_account_id: ''
})

const formatAmount = (value: string | number) =>
  new Intl.NumberFormat('en-GH', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  }).format(Number(value))

const formatDate = (value: string) => {
  const date = new Date(`${value}T00:00:00`)

  return Number.isNaN(date.getTime())
    ? '—'
    : new Intl.DateTimeFormat('en-GH', { day: 'numeric', month: 'short', year: 'numeric' }).format(date)
}

const statusVariant = (status: string): 'default' | 'secondary' | 'outline' | 'destructive' => {
  if (status === 'posted' || status === 'open') return 'default'
  if (status === 'pending' || status === 'draft') return 'outline'
  if (status === 'closed') return 'secondary'

  return 'destructive'
}

const errorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const AccountingPage = () => {
  const router = useRouter()
  const today = localDate(new Date())
  const monthStart = localDate(new Date(new Date().getFullYear(), new Date().getMonth(), 1))

  const [accounts, setAccounts] = useState<LedgerAccount[]>([])
  const [periods, setPeriods] = useState<FiscalPeriod[]>([])
  const [journals, setJournals] = useState<JournalEntry[]>([])
  const [events, setEvents] = useState<PostingEvent[]>([])
  const [rules, setRules] = useState<PostingRule[]>([])
  const [incomeStatement, setIncomeStatement] = useState<IncomeStatement | null>(null)
  const [balanceSheet, setBalanceSheet] = useState<BalanceSheet | null>(null)
  const [trialBalance, setTrialBalance] = useState<TrialBalance | null>(null)
  const [from, setFrom] = useState(monthStart)
  const [to, setTo] = useState(today)
  const [asOf, setAsOf] = useState(today)
  const [loading, setLoading] = useState(true)
  const [coreError, setCoreError] = useState<string | null>(null)
  const [reportError, setReportError] = useState<string | null>(null)
  const [reloadKey, setReloadKey] = useState(0)
  const [saving, setSaving] = useState(false)
  const [actionId, setActionId] = useState<number | null>(null)

  const [accountDialogOpen, setAccountDialogOpen] = useState(false)
  const [accountDraft, setAccountDraft] = useState(blankAccount)
  const [accountError, setAccountError] = useState<string | null>(null)
  const [periodDialogOpen, setPeriodDialogOpen] = useState(false)
  const [periodDraft, setPeriodDraft] = useState(blankPeriod)
  const [periodError, setPeriodError] = useState<string | null>(null)
  const [journalDialogOpen, setJournalDialogOpen] = useState(false)
  const [journalDraft, setJournalDraft] = useState(blankJournal)
  const [journalError, setJournalError] = useState<string | null>(null)
  const [ruleDialogOpen, setRuleDialogOpen] = useState(false)
  const [ruleDraft, setRuleDraft] = useState(blankRule)
  const [ruleError, setRuleError] = useState<string | null>(null)
  const [attachmentDialogOpen, setAttachmentDialogOpen] = useState(false)
  const [attachmentJournal, setAttachmentJournal] = useState<JournalEntry | null>(null)
  const [journalAttachments, setJournalAttachments] = useState<JournalAttachment[]>([])
  const [attachmentFile, setAttachmentFile] = useState<File | null>(null)
  const [attachmentError, setAttachmentError] = useState<string | null>(null)
  const [attachmentLoading, setAttachmentLoading] = useState(false)

  const activeAccounts = useMemo(() => accounts.filter(account => account.is_active), [accounts])
  const openPeriods = useMemo(() => periods.filter(period => period.status === 'open'), [periods])

  const handleRequestError = useCallback(
    (error: unknown) => {
      if (error instanceof ApiError && error.status === 401) {
        clearAccessToken()
        router.replace('/pages/auth/login')

        return true
      }

      return false
    },
    [router]
  )

  const loadData = useCallback(async () => {
    if (!getAccessToken()) {
      router.replace('/pages/auth/login')

      return
    }

    const coreRequest = Promise.all([
      getLedgerAccounts(),
      getFiscalPeriods(),
      getJournalEntries(),
      getPostingEvents('pending'),
      getPostingRules('sale_paid'),
      getPostingRules('payroll_paid')
    ])

    const reportsRequest = Promise.all([getIncomeStatement(from, to), getBalanceSheet(asOf), getTrialBalance(asOf)])

    const [coreResult, reportsResult] = await Promise.allSettled([coreRequest, reportsRequest])

    if (coreResult.status === 'fulfilled') {
      const [accountResponse, periodResponse, journalResponse, eventResponse, saleRules, payrollRules] =
        coreResult.value

      setAccounts(accountResponse.data)
      setPeriods(periodResponse.data)
      setJournals(journalResponse.data)
      setEvents(eventResponse.data)
      setRules([...saleRules, ...payrollRules])
    } else {
      if (!handleRequestError(coreResult.reason)) setCoreError(errorMessage(coreResult.reason))
    }

    if (reportsResult.status === 'fulfilled') {
      const [income, balance, trial] = reportsResult.value

      setIncomeStatement(income)
      setBalanceSheet(balance)
      setTrialBalance(trial)
    } else {
      if (!handleRequestError(reportsResult.reason)) setReportError(errorMessage(reportsResult.reason))
    }

    setLoading(false)
  }, [asOf, from, handleRequestError, router, to])

  useEffect(() => {
    void Promise.resolve().then(loadData)
  }, [loadData, reloadKey])

  const refresh = () => {
    setLoading(true)
    setCoreError(null)
    setReportError(null)
    setReloadKey(current => current + 1)
  }

  const saveAccount = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setAccountError(null)
    setSaving(true)

    try {
      await createLedgerAccount({
        code: accountDraft.code.trim().toUpperCase(),
        name: accountDraft.name.trim(),
        type: accountDraft.type,
        ...(accountDraft.currency.trim() ? { currency: accountDraft.currency.trim().toUpperCase() } : {})
      })
      toast.success('Ledger account created.')
      setAccountDialogOpen(false)
      setAccountDraft(blankAccount())
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) setAccountError(errorMessage(error))
    } finally {
      setSaving(false)
    }
  }

  const savePeriod = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setPeriodError(null)
    setSaving(true)

    try {
      await createFiscalPeriod({
        name: periodDraft.name.trim(),
        starts_on: periodDraft.starts_on,
        ends_on: periodDraft.ends_on
      })
      toast.success('Fiscal period created.')
      setPeriodDialogOpen(false)
      setPeriodDraft(blankPeriod())
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) setPeriodError(errorMessage(error))
    } finally {
      setSaving(false)
    }
  }

  const saveJournal = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setJournalError(null)
    const amount = Number(journalDraft.amount)
    const debitAccountId = Number(journalDraft.debit_account_id)
    const creditAccountId = Number(journalDraft.credit_account_id)

    if (!journalDraft.fiscal_period_id || !debitAccountId || !creditAccountId || amount <= 0) {
      setJournalError('Choose an open period, two ledger accounts, and an amount greater than zero.')

      return
    }

    if (debitAccountId === creditAccountId) {
      setJournalError('Choose different accounts for the debit and credit lines.')

      return
    }

    const period = openPeriods.find(item => item.id === Number(journalDraft.fiscal_period_id))

    if (!period || journalDraft.entry_date < period.starts_on || journalDraft.entry_date > period.ends_on) {
      setJournalError('The entry date must fall inside the selected open fiscal period.')

      return
    }

    setSaving(true)

    try {
      await createJournalEntry(
        {
          fiscal_period_id: Number(journalDraft.fiscal_period_id),
          entry_date: journalDraft.entry_date,
          description: journalDraft.description.trim(),
          lines: [
            { ledger_account_id: debitAccountId, debit: amount.toFixed(2), credit: '0.00' },
            { ledger_account_id: creditAccountId, debit: '0.00', credit: amount.toFixed(2) }
          ]
        },
        crypto.randomUUID()
      )
      toast.success('Balanced draft journal created.')
      setJournalDialogOpen(false)
      setJournalDraft(blankJournal())
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) setJournalError(errorMessage(error))
    } finally {
      setSaving(false)
    }
  }

  const saveRule = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setRuleError(null)

    if (!ruleDraft.amount_key || !ruleDraft.ledger_account_id) {
      setRuleError('Choose an event amount and ledger account.')

      return
    }

    setSaving(true)

    try {
      await createPostingRule({
        event_key: ruleDraft.event_key,
        amount_key: ruleDraft.amount_key,
        side: ruleDraft.side,
        ledger_account_id: Number(ruleDraft.ledger_account_id)
      })
      toast.success('Posting rule created.')
      setRuleDialogOpen(false)
      setRuleDraft(blankRule())
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) setRuleError(errorMessage(error))
    } finally {
      setSaving(false)
    }
  }

  const changeRuleStatus = async (rule: PostingRule, isActive: boolean) => {
    setActionId(rule.id)

    try {
      await updatePostingRule(rule.id, { is_active: isActive })
      toast.success(`Posting rule ${isActive ? 'enabled' : 'disabled'}.`)
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) toast.error(errorMessage(error))
    } finally {
      setActionId(null)
    }
  }

  const postJournal = async (journal: JournalEntry) => {
    if (!window.confirm(`Post ${journal.entry_number}? Posted journals cannot be edited.`)) return

    setActionId(journal.id)

    try {
      await postJournalEntry(journal.id)
      toast.success(`${journal.entry_number} posted.`)
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) toast.error(errorMessage(error))
    } finally {
      setActionId(null)
    }
  }

  const closePeriod = async (period: FiscalPeriod) => {
    if (!window.confirm(`Close ${period.name}? This prevents new journals in the period.`)) return

    setActionId(period.id)

    try {
      await closeFiscalPeriod(period.id)
      toast.success(`${period.name} closed.`)
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) toast.error(errorMessage(error))
    } finally {
      setActionId(null)
    }
  }

  const retryEvent = async (postingEvent: PostingEvent) => {
    setActionId(postingEvent.id)

    try {
      const result = await retryPostingEvent(postingEvent.id)

      toast.success(result.status === 'posted' ? 'Accounting event posted.' : 'Event retry completed.')
      refresh()
    } catch (error) {
      if (!handleRequestError(error)) toast.error(errorMessage(error))
    } finally {
      setActionId(null)
    }
  }

  const openAttachments = async (journal: JournalEntry) => {
    setAttachmentJournal(journal)
    setJournalAttachments([])
    setAttachmentError(null)
    setAttachmentDialogOpen(true)
    setAttachmentLoading(true)

    try {
      const response = await getJournalAttachments(journal.id)

      setJournalAttachments(response.data)
    } catch (error) {
      if (!handleRequestError(error)) setAttachmentError(errorMessage(error))
    } finally {
      setAttachmentLoading(false)
    }
  }

  const uploadAttachment = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!attachmentJournal || !attachmentFile) return

    setAttachmentError(null)
    setSaving(true)

    try {
      const attachment = await uploadJournalAttachment(attachmentJournal.id, attachmentFile)

      setJournalAttachments(current => [attachment, ...current])
      setAttachmentFile(null)
      toast.success('Journal attachment uploaded securely.')
    } catch (error) {
      if (!handleRequestError(error)) setAttachmentError(errorMessage(error))
    } finally {
      setSaving(false)
    }
  }

  const downloadAttachment = async (attachment: JournalAttachment) => {
    if (!attachmentJournal) return

    try {
      const blob = await downloadJournalAttachment(attachmentJournal.id, attachment.id)
      const url = URL.createObjectURL(blob)
      const link = document.createElement('a')

      link.href = url
      link.download = attachment.original_name
      document.body.appendChild(link)
      link.click()
      link.remove()
      window.setTimeout(() => URL.revokeObjectURL(url), 1000)
    } catch (error) {
      if (!handleRequestError(error)) toast.error(errorMessage(error))
    }
  }

  const openJournalDialog = () => {
    const period =
      openPeriods.find(item => journalDraft.entry_date >= item.starts_on && journalDraft.entry_date <= item.ends_on) ??
      openPeriods[0]

    setJournalDraft(current => ({ ...current, fiscal_period_id: period ? String(period.id) : '' }))
    setJournalError(null)
    setJournalDialogOpen(true)
  }

  return (
    <div className='flex flex-col gap-6'>
      <header className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <p className='text-primary text-sm font-medium'>FINANCE / ACCOUNTING</p>
          <h1 className='font-heading mt-2 text-3xl font-semibold tracking-tight'>Accounting workspace</h1>
          <p className='text-muted-foreground mt-1 text-sm'>
            Monitor financial statements, journal entries, and automatic posting exceptions.
          </p>
        </div>
        <Button variant='outline' onClick={refresh} disabled={loading}>
          {loading ? (
            <LoaderCircle className='animate-spin' data-icon='inline-start' />
          ) : (
            <RefreshCw data-icon='inline-start' />
          )}
          Refresh
        </Button>
      </header>

      {coreError && (
        <Alert variant='destructive'>
          <AlertCircle />
          <AlertTitle>Accounting records could not be loaded</AlertTitle>
          <AlertDescription>{coreError}</AlertDescription>
        </Alert>
      )}

      <Tabs defaultValue='overview'>
        <div className='overflow-x-auto'>
          <TabsList className='h-9 w-max' data-tour='accounting-tabs'>
            <TabsTrigger value='overview' data-tour='accounting-overview-tab'>Financial statements</TabsTrigger>
            <TabsTrigger value='journals' data-tour='accounting-journals-tab'>Journal entries</TabsTrigger>
            <TabsTrigger value='setup' data-tour='accounting-setup-tab'>Accounts & periods</TabsTrigger>
            <TabsTrigger value='posting'>Posting rules & exceptions</TabsTrigger>
            <TabsTrigger value='reconciliation'>Revaluation & tax</TabsTrigger>
            <TabsTrigger value='operations'>Payables & assets</TabsTrigger>
            <TabsTrigger value='close'>Recurring & year-end</TabsTrigger>
            <TabsTrigger value='bank'>Bank reconciliation</TabsTrigger>
          </TabsList>
        </div>

        <TabsContent value='overview' className='flex flex-col gap-4 pt-4'>
          {reportError && (
            <Alert variant='destructive'>
              <AlertCircle />
              <AlertTitle>Financial reports are unavailable</AlertTitle>
              <AlertDescription>{reportError}</AlertDescription>
            </Alert>
          )}
          <Card data-tour='accounting-statements'>
            <CardHeader>
              <CardTitle>Report dates</CardTitle>
              <CardDescription>Amounts are presented in the configured base currency.</CardDescription>
            </CardHeader>
            <CardContent>
              <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(180px,240px)_minmax(180px,240px)_minmax(180px,240px)_auto] lg:items-end'>
                <Field>
                  <FieldLabel htmlFor='accounting-from'>Income statement from</FieldLabel>
                  <Input
                    id='accounting-from'
                    type='date'
                    value={from}
                    max={to}
                    onChange={event => setFrom(event.target.value)}
                  />
                </Field>
                <Field>
                  <FieldLabel htmlFor='accounting-to'>Income statement to</FieldLabel>
                  <Input
                    id='accounting-to'
                    type='date'
                    value={to}
                    min={from}
                    onChange={event => setTo(event.target.value)}
                  />
                </Field>
                <Field>
                  <FieldLabel htmlFor='accounting-as-of'>Balance sheet as of</FieldLabel>
                  <Input
                    id='accounting-as-of'
                    type='date'
                    value={asOf}
                    onChange={event => setAsOf(event.target.value)}
                  />
                </Field>
                <Button onClick={refresh} disabled={loading}>
                  <CalendarDays data-icon='inline-start' />
                  Apply dates
                </Button>
              </FieldGroup>
            </CardContent>
          </Card>

          <section aria-label='Financial summary' className='grid gap-4 sm:grid-cols-2 xl:grid-cols-4'>
            {[
              { label: 'Income', value: incomeStatement?.income, icon: CircleDollarSign },
              { label: 'Expenses', value: incomeStatement?.expenses, icon: ClipboardList },
              { label: 'Net income', value: incomeStatement?.net_income, icon: BookOpenCheck },
              { label: 'Assets', value: balanceSheet?.assets, icon: Scale }
            ].map(metric => {
              const Icon = metric.icon

              return (
                <Card key={metric.label}>
                  <CardHeader className='gap-2'>
                    <CardDescription className='flex items-center justify-between'>
                      {metric.label}
                      <Icon className='text-muted-foreground' />
                    </CardDescription>
                    {loading && metric.value === undefined ? (
                      <Skeleton className='h-8 w-32' />
                    ) : (
                      <CardTitle className='font-mono text-2xl tabular-nums'>
                        {metric.value === undefined ? '—' : formatAmount(metric.value)}
                      </CardTitle>
                    )}
                  </CardHeader>
                  <CardContent className='text-muted-foreground text-xs'>
                    {metric.label === 'Assets'
                      ? `As of ${formatDate(asOf)}`
                      : `${formatDate(from)} – ${formatDate(to)}`}
                  </CardContent>
                </Card>
              )
            })}
          </section>

          <div className='grid gap-4 xl:grid-cols-2'>
            <Card>
              <CardHeader>
                <CardTitle>Income statement</CardTitle>
                <CardDescription>Posted income and expense accounts for the selected period.</CardDescription>
              </CardHeader>
              <CardContent>
                <div className='overflow-x-auto'>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Account</TableHead>
                        <TableHead>Type</TableHead>
                        <TableHead className='text-right'>Amount</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {incomeStatement?.accounts.length ? (
                        incomeStatement.accounts.map(account => (
                          <TableRow key={account.ledger_account_id}>
                            <TableCell>
                              <span className='font-mono text-xs'>{account.code}</span>
                              <span className='ml-2 font-medium'>{account.name}</span>
                            </TableCell>
                            <TableCell className='capitalize'>{account.type}</TableCell>
                            <TableCell className='text-right font-mono tabular-nums'>
                              {formatAmount(account.amount)}
                            </TableCell>
                          </TableRow>
                        ))
                      ) : (
                        <TableRow>
                          <TableCell colSpan={3} className='text-muted-foreground h-24 text-center'>
                            {loading ? 'Loading statement…' : 'No posted income or expense entries in this period.'}
                          </TableCell>
                        </TableRow>
                      )}
                    </TableBody>
                  </Table>
                </div>
              </CardContent>
            </Card>

            <Card>
              <CardHeader>
                <CardTitle>Trial balance</CardTitle>
                <CardDescription>As of {formatDate(asOf)} · debits must equal credits.</CardDescription>
              </CardHeader>
              <CardContent>
                <div className='mb-3 flex flex-wrap gap-2'>
                  <Badge variant='secondary'>
                    Debits {trialBalance ? formatAmount(trialBalance.total_debit) : '—'}
                  </Badge>
                  <Badge variant='secondary'>
                    Credits {trialBalance ? formatAmount(trialBalance.total_credit) : '—'}
                  </Badge>
                  {trialBalance && Number(trialBalance.total_debit) !== Number(trialBalance.total_credit) && (
                    <Badge variant='destructive'>Out of balance</Badge>
                  )}
                </div>
                <div className='max-h-[360px] overflow-auto'>
                  <Table>
                    <TableHeader>
                      <TableRow>
                        <TableHead>Account</TableHead>
                        <TableHead className='text-right'>Debit</TableHead>
                        <TableHead className='text-right'>Credit</TableHead>
                      </TableRow>
                    </TableHeader>
                    <TableBody>
                      {trialBalance?.accounts
                        .filter(account => Number(account.debit) || Number(account.credit))
                        .map(account => (
                          <TableRow key={account.ledger_account_id}>
                            <TableCell>
                              <span className='font-mono text-xs'>{account.code}</span>
                              <span className='ml-2'>{account.name}</span>
                            </TableCell>
                            <TableCell className='text-right font-mono tabular-nums'>
                              {formatAmount(account.debit)}
                            </TableCell>
                            <TableCell className='text-right font-mono tabular-nums'>
                              {formatAmount(account.credit)}
                            </TableCell>
                          </TableRow>
                        ))}
                      {!trialBalance?.accounts.some(account => Number(account.debit) || Number(account.credit)) && (
                        <TableRow>
                          <TableCell colSpan={3} className='text-muted-foreground h-24 text-center'>
                            {loading ? 'Loading trial balance…' : 'No posted ledger balances yet.'}
                          </TableCell>
                        </TableRow>
                      )}
                    </TableBody>
                  </Table>
                </div>
              </CardContent>
            </Card>
          </div>

          <Card>
            <CardHeader>
              <CardTitle>Balance sheet</CardTitle>
              <CardDescription>
                Assets, liabilities, equity, and current earnings as of {formatDate(asOf)}.
              </CardDescription>
            </CardHeader>
            <CardContent className='grid gap-3 sm:grid-cols-2 xl:grid-cols-4'>
              {[
                ['Assets', balanceSheet?.assets],
                ['Liabilities', balanceSheet?.liabilities],
                ['Equity', balanceSheet?.equity],
                ['Liabilities & equity', balanceSheet?.liabilities_and_equity]
              ].map(([label, amount]) => (
                <div key={label} className='rounded-lg border p-4'>
                  <p className='text-muted-foreground text-sm'>{label}</p>
                  <p className='mt-2 font-mono text-xl font-semibold tabular-nums'>
                    {amount === undefined ? '—' : formatAmount(amount)}
                  </p>
                </div>
              ))}
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value='journals' className='flex flex-col gap-4 pt-4' data-tour='accounting-journals'>
          <Card>
            <CardHeader className='flex flex-row items-start justify-between gap-3'>
              <div>
                <CardTitle>Journal entries</CardTitle>
                <CardDescription>Draft, review, and post balanced manual entries.</CardDescription>
              </div>
              <Button onClick={openJournalDialog} disabled={openPeriods.length === 0 || activeAccounts.length < 2}>
                <Plus data-icon='inline-start' />
                New journal
              </Button>
            </CardHeader>
            <CardContent>
              {openPeriods.length === 0 && (
                <Alert className='mb-4'>
                  <TriangleAlert />
                  <AlertTitle>No open fiscal period</AlertTitle>
                  <AlertDescription>
                    Create an open period under Accounts & periods before entering a journal.
                  </AlertDescription>
                </Alert>
              )}
              <div className='overflow-x-auto'>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Entry</TableHead>
                      <TableHead>Date</TableHead>
                      <TableHead>Period</TableHead>
                      <TableHead>Description</TableHead>
                      <TableHead>Status</TableHead>
                      <TableHead className='text-right'>Debit total</TableHead>
                      <TableHead className='text-right'>Action</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {journals.length ? (
                      journals.map(journal => {
                        const debitTotal = journal.lines.reduce((total, line) => total + Number(line.debit), 0)

                        return (
                          <TableRow key={journal.id}>
                            <TableCell className='font-mono text-xs'>{journal.entry_number}</TableCell>
                            <TableCell>{formatDate(journal.entry_date)}</TableCell>
                            <TableCell>{journal.fiscal_period?.name ?? '—'}</TableCell>
                            <TableCell className='max-w-64 truncate'>{journal.description}</TableCell>
                            <TableCell>
                              <Badge variant={statusVariant(journal.status)}>{journal.status}</Badge>
                            </TableCell>
                            <TableCell className='text-right font-mono tabular-nums'>
                              {formatAmount(debitTotal)}
                            </TableCell>
                            <TableCell className='text-right'>
                              <div className='flex justify-end gap-2'>
                                <Button size='sm' variant='ghost' onClick={() => void openAttachments(journal)}>
                                  <Paperclip data-icon='inline-start' />
                                  Files
                                </Button>
                                {journal.status === 'draft' && (
                                  <Button
                                    size='sm'
                                    variant='outline'
                                    onClick={() => void postJournal(journal)}
                                    disabled={actionId === journal.id}
                                  >
                                    {actionId === journal.id ? (
                                      <LoaderCircle className='animate-spin' data-icon='inline-start' />
                                    ) : (
                                      <Check data-icon='inline-start' />
                                    )}
                                    Post
                                  </Button>
                                )}
                              </div>
                            </TableCell>
                          </TableRow>
                        )
                      })
                    ) : (
                      <TableRow>
                        <TableCell colSpan={7} className='text-muted-foreground h-24 text-center'>
                          {loading ? 'Loading journal entries…' : 'No journal entries found.'}
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value='setup' className='grid gap-4 pt-4 xl:grid-cols-2' data-tour='accounting-setup'>
          <Card>
            <CardHeader className='flex flex-row items-start justify-between gap-3'>
              <div>
                <CardTitle>Chart of accounts</CardTitle>
                <CardDescription>Configure the accounts used by journals and posting rules.</CardDescription>
              </div>
              <Button
                size='sm'
                onClick={() => {
                  setAccountDraft(blankAccount())
                  setAccountError(null)
                  setAccountDialogOpen(true)
                }}
              >
                <Plus data-icon='inline-start' />
                Add account
              </Button>
            </CardHeader>
            <CardContent>
              <div className='max-h-[520px] overflow-auto'>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Code / account</TableHead>
                      <TableHead>Type</TableHead>
                      <TableHead>Currency</TableHead>
                      <TableHead>Status</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {accounts.length ? (
                      accounts.map(account => (
                        <TableRow key={account.id}>
                          <TableCell>
                            <span className='font-mono text-xs'>{account.code}</span>
                            <span className='ml-2 font-medium'>{account.name}</span>
                          </TableCell>
                          <TableCell className='capitalize'>{account.type}</TableCell>
                          <TableCell>{account.currency}</TableCell>
                          <TableCell>
                            <Badge variant={account.is_active ? 'secondary' : 'outline'}>
                              {account.is_active ? 'Active' : 'Inactive'}
                            </Badge>
                          </TableCell>
                        </TableRow>
                      ))
                    ) : (
                      <TableRow>
                        <TableCell colSpan={4} className='text-muted-foreground h-24 text-center'>
                          {loading ? 'Loading accounts…' : 'No ledger accounts configured.'}
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader className='flex flex-row items-start justify-between gap-3'>
              <div>
                <CardTitle>Fiscal periods</CardTitle>
                <CardDescription>
                  Periods cannot overlap; close only after all draft journals are posted.
                </CardDescription>
              </div>
              <Button
                size='sm'
                onClick={() => {
                  setPeriodDraft(blankPeriod())
                  setPeriodError(null)
                  setPeriodDialogOpen(true)
                }}
              >
                <Plus data-icon='inline-start' />
                Add period
              </Button>
            </CardHeader>
            <CardContent>
              <div className='overflow-x-auto'>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Period</TableHead>
                      <TableHead>Dates</TableHead>
                      <TableHead>Status</TableHead>
                      <TableHead className='text-right'>Action</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {periods.length ? (
                      periods.map(period => (
                        <TableRow key={period.id}>
                          <TableCell className='font-medium'>{period.name}</TableCell>
                          <TableCell>
                            {formatDate(period.starts_on)} – {formatDate(period.ends_on)}
                          </TableCell>
                          <TableCell>
                            <Badge variant={statusVariant(period.status)}>{period.status}</Badge>
                          </TableCell>
                          <TableCell className='text-right'>
                            {period.status === 'open' && (
                              <Button
                                size='sm'
                                variant='outline'
                                onClick={() => void closePeriod(period)}
                                disabled={actionId === period.id}
                              >
                                Close
                              </Button>
                            )}
                          </TableCell>
                        </TableRow>
                      ))
                    ) : (
                      <TableRow>
                        <TableCell colSpan={4} className='text-muted-foreground h-24 text-center'>
                          {loading ? 'Loading fiscal periods…' : 'No fiscal periods configured.'}
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value='posting' className='flex flex-col gap-4 pt-4'>
          <Card>
            <CardHeader className='flex flex-row items-start justify-between gap-3'>
              <div>
                <CardTitle>Automatic posting rules</CardTitle>
                <CardDescription>Map sale or payroll event amounts to active ledger accounts.</CardDescription>
              </div>
              <Button
                onClick={() => {
                  setRuleDraft(blankRule())
                  setRuleError(null)
                  setRuleDialogOpen(true)
                }}
              >
                <Plus data-icon='inline-start' />
                Add rule
              </Button>
            </CardHeader>
            <CardContent>
              <div className='overflow-x-auto'>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Event</TableHead>
                      <TableHead>Amount</TableHead>
                      <TableHead>Side</TableHead>
                      <TableHead>Account</TableHead>
                      <TableHead>Status</TableHead>
                      <TableHead className='text-right'>Manage</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {rules.length ? (
                      rules.map(rule => (
                        <TableRow key={rule.id}>
                          <TableCell>{rule.event_key === 'sale_paid' ? 'Sale paid' : 'Payroll paid'}</TableCell>
                          <TableCell>{rule.amount_key.replaceAll('_', ' ')}</TableCell>
                          <TableCell className='capitalize'>{rule.side}</TableCell>
                          <TableCell>{rule.account ? `${rule.account.code} · ${rule.account.name}` : '—'}</TableCell>
                          <TableCell>
                            <Badge variant={rule.is_active ? 'secondary' : 'outline'}>
                              {rule.is_active ? 'Active' : 'Inactive'}
                            </Badge>
                          </TableCell>
                          <TableCell className='text-right'>
                            <Switch
                              checked={rule.is_active}
                              onCheckedChange={checked => void changeRuleStatus(rule, checked)}
                              disabled={actionId === rule.id}
                              aria-label={`${rule.is_active ? 'Disable' : 'Enable'} ${rule.amount_key} rule`}
                            />
                          </TableCell>
                        </TableRow>
                      ))
                    ) : (
                      <TableRow>
                        <TableCell colSpan={6} className='text-muted-foreground h-24 text-center'>
                          {loading ? 'Loading posting rules…' : 'No automatic posting rules configured.'}
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </div>
            </CardContent>
          </Card>

          <Card>
            <CardHeader>
              <CardTitle className='flex items-center gap-2'>
                <TriangleAlert className='text-primary' />
                Pending posting exceptions
              </CardTitle>
              <CardDescription>Resolve missing or invalid rule configuration, then retry the event.</CardDescription>
            </CardHeader>
            <CardContent>
              <div className='overflow-x-auto'>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Event</TableHead>
                      <TableHead>Source</TableHead>
                      <TableHead>Occurred</TableHead>
                      <TableHead>Attempts</TableHead>
                      <TableHead>Last error</TableHead>
                      <TableHead className='text-right'>Action</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {events.length ? (
                      events.map(postingEvent => (
                        <TableRow key={postingEvent.id}>
                          <TableCell className='font-medium'>{postingEvent.event_key.replaceAll('_', ' ')}</TableCell>
                          <TableCell className='font-mono text-xs'>
                            {postingEvent.source_type.split('\\').pop()} #{postingEvent.source_id}
                          </TableCell>
                          <TableCell>{formatDate(postingEvent.occurred_on)}</TableCell>
                          <TableCell className='tabular-nums'>{postingEvent.attempts}</TableCell>
                          <TableCell className='text-muted-foreground max-w-72 text-sm'>
                            {postingEvent.last_error ?? 'No error details'}
                          </TableCell>
                          <TableCell className='text-right'>
                            <Button
                              size='sm'
                              variant='outline'
                              onClick={() => void retryEvent(postingEvent)}
                              disabled={actionId === postingEvent.id}
                            >
                              {actionId === postingEvent.id ? (
                                <LoaderCircle className='animate-spin' data-icon='inline-start' />
                              ) : (
                                <RefreshCw data-icon='inline-start' />
                              )}
                              Retry
                            </Button>
                          </TableCell>
                        </TableRow>
                      ))
                    ) : (
                      <TableRow>
                        <TableCell colSpan={6} className='text-muted-foreground h-24 text-center'>
                          {loading ? 'Loading posting events…' : 'No pending posting exceptions.'}
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </div>
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value='reconciliation' className='flex flex-col gap-4 pt-4'>
          <AccountingCompliancePanel
            accounts={activeAccounts}
            periods={periods}
            onAuthError={handleRequestError}
            onRefresh={refresh}
          />
        </TabsContent>

        <TabsContent value='operations' className='flex flex-col gap-4 pt-4'>
          <AccountingOperationsPanel accounts={activeAccounts} onAuthError={handleRequestError} onRefresh={refresh} />
        </TabsContent>

        <TabsContent value='close' className='flex flex-col gap-4 pt-4'>
          <AccountingClosePanel
            accounts={activeAccounts}
            periods={periods}
            onAuthError={handleRequestError}
            onRefresh={refresh}
          />
        </TabsContent>

        <TabsContent value='bank' className='flex flex-col gap-4 pt-4'>
          <AccountingBankPanel accounts={activeAccounts} onAuthError={handleRequestError} onRefresh={refresh} />
        </TabsContent>
      </Tabs>

      <Dialog open={accountDialogOpen} onOpenChange={setAccountDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add ledger account</DialogTitle>
            <DialogDescription>Define a distinct code and account type for posting.</DialogDescription>
          </DialogHeader>
          <form onSubmit={saveAccount} className='flex flex-col gap-4'>
            <FieldGroup>
              <Field>
                <FieldLabel htmlFor='account-code'>Account code</FieldLabel>
                <Input
                  id='account-code'
                  value={accountDraft.code}
                  onChange={event => setAccountDraft(current => ({ ...current, code: event.target.value }))}
                  maxLength={64}
                  required
                />
              </Field>
              <Field>
                <FieldLabel htmlFor='account-name'>Account name</FieldLabel>
                <Input
                  id='account-name'
                  value={accountDraft.name}
                  onChange={event => setAccountDraft(current => ({ ...current, name: event.target.value }))}
                  maxLength={255}
                  required
                />
              </Field>
              <Field>
                <FieldLabel>Account type</FieldLabel>
                <Select
                  value={accountDraft.type}
                  onValueChange={value => {
                    if (value) setAccountDraft(current => ({ ...current, type: value as AccountType }))
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {accountTypes.map(type => (
                        <SelectItem key={type.value} value={type.value}>
                          {type.label}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel htmlFor='account-currency'>Currency (optional)</FieldLabel>
                <Input
                  id='account-currency'
                  value={accountDraft.currency}
                  onChange={event => setAccountDraft(current => ({ ...current, currency: event.target.value }))}
                  maxLength={3}
                  placeholder='Base currency'
                />
              </Field>
            </FieldGroup>
            {accountError && (
              <p role='alert' className='text-destructive text-sm'>
                {accountError}
              </p>
            )}
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setAccountDialogOpen(false)}>
                Cancel
              </Button>
              <Button type='submit' disabled={saving}>
                {saving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                Create account
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={periodDialogOpen} onOpenChange={setPeriodDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Create fiscal period</DialogTitle>
            <DialogDescription>Fiscal periods cannot overlap and start open.</DialogDescription>
          </DialogHeader>
          <form onSubmit={savePeriod} className='flex flex-col gap-4'>
            <FieldGroup>
              <Field>
                <FieldLabel htmlFor='period-name'>Period name</FieldLabel>
                <Input
                  id='period-name'
                  value={periodDraft.name}
                  onChange={event => setPeriodDraft(current => ({ ...current, name: event.target.value }))}
                  maxLength={255}
                  required
                />
              </Field>
              <div className='grid gap-4 sm:grid-cols-2'>
                <Field>
                  <FieldLabel htmlFor='period-start'>Starts on</FieldLabel>
                  <Input
                    id='period-start'
                    type='date'
                    value={periodDraft.starts_on}
                    onChange={event => setPeriodDraft(current => ({ ...current, starts_on: event.target.value }))}
                    required
                  />
                </Field>
                <Field>
                  <FieldLabel htmlFor='period-end'>Ends on</FieldLabel>
                  <Input
                    id='period-end'
                    type='date'
                    value={periodDraft.ends_on}
                    min={periodDraft.starts_on}
                    onChange={event => setPeriodDraft(current => ({ ...current, ends_on: event.target.value }))}
                    required
                  />
                </Field>
              </div>
            </FieldGroup>
            {periodError && (
              <p role='alert' className='text-destructive text-sm'>
                {periodError}
              </p>
            )}
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setPeriodDialogOpen(false)}>
                Cancel
              </Button>
              <Button type='submit' disabled={saving}>
                {saving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                Create period
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={journalDialogOpen} onOpenChange={setJournalDialogOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>New balanced journal</DialogTitle>
            <DialogDescription>
              Create a draft with one debit and one equal credit. Posting locks the entry.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={saveJournal} className='flex flex-col gap-4'>
            <FieldGroup className='grid gap-4 sm:grid-cols-2'>
              <Field>
                <FieldLabel>Open fiscal period</FieldLabel>
                <Select
                  value={journalDraft.fiscal_period_id}
                  onValueChange={value => {
                    if (value) setJournalDraft(current => ({ ...current, fiscal_period_id: value }))
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Choose a period' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {openPeriods.map(period => (
                        <SelectItem key={period.id} value={String(period.id)}>
                          {period.name}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel htmlFor='journal-date'>Entry date</FieldLabel>
                <Input
                  id='journal-date'
                  type='date'
                  value={journalDraft.entry_date}
                  onChange={event => setJournalDraft(current => ({ ...current, entry_date: event.target.value }))}
                  required
                />
              </Field>
            </FieldGroup>
            <Field>
              <FieldLabel htmlFor='journal-description'>Description</FieldLabel>
              <Input
                id='journal-description'
                value={journalDraft.description}
                onChange={event => setJournalDraft(current => ({ ...current, description: event.target.value }))}
                maxLength={2000}
                required
              />
            </Field>
            <FieldGroup className='grid gap-4 sm:grid-cols-2'>
              <Field>
                <FieldLabel>Debit account</FieldLabel>
                <Select
                  value={journalDraft.debit_account_id}
                  onValueChange={value => {
                    if (value) setJournalDraft(current => ({ ...current, debit_account_id: value }))
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Choose account' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {activeAccounts.map(account => (
                        <SelectItem key={account.id} value={String(account.id)}>
                          {account.code} · {account.name}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel>Credit account</FieldLabel>
                <Select
                  value={journalDraft.credit_account_id}
                  onValueChange={value => {
                    if (value) setJournalDraft(current => ({ ...current, credit_account_id: value }))
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Choose account' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {activeAccounts.map(account => (
                        <SelectItem key={account.id} value={String(account.id)}>
                          {account.code} · {account.name}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
            </FieldGroup>
            <Field>
              <FieldLabel htmlFor='journal-amount'>Amount</FieldLabel>
              <Input
                id='journal-amount'
                type='number'
                min='0.01'
                step='0.01'
                value={journalDraft.amount}
                onChange={event => setJournalDraft(current => ({ ...current, amount: event.target.value }))}
                required
              />
            </Field>
            {journalError && (
              <p role='alert' className='text-destructive text-sm'>
                {journalError}
              </p>
            )}
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setJournalDialogOpen(false)}>
                Cancel
              </Button>
              <Button type='submit' disabled={saving || openPeriods.length === 0 || activeAccounts.length < 2}>
                {saving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                Save draft
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={ruleDialogOpen} onOpenChange={setRuleDialogOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Add posting rule</DialogTitle>
            <DialogDescription>
              Rules use the base currency and should be configured to balance each event.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={saveRule} className='flex flex-col gap-4'>
            <FieldGroup>
              <Field>
                <FieldLabel>Event</FieldLabel>
                <Select
                  value={ruleDraft.event_key}
                  onValueChange={value => {
                    if (value === 'sale_paid' || value === 'payroll_paid') {
                      setRuleDraft(current => ({ ...current, event_key: value, amount_key: '' }))
                    }
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      <SelectItem value='sale_paid'>Sale paid</SelectItem>
                      <SelectItem value='payroll_paid'>Payroll paid</SelectItem>
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel>Event amount</FieldLabel>
                <Select
                  value={ruleDraft.amount_key}
                  onValueChange={value => {
                    if (value) setRuleDraft(current => ({ ...current, amount_key: value }))
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Choose amount' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {(ruleDraft.event_key === 'sale_paid' ? salesPostingAmounts : payrollPostingAmounts).map(
                        ([key, label]) => (
                          <SelectItem key={key} value={key}>
                            {label}
                          </SelectItem>
                        )
                      )}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel>Posting side</FieldLabel>
                <Select
                  value={ruleDraft.side}
                  onValueChange={value => {
                    if (value === 'debit' || value === 'credit') setRuleDraft(current => ({ ...current, side: value }))
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      <SelectItem value='debit'>Debit</SelectItem>
                      <SelectItem value='credit'>Credit</SelectItem>
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel>Ledger account</FieldLabel>
                <Select
                  value={ruleDraft.ledger_account_id}
                  onValueChange={value => {
                    if (value) setRuleDraft(current => ({ ...current, ledger_account_id: value }))
                  }}
                >
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Choose account' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {activeAccounts.map(account => (
                        <SelectItem key={account.id} value={String(account.id)}>
                          {account.code} · {account.name}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
            </FieldGroup>
            {ruleError && (
              <p role='alert' className='text-destructive text-sm'>
                {ruleError}
              </p>
            )}
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setRuleDialogOpen(false)}>
                Cancel
              </Button>
              <Button type='submit' disabled={saving || activeAccounts.length === 0}>
                {saving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                Create rule
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog
        open={attachmentDialogOpen}
        onOpenChange={open => {
          setAttachmentDialogOpen(open)

          if (!open) {
            setAttachmentJournal(null)
            setAttachmentFile(null)
            setAttachmentError(null)
          }
        }}
      >
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-xl'>
          <DialogHeader>
            <DialogTitle>Journal supporting documents</DialogTitle>
            <DialogDescription>
              Attachments for {attachmentJournal?.entry_number ?? 'journal entry'}. PDF and image files up to 10 MB are accepted.
            </DialogDescription>
          </DialogHeader>
          {attachmentError && (
            <Alert variant='destructive'>
              <AlertTitle>Attachments could not be loaded</AlertTitle>
              <AlertDescription>{attachmentError}</AlertDescription>
            </Alert>
          )}
          <form onSubmit={uploadAttachment} className='flex flex-col gap-3'>
            <Field>
              <FieldLabel htmlFor='journal-attachment-file'>Add supporting document</FieldLabel>
              <Input
                id='journal-attachment-file'
                type='file'
                accept='.pdf,.png,.jpg,.jpeg'
                onChange={event => setAttachmentFile(event.target.files?.[0] ?? null)}
                required
              />
            </Field>
            <Button type='submit' disabled={saving || !attachmentFile}>
              {saving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
              Upload attachment
            </Button>
          </form>
          <div className='flex flex-col gap-2'>
            {attachmentLoading ? (
              <Skeleton className='h-14 w-full' />
            ) : journalAttachments.length ? (
              journalAttachments.map(attachment => (
                <div key={attachment.id} className='flex items-center justify-between gap-3 rounded-md border p-3'>
                  <div className='min-w-0'>
                    <p className='truncate text-sm font-medium'>{attachment.original_name}</p>
                    <p className='text-muted-foreground text-xs'>
                      {new Intl.NumberFormat().format(attachment.size_bytes)} bytes
                      {attachment.uploader?.name ? ` · uploaded by ${attachment.uploader.name}` : ''}
                    </p>
                  </div>
                  <Button type='button' size='sm' variant='outline' onClick={() => void downloadAttachment(attachment)}>
                    <Download data-icon='inline-start' />
                    Download
                  </Button>
                </div>
              ))
            ) : (
              <p className='text-muted-foreground rounded-md border p-4 text-center text-sm'>No supporting documents attached.</p>
            )}
          </div>
        </DialogContent>
      </Dialog>
    </div>
  )
}

export default AccountingPage
