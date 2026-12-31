'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { DataTable } from '@/components/shared/data-table-shell'
import {
  createRecurringJournal,
  createYearEndClose,
  getCurrencies,
  generateRecurringJournal,
  getRecurringJournals,
  updateRecurringJournal,
  type FiscalPeriod,
  type CurrencyRecord,
  type LedgerAccount,
  type RecurringJournal
} from '@/lib/accounting-api'

type Props = {
  accounts: LedgerAccount[]
  periods: FiscalPeriod[]
  onAuthError: (error: unknown) => boolean
  onRefresh: () => void
}

const today = () => {
  const date = new Date()

  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

const annualPeriod = (period: FiscalPeriod) => {
  const start = new Date(`${period.starts_on.slice(0, 10)}T00:00:00`)
  const end = new Date(`${period.ends_on.slice(0, 10)}T00:00:00`)

  return start.getMonth() === 0 && start.getDate() === 1 && end.getMonth() === 11 && end.getDate() === 31
}

const AccountSelect = ({
  accounts,
  value,
  placeholder,
  onChange
}: {
  accounts: LedgerAccount[]
  value: string
  placeholder: string
  onChange: (value: string) => void
}) => (
  <Select value={value} onValueChange={selected => selected && onChange(selected)}>
    <SelectTrigger className='w-full'>
      <SelectValue placeholder={placeholder} />
    </SelectTrigger>
    <SelectContent>
      <SelectGroup>
        {accounts.map(account => (
          <SelectItem key={account.id} value={String(account.id)}>
            {account.code} · {account.name}
          </SelectItem>
        ))}
      </SelectGroup>
    </SelectContent>
  </Select>
)

const AccountingClosePanel = ({ accounts, periods, onAuthError, onRefresh }: Props) => {
  const [recurringJournals, setRecurringJournals] = useState<RecurringJournal[]>([])
  const [currencies, setCurrencies] = useState<CurrencyRecord[]>([])
  const [name, setName] = useState('')
  const [description, setDescription] = useState('')
  const [frequency, setFrequency] = useState<RecurringJournal['frequency']>('monthly')
  const [startsOn, setStartsOn] = useState(today)
  const [endsOn, setEndsOn] = useState('')
  const [amount, setAmount] = useState('')
  const [debitAccountId, setDebitAccountId] = useState('')
  const [creditAccountId, setCreditAccountId] = useState('')
  const [periodId, setPeriodId] = useState('')
  const [retainedEarningsAccountId, setRetainedEarningsAccountId] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)

  const activeAccounts = useMemo(() => accounts.filter(account => account.is_active), [accounts])
  const baseCurrency = currencies.find(currency => currency.is_base)?.code ?? 'GHS'
  const baseCurrencyAccounts = activeAccounts.filter(account => account.currency === baseCurrency)
  const equityAccounts = baseCurrencyAccounts.filter(account => account.type === 'equity')
  const usablePeriods = periods.filter(period => period.status === 'open' && annualPeriod(period))

  const loadRecurring = useCallback(async () => {
    setLoading(true)
    setError(null)
    const [journalResult, currencyResult] = await Promise.allSettled([getRecurringJournals(), getCurrencies()])

    if (journalResult.status === 'fulfilled') setRecurringJournals(journalResult.value.data)
    else if (!onAuthError(journalResult.reason)) {
      setError(journalResult.reason instanceof Error ? journalResult.reason.message : 'Recurring journals could not be loaded.')
    }

    if (currencyResult.status === 'fulfilled') setCurrencies(currencyResult.value)
    else if (!onAuthError(currencyResult.reason)) {
      setError(currencyResult.reason instanceof Error ? currencyResult.reason.message : 'Currencies could not be loaded.')
    }

    setLoading(false)
  }, [onAuthError])

  useEffect(() => {
    void Promise.resolve().then(loadRecurring)
  }, [loadRecurring, reloadKey])

  const refresh = () => {
    setReloadKey(current => current + 1)
    onRefresh()
  }

  const submitRecurringJournal = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    if (!debitAccountId || !creditAccountId || debitAccountId === creditAccountId || Number(amount) <= 0) {
      setError('Choose two different ledger accounts and an amount greater than zero.')

      return
    }

    if (endsOn && endsOn < startsOn) {
      setError('The schedule end date cannot be earlier than its start date.')

      return
    }

    setSaving(true)
    setError(null)

    try {
      await createRecurringJournal({
        name: name.trim(),
        description: description.trim(),
        frequency,
        starts_on: startsOn,
        ...(endsOn ? { ends_on: endsOn } : {}),
        lines: [
          {
            ledger_account_id: Number(debitAccountId),
            currency_code: baseCurrency,
            debit: Number(amount).toFixed(2),
            credit: '0.00',
            description: description.trim()
          },
          {
            ledger_account_id: Number(creditAccountId),
            currency_code: baseCurrency,
            debit: '0.00',
            credit: Number(amount).toFixed(2),
            description: description.trim()
          }
        ]
      })
      toast.success('Recurring journal schedule created.')
      setName('')
      setDescription('')
      setAmount('')
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Recurring journal could not be created.')
    } finally {
      setSaving(false)
    }
  }

  const toggleRecurring = async (journal: RecurringJournal) => {
    setSaving(true)
    setError(null)

    try {
      await updateRecurringJournal(journal.id, !journal.is_active)
      toast.success(`Schedule ${journal.is_active ? 'paused' : 'activated'}.`)
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Schedule status could not be changed.')
    } finally {
      setSaving(false)
    }
  }

  const generateNext = async (journal: RecurringJournal) => {
    if (!window.confirm(`Generate the due journal for ${journal.name}? It will be created as a draft for independent approval.`)) return

    setSaving(true)
    setError(null)

    try {
      const entry = await generateRecurringJournal(journal.id)

      toast.success(`${entry.entry_number} draft created. A different user must post it.`)
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Scheduled journal could not be generated.')
    } finally {
      setSaving(false)
    }
  }

  const prepareYearEnd = async () => {
    const period = usablePeriods.find(item => item.id === Number(periodId))

    if (!period || !retainedEarningsAccountId) {
      setError('Select an open annual fiscal period and a retained earnings equity account.')

      return
    }

    if (!window.confirm(`Prepare closing entries for ${period.name}? The resulting journal must be independently posted before the year can be closed.`)) return

    setSaving(true)
    setError(null)

    try {
      const journal = await createYearEndClose(period.id, Number(retainedEarningsAccountId))

      toast.success(`${journal.entry_number} year-end draft prepared.`)
      onRefresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Year-end closing journal could not be prepared.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className='flex flex-col gap-4'>
      {error && (
        <Alert variant='destructive'>
          <AlertTitle>Accounting operation needs attention</AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}

      <Card>
        <CardHeader>
          <CardTitle>Recurring journal schedules</CardTitle>
          <CardDescription>Schedules generate balanced draft entries; every generated journal still requires independent posting approval.</CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-5'>
          <form onSubmit={submitRecurringJournal} className='flex flex-col gap-4 rounded-lg border p-4'>
            <h3 className='font-medium'>Create a recurring schedule · {baseCurrency}</h3>
            <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-4'>
              <Field>
                <FieldLabel htmlFor='recurring-name'>Schedule name</FieldLabel>
                <Input id='recurring-name' value={name} onChange={event => setName(event.target.value)} maxLength={255} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='recurring-description'>Journal description</FieldLabel>
                <Input id='recurring-description' value={description} onChange={event => setDescription(event.target.value)} maxLength={2000} required />
              </Field>
              <Field>
                <FieldLabel>Frequency</FieldLabel>
                <Select value={frequency} onValueChange={value => value && setFrequency(value as RecurringJournal['frequency'])}>
                  <SelectTrigger className='w-full'><SelectValue /></SelectTrigger>
                  <SelectContent><SelectGroup>
                    <SelectItem value='monthly'>Monthly</SelectItem>
                    <SelectItem value='quarterly'>Quarterly</SelectItem>
                    <SelectItem value='annually'>Annually</SelectItem>
                  </SelectGroup></SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel htmlFor='recurring-amount'>Amount · {baseCurrency}</FieldLabel>
                <Input id='recurring-amount' type='number' min='0.01' step='0.01' value={amount} onChange={event => setAmount(event.target.value)} required />
              </Field>
              <Field>
                <FieldLabel>Debit account</FieldLabel>
                <AccountSelect accounts={baseCurrencyAccounts} value={debitAccountId} placeholder='Choose account' onChange={setDebitAccountId} />
              </Field>
              <Field>
                <FieldLabel>Credit account</FieldLabel>
                <AccountSelect accounts={baseCurrencyAccounts} value={creditAccountId} placeholder='Choose account' onChange={setCreditAccountId} />
              </Field>
              <Field>
                <FieldLabel htmlFor='recurring-start'>First run date</FieldLabel>
                <Input id='recurring-start' type='date' value={startsOn} onChange={event => setStartsOn(event.target.value)} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='recurring-end'>End date · optional</FieldLabel>
                <Input id='recurring-end' type='date' min={startsOn} value={endsOn} onChange={event => setEndsOn(event.target.value)} />
              </Field>
            </FieldGroup>
            <Button type='submit' disabled={saving || !baseCurrencyAccounts.length}>Create schedule</Button>
          </form>

          <DataTable
            data={recurringJournals}
            columns={[
              {
                accessorKey: 'name',
                header: 'Schedule',
                cell: ({ row }) => (
                  <div>
                    <p className='font-medium'>{row.original.name}</p>
                    <p className='text-muted-foreground text-xs'>{row.original.description}</p>
                  </div>
                )
              },
              { accessorKey: 'frequency', header: 'Frequency', cell: ({ row }) => <span className='capitalize'>{row.original.frequency}</span> },
              { accessorKey: 'next_run_on', header: 'Next run', cell: ({ row }) => row.original.next_run_on?.slice(0, 10) ?? '—' },
              { accessorKey: 'is_active', header: 'Status', cell: ({ row }) => <Badge variant={row.original.is_active ? 'default' : 'secondary'}>{row.original.is_active ? 'active' : 'paused'}</Badge> },
              { id: 'template', header: 'Template', accessorFn: journal => `${journal.lines.length} lines` },
              {
                id: 'actions',
                header: 'Actions',
                enableHiding: false,
                cell: ({ row }) => (
                  <div className='flex gap-2'>
                    <Button size='sm' variant='outline' onClick={() => void generateNext(row.original)} disabled={saving || !row.original.is_active}>Generate</Button>
                    <Button size='sm' variant='ghost' onClick={() => void toggleRecurring(row.original)} disabled={saving}>{row.original.is_active ? 'Pause' : 'Activate'}</Button>
                  </div>
                )
              }
            ]}
            tableOptions={{ getRowId: journal => String(journal.id) }}
            loading={loading}
            enableRowSelection={false}
            emptyState='No recurring schedules yet.'
          />
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Year-end close</CardTitle>
          <CardDescription>Prepare a closing journal for a full-year period. Post it independently before closing the fiscal period.</CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-4'>
          <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(220px,1fr)_minmax(220px,1fr)_auto] lg:items-end'>
            <Field>
              <FieldLabel>Open annual period</FieldLabel>
              <Select value={periodId} onValueChange={value => value && setPeriodId(value)}>
                <SelectTrigger className='w-full'><SelectValue placeholder='Choose annual period' /></SelectTrigger>
                <SelectContent><SelectGroup>
                  {usablePeriods.map(period => <SelectItem key={period.id} value={String(period.id)}>{period.name} · {period.starts_on.slice(0, 10)} – {period.ends_on.slice(0, 10)}</SelectItem>)}
                </SelectGroup></SelectContent>
              </Select>
            </Field>
            <Field>
              <FieldLabel>Retained earnings · {baseCurrency}</FieldLabel>
              <AccountSelect accounts={equityAccounts} value={retainedEarningsAccountId} placeholder='Choose equity account' onChange={setRetainedEarningsAccountId} />
            </Field>
            <Button onClick={() => void prepareYearEnd()} disabled={saving || !periodId || !retainedEarningsAccountId}>Prepare close journal</Button>
          </FieldGroup>
          {!usablePeriods.length && <p className='text-muted-foreground text-sm'>No open full-year fiscal period is available.</p>}
        </CardContent>
      </Card>
    </div>
  )
}

export default AccountingClosePanel
