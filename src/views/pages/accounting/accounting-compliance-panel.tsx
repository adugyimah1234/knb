'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'

import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldGroup, FieldLabel, FieldSet, FieldLegend } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  createCurrencyRevaluation,
  getCurrencies,
  getCurrencyRevaluations,
  getInventoryValuation,
  getInventoryValuationReconciliations,
  getInventoryValuationSettings,
  getTaxReturnReport,
  saveInventoryValuationSettings,
  type CurrencyRevaluationRun,
  type CurrencyRecord,
  type FiscalPeriod,
  type InventoryValuationReconciliation,
  type InventoryValuationReport,
  type LedgerAccount,
  type TaxReturnReport
} from '@/lib/accounting-api'

type Props = {
  accounts: LedgerAccount[]
  periods: FiscalPeriod[]
  onAuthError: (error: unknown) => boolean
  onRefresh: () => void
}

const localDate = (date: Date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')

  return `${year}-${month}-${day}`
}

const formatAmount = (value: string | number) =>
  new Intl.NumberFormat('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value))

const formatDate = (value: string) => {
  const date = new Date(`${value.slice(0, 10)}T00:00:00`)

  return Number.isNaN(date.getTime())
    ? '—'
    : new Intl.DateTimeFormat('en-GH', { day: 'numeric', month: 'short', year: 'numeric' }).format(date)
}

const AccountingCompliancePanel = ({ accounts, periods, onAuthError, onRefresh }: Props) => {
  const today = localDate(new Date())
  const monthStart = localDate(new Date(new Date().getFullYear(), new Date().getMonth(), 1))
  const [currencies, setCurrencies] = useState<CurrencyRecord[]>([])
  const [revaluations, setRevaluations] = useState<CurrencyRevaluationRun[]>([])
  const [valuationSettings, setValuationSettings] = useState<number[]>([])
  const [selectedInventoryAccounts, setSelectedInventoryAccounts] = useState<number[]>([])
  const [valuation, setValuation] = useState<InventoryValuationReport | null>(null)
  const [reconciliationHistory, setReconciliationHistory] = useState<InventoryValuationReconciliation[]>([])
  const [taxReport, setTaxReport] = useState<TaxReturnReport | null>(null)
  const [taxFrom, setTaxFrom] = useState(monthStart)
  const [taxTo, setTaxTo] = useState(today)
  const [revaluationDate, setRevaluationDate] = useState(today)
  const [gainAccountId, setGainAccountId] = useState('')
  const [lossAccountId, setLossAccountId] = useState('')
  const [panelError, setPanelError] = useState<string | null>(null)
  const [taxError, setTaxError] = useState<string | null>(null)
  const [valuationError, setValuationError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)

  const baseCurrency = currencies.find(currency => currency.is_base)?.code ?? 'GHS'

  const eligibleInventoryAccounts = useMemo(
    () => accounts.filter(account => account.is_active && account.type === 'asset' && account.currency === baseCurrency),
    [accounts, baseCurrency]
  )

  const gainAccounts = useMemo(
    () => accounts.filter(account => account.is_active && account.type === 'income' && account.currency === baseCurrency),
    [accounts, baseCurrency]
  )

  const lossAccounts = useMemo(
    () => accounts.filter(account => account.is_active && account.type === 'expense' && account.currency === baseCurrency),
    [accounts, baseCurrency]
  )

  const selectedGainAccountId = gainAccountId || (gainAccounts.length ? String(gainAccounts[0].id) : '')
  const selectedLossAccountId = lossAccountId || (lossAccounts.length ? String(lossAccounts[0].id) : '')

  const dateIsInOpenPeriod = periods.some(
    period => period.status === 'open' && revaluationDate >= period.starts_on && revaluationDate <= period.ends_on
  )

  const loadPanel = useCallback(async () => {
    setLoading(true)
    setPanelError(null)
    setTaxError(null)

    const [currencyResult, revaluationResult, settingsResult, historyResult, taxResult] = await Promise.allSettled([
      getCurrencies(),
      getCurrencyRevaluations(),
      getInventoryValuationSettings(),
      getInventoryValuationReconciliations(),
      getTaxReturnReport(taxFrom, taxTo)
    ])

    const firstAuthorizationFailure = [
      currencyResult,
      revaluationResult,
      settingsResult,
      historyResult,
      taxResult
    ].find(result => result.status === 'rejected' && onAuthError(result.reason))

    if (firstAuthorizationFailure) {
      setLoading(false)

      return
    }

    const failures: string[] = []

    if (currencyResult.status === 'fulfilled') setCurrencies(currencyResult.value)
    else failures.push(currencyResult.reason instanceof Error ? currencyResult.reason.message : 'Currencies could not be loaded.')

    if (revaluationResult.status === 'fulfilled') setRevaluations(revaluationResult.value)
    else failures.push(revaluationResult.reason instanceof Error ? revaluationResult.reason.message : 'Revaluation history could not be loaded.')

    if (settingsResult.status === 'fulfilled') {
      const configuredIds = settingsResult.value?.ledger_account_ids ?? []

      setValuationSettings(configuredIds)
      setSelectedInventoryAccounts(current => current.length ? current : configuredIds)
    } else {
      failures.push(settingsResult.reason instanceof Error ? settingsResult.reason.message : 'Inventory settings could not be loaded.')
    }

    if (historyResult.status === 'fulfilled') setReconciliationHistory(historyResult.value)
    else failures.push(historyResult.reason instanceof Error ? historyResult.reason.message : 'Reconciliation history could not be loaded.')

    if (taxResult.status === 'fulfilled') setTaxReport(taxResult.value)
    else {
      setTaxError(taxResult.reason instanceof Error ? taxResult.reason.message : 'Tax return report could not be loaded.')
    }

    if (failures.length) setPanelError(failures.join(' '))

    const configuredIds = settingsResult.status === 'fulfilled' ? settingsResult.value?.ledger_account_ids ?? [] : []

    if (configuredIds.length) {
      try {
        setValuation(await getInventoryValuation(configuredIds))
      } catch (error) {
        setValuationError(error instanceof Error ? error.message : 'Inventory valuation could not be loaded.')
        onAuthError(error)
      }
    } else {
      setValuation(null)
    }

    setLoading(false)
  }, [onAuthError, taxFrom, taxTo])

  useEffect(() => {
    void Promise.resolve().then(loadPanel)
  }, [loadPanel, reloadKey])

  const refreshPanel = () => {
    setReloadKey(current => current + 1)
    onRefresh()
  }

  const runValuation = async () => {
    setValuationError(null)
    setSaving(true)

    try {
      const result = await getInventoryValuation(selectedInventoryAccounts)

      setValuation(result)
      toast.success(result.alert ? 'Inventory valuation found a variance.' : 'Inventory valuation reconciles to the ledger.')
    } catch (error) {
      if (!onAuthError(error)) setValuationError(error instanceof Error ? error.message : 'Inventory valuation could not be loaded.')
    } finally {
      setSaving(false)
    }
  }

  const saveValuationAccounts = async () => {
    if (!selectedInventoryAccounts.length) {
      setValuationError('Select at least one base-currency inventory asset account.')

      return
    }

    setSaving(true)
    setValuationError(null)

    try {
      const saved = await saveInventoryValuationSettings(selectedInventoryAccounts)

      setValuationSettings(saved.ledger_account_ids)
      const report = await getInventoryValuation(saved.ledger_account_ids)

      setValuation(report)
      toast.success('Inventory valuation accounts saved.')
      refreshPanel()
    } catch (error) {
      if (!onAuthError(error)) setValuationError(error instanceof Error ? error.message : 'Inventory settings could not be saved.')
    } finally {
      setSaving(false)
    }
  }

  const createRevaluationDraft = async () => {
    setSaving(true)
    setPanelError(null)

    try {
      const run = await createCurrencyRevaluation({
        as_of: revaluationDate,
        fx_gain_account_id: Number(selectedGainAccountId),
        fx_loss_account_id: Number(selectedLossAccountId)
      })

      toast.success(`Draft ${run.journal_entry?.entry_number ?? 'revaluation journal'} created. A different user must post it.`)
      refreshPanel()
    } catch (error) {
      if (!onAuthError(error)) setPanelError(error instanceof Error ? error.message : 'Currency revaluation could not be created.')
    } finally {
      setSaving(false)
    }
  }

  const runTaxReport = async () => {
    setSaving(true)
    setTaxError(null)

    try {
      setTaxReport(await getTaxReturnReport(taxFrom, taxTo))
    } catch (error) {
      if (!onAuthError(error)) setTaxError(error instanceof Error ? error.message : 'Tax return report could not be loaded.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className='flex flex-col gap-4'>
      {panelError && (
        <Alert variant='destructive'>
          <AlertTitle>Accounting setup could not be loaded</AlertTitle>
          <AlertDescription>{panelError}</AlertDescription>
        </Alert>
      )}

      <div className='grid gap-4 xl:grid-cols-2'>
        <Card>
          <CardHeader>
            <CardTitle>Foreign currency revaluation</CardTitle>
            <CardDescription>
              Prepare a balanced draft using effective rates. The journal requires independent approval.
            </CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-4'>
            <FieldGroup className='grid gap-4 sm:grid-cols-3'>
              <Field>
                <FieldLabel htmlFor='revaluation-date'>Revaluation date</FieldLabel>
                <Input
                  id='revaluation-date'
                  type='date'
                  max={today}
                  value={revaluationDate}
                  onChange={event => setRevaluationDate(event.target.value)}
                />
              </Field>
              <Field>
                <FieldLabel>FX gain account · {baseCurrency}</FieldLabel>
                <Select value={selectedGainAccountId} onValueChange={value => value && setGainAccountId(value)}>
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Select income account' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {gainAccounts.map(account => (
                        <SelectItem key={account.id} value={String(account.id)}>
                          {account.code} · {account.name}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel>FX loss account · {baseCurrency}</FieldLabel>
                <Select value={selectedLossAccountId} onValueChange={value => value && setLossAccountId(value)}>
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Select expense account' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {lossAccounts.map(account => (
                        <SelectItem key={account.id} value={String(account.id)}>
                          {account.code} · {account.name}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
            </FieldGroup>
            <div className='flex flex-wrap items-center justify-between gap-3'>
              <p className='text-muted-foreground text-xs'>
                {dateIsInOpenPeriod ? 'Date is in an open fiscal period.' : 'Select a date in an open fiscal period.'}
              </p>
              <Button
                onClick={() => void createRevaluationDraft()}
                disabled={saving || !dateIsInOpenPeriod || !selectedGainAccountId || !selectedLossAccountId}
              >
                Create revaluation draft
              </Button>
            </div>
            <div className='overflow-x-auto'>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Date</TableHead>
                    <TableHead>Journal</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className='text-right'>Accounts</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {revaluations.map(run => (
                    <TableRow key={run.id}>
                      <TableCell>{formatDate(run.as_of)}</TableCell>
                      <TableCell className='font-mono text-xs'>{run.journal_entry?.entry_number ?? '—'}</TableCell>
                      <TableCell>
                        <Badge variant={run.journal_entry?.status === 'posted' ? 'default' : 'outline'}>
                          {run.journal_entry?.status ?? 'missing journal'}
                        </Badge>
                      </TableCell>
                      <TableCell className='text-right tabular-nums'>{run.items.length}</TableCell>
                    </TableRow>
                  ))}
                  {!revaluations.length && (
                    <TableRow>
                      <TableCell colSpan={4} className='text-muted-foreground h-16 text-center'>
                        {loading ? 'Loading revaluation history…' : 'No revaluation drafts yet.'}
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
            <CardTitle>Inventory valuation check</CardTitle>
            <CardDescription>
              Compares current stock at current cost price with posted balances in the selected inventory accounts.
            </CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-4'>
            <FieldSet>
              <FieldLegend>Inventory asset accounts · {baseCurrency}</FieldLegend>
              <div className='grid gap-2 sm:grid-cols-2'>
                {eligibleInventoryAccounts.map(account => (
                  <label key={account.id} className='flex items-center gap-2 rounded-md border p-3 text-sm'>
                    <Checkbox
                      checked={selectedInventoryAccounts.includes(account.id)}
                      onCheckedChange={checked =>
                        setSelectedInventoryAccounts(current =>
                          checked === true
                            ? [...current, account.id]
                            : current.filter(accountId => accountId !== account.id)
                        )
                      }
                    />
                    <span>
                      <span className='font-mono text-xs'>{account.code}</span>
                      <span className='ml-2'>{account.name}</span>
                    </span>
                  </label>
                ))}
                {!eligibleInventoryAccounts.length && (
                  <p className='text-muted-foreground text-sm'>Create an active base-currency asset account first.</p>
                )}
              </div>
            </FieldSet>
            {valuationError && (
              <Alert variant='destructive'>
                <AlertTitle>Valuation check unavailable</AlertTitle>
                <AlertDescription>{valuationError}</AlertDescription>
              </Alert>
            )}
            {valuation ? (
              <div className='grid gap-3 sm:grid-cols-3'>
                {[
                  ['Stock value', valuation.inventory_value],
                  ['Ledger balance', valuation.ledger_balance],
                  ['Variance', valuation.variance]
                ].map(([label, amount]) => (
                  <div key={label} className='rounded-lg border p-3'>
                    <p className='text-muted-foreground text-xs'>{label}</p>
                    <p className='mt-1 font-mono text-lg tabular-nums'>{formatAmount(amount)}</p>
                  </div>
                ))}
                <div className='sm:col-span-3'>
                  <Badge variant={valuation.alert ? 'destructive' : 'secondary'}>
                    {valuation.alert
                      ? `Variance alert · ${valuation.unpriced_stock_quantity} unpriced units`
                      : 'Reconciled'}
                  </Badge>
                </div>
              </div>
            ) : loading ? (
              <Skeleton className='h-24 w-full' />
            ) : (
              <p className='text-muted-foreground text-sm'>Select accounts and save or run a valuation check.</p>
            )}
            <div className='flex flex-wrap gap-2'>
              <Button variant='outline' onClick={() => void runValuation()} disabled={saving || !selectedInventoryAccounts.length}>
                Run check
              </Button>
              <Button onClick={() => void saveValuationAccounts()} disabled={saving || !selectedInventoryAccounts.length}>
                Save accounts
              </Button>
            </div>
            <div className='overflow-x-auto'>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Daily check</TableHead>
                    <TableHead>Status</TableHead>
                    <TableHead className='text-right'>Variance</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {reconciliationHistory.slice(0, 5).map(item => (
                    <TableRow key={item.id}>
                      <TableCell>{formatDate(item.reconciliation_date)}</TableCell>
                      <TableCell>
                        <Badge variant={item.status === 'variance' ? 'destructive' : 'secondary'}>{item.status}</Badge>
                      </TableCell>
                      <TableCell className='text-right font-mono tabular-nums'>{formatAmount(item.variance)}</TableCell>
                    </TableRow>
                  ))}
                  {!reconciliationHistory.length && (
                    <TableRow>
                      <TableCell colSpan={3} className='text-muted-foreground h-16 text-center'>
                        {loading ? 'Loading daily checks…' : 'Daily checks appear here after the scheduled job runs.'}
                      </TableCell>
                    </TableRow>
                  )}
                </TableBody>
              </Table>
            </div>
            {valuationSettings.length > 0 && (
              <p className='text-muted-foreground text-xs'>
                Scheduled checks use {valuationSettings.length} saved account{valuationSettings.length === 1 ? '' : 's'}.
              </p>
            )}
          </CardContent>
        </Card>
      </div>

      <Card>
        <CardHeader>
          <CardTitle>Tax return summary</CardTitle>
          <CardDescription>
            Review stored sales tax and completed return credits. This report does not file with GRA.
          </CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-4'>
          <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(180px,240px)_minmax(180px,240px)_auto] lg:items-end'>
            <Field>
              <FieldLabel htmlFor='tax-report-from'>Period start</FieldLabel>
              <Input
                id='tax-report-from'
                type='date'
                max={taxTo}
                value={taxFrom}
                onChange={event => setTaxFrom(event.target.value)}
              />
            </Field>
            <Field>
              <FieldLabel htmlFor='tax-report-to'>Period end</FieldLabel>
              <Input
                id='tax-report-to'
                type='date'
                min={taxFrom}
                max={today}
                value={taxTo}
                onChange={event => setTaxTo(event.target.value)}
              />
            </Field>
            <Button onClick={() => void runTaxReport()} disabled={saving || !taxFrom || !taxTo}>
              Run tax summary
            </Button>
          </FieldGroup>
          {taxError && (
            <Alert variant='destructive'>
              <AlertTitle>Tax summary unavailable</AlertTitle>
              <AlertDescription>{taxError}</AlertDescription>
            </Alert>
          )}
          {taxReport && (
            <>
              <div className='grid gap-3 sm:grid-cols-3'>
                {[
                  ['Net taxable base', taxReport.net_taxable_base],
                  ['Sales tax', taxReport.sales_tax],
                  ['Net tax due', taxReport.net_tax_due]
                ].map(([label, amount]) => (
                  <div key={label} className='rounded-lg border p-3'>
                    <p className='text-muted-foreground text-xs'>{label} · {taxReport.currency}</p>
                    <p className='mt-1 font-mono text-lg tabular-nums'>{formatAmount(amount)}</p>
                  </div>
                ))}
              </div>
              <div className='overflow-x-auto'>
                <Table>
                  <TableHeader>
                    <TableRow>
                      <TableHead>Tax</TableHead>
                      <TableHead>Rates</TableHead>
                      <TableHead className='text-right'>Taxable base</TableHead>
                      <TableHead className='text-right'>Sales tax</TableHead>
                      <TableHead className='text-right'>Return credits</TableHead>
                      <TableHead className='text-right'>Net tax</TableHead>
                    </TableRow>
                  </TableHeader>
                  <TableBody>
                    {taxReport.rates.map(row => (
                      <TableRow key={row.code}>
                        <TableCell>
                          <span className='font-mono text-xs'>{row.code}</span>
                          <span className='ml-2'>{row.name}</span>
                        </TableCell>
                        <TableCell>{row.rates.length ? row.rates.map(rate => `${rate}%`).join(', ') : '—'}</TableCell>
                        <TableCell className='text-right font-mono tabular-nums'>{formatAmount(row.taxable_base)}</TableCell>
                        <TableCell className='text-right font-mono tabular-nums'>{formatAmount(row.sales_tax)}</TableCell>
                        <TableCell className='text-right font-mono tabular-nums'>{formatAmount(row.returns_tax)}</TableCell>
                        <TableCell className='text-right font-mono tabular-nums'>{formatAmount(row.tax_due)}</TableCell>
                      </TableRow>
                    ))}
                    {!taxReport.rates.length && (
                      <TableRow>
                        <TableCell colSpan={6} className='text-muted-foreground h-16 text-center'>
                          No tax activity in this period.
                        </TableCell>
                      </TableRow>
                    )}
                  </TableBody>
                </Table>
              </div>
              <p className='text-muted-foreground text-xs'>{taxReport.note}</p>
            </>
          )}
        </CardContent>
      </Card>
    </div>
  )
}

export default AccountingCompliancePanel
