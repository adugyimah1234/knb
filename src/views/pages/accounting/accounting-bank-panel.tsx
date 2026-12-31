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
  createBankLedgerAccount,
  getBankLedgerAccounts,
  getBankLedgerJournalEntries,
  getBankStatement,
  getBankStatements,
  importBankStatement,
  matchBankStatementLine,
  reconcileBankStatement,
  type BankLedgerAccount,
  type BankStatement,
  type JournalEntry,
  type LedgerAccount
} from '@/lib/accounting-api'

type Props = {
  accounts: LedgerAccount[]
  onAuthError: (error: unknown) => boolean
  onRefresh: () => void
}

const cents = (value: string | number) => Math.round(Number(value) * 100)

const AccountingBankPanel = ({ accounts, onAuthError, onRefresh }: Props) => {
  const [bankAccounts, setBankAccounts] = useState<BankLedgerAccount[]>([])
  const [statements, setStatements] = useState<BankStatement[]>([])
  const [statement, setStatement] = useState<BankStatement | null>(null)
  const [journalEntries, setJournalEntries] = useState<JournalEntry[]>([])
  const [matchSelections, setMatchSelections] = useState<Record<number, string>>({})
  const [bankAccountId, setBankAccountId] = useState('')
  const [statementId, setStatementId] = useState('')
  const [ledgerAccountId, setLedgerAccountId] = useState('')

  const [newAccount, setNewAccount] = useState({
    name: '',
    bankName: '',
    accountName: '',
    accountNumber: '',
    branch: ''
  })

  const [statementForm, setStatementForm] = useState({
    reference: '',
    periodStart: '',
    periodEnd: '',
    openingBalance: '',
    closingBalance: '',
    file: null as File | null
  })

  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)

  const activeAssetAccounts = useMemo(
    () => accounts.filter(account => account.is_active && account.type === 'asset'),
    [accounts]
  )

  const selectedLedgerAccount = activeAssetAccounts.find(account => account.id === Number(ledgerAccountId))
  const selectedBankAccount = bankAccounts.find(account => account.id === Number(bankAccountId))

  const loadBankAccounts = useCallback(async () => {
    setLoading(true)
    setError(null)

    try {
      const response = await getBankLedgerAccounts()

      setBankAccounts(response.data)
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Bank accounts could not be loaded.')
    } finally {
      setLoading(false)
    }
  }, [onAuthError])

  useEffect(() => {
    void Promise.resolve().then(loadBankAccounts)
  }, [loadBankAccounts, reloadKey])

  const refresh = () => {
    setReloadKey(current => current + 1)
    onRefresh()
  }

  const loadStatements = async (value: string) => {
    setBankAccountId(value)
    setStatementId('')
    setStatement(null)
    setStatements([])
    if (!value) return

    setLoading(true)
    setError(null)

    try {
      const response = await getBankStatements(Number(value))

      setStatements(response.data)
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Bank statements could not be loaded.')
    } finally {
      setLoading(false)
    }
  }

  const loadStatement = async (value: string) => {
    setStatementId(value)
    setStatement(null)
    setJournalEntries([])
    setMatchSelections({})
    if (!value || !selectedBankAccount) return

    setLoading(true)
    setError(null)

    try {
      const statementResult = await getBankStatement(Number(value))

      const journalResult = await getBankLedgerJournalEntries(
        selectedBankAccount.ledger_account_id,
        statementResult.period_start.slice(0, 10),
        statementResult.period_end.slice(0, 10)
      )

      setStatement(statementResult)
      setJournalEntries(journalResult.data)
      setMatchSelections(
        Object.fromEntries(
          (statementResult.lines ?? [])
            .filter(line => line.journal_entry_line_id !== null)
            .map(line => [line.id, String(line.journal_entry_line_id)])
        )
      )
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Statement details could not be loaded.')
    } finally {
      setLoading(false)
    }
  }

  const saveBankAccount = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    if (!selectedLedgerAccount) {
      setError('Choose an active asset ledger account for the bank account.')

      return
    }

    setSaving(true)
    setError(null)

    try {
      await createBankLedgerAccount({
        name: newAccount.name.trim(),
        bank_name: newAccount.bankName.trim(),
        account_name: newAccount.accountName.trim(),
        ...(newAccount.accountNumber.trim() ? { account_number: newAccount.accountNumber.trim() } : {}),
        ...(newAccount.branch.trim() ? { branch: newAccount.branch.trim() } : {}),
        currency: selectedLedgerAccount.currency,
        ledger_account_id: selectedLedgerAccount.id
      })
      toast.success('Bank account linked to the ledger.')
      setNewAccount({ name: '', bankName: '', accountName: '', accountNumber: '', branch: '' })
      setLedgerAccountId('')
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Bank account could not be created.')
    } finally {
      setSaving(false)
    }
  }

  const importStatementFile = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    if (!bankAccountId || !statementForm.file) {
      setError('Select a bank account and statement file.')

      return
    }

    if (statementForm.periodEnd < statementForm.periodStart) {
      setError('The statement end date must be on or after the start date.')

      return
    }

    setSaving(true)
    setError(null)

    try {
      const imported = await importBankStatement(Number(bankAccountId), {
        statement_reference: statementForm.reference.trim(),
        period_start: statementForm.periodStart,
        period_end: statementForm.periodEnd,
        opening_balance: statementForm.openingBalance,
        closing_balance: statementForm.closingBalance,
        statement_file: statementForm.file
      })

      toast.success('Statement imported. Exact date-and-amount matches were linked automatically where unambiguous.')
      setStatementForm(current => ({ ...current, reference: '', file: null }))
      setStatementId(String(imported.id))
      refresh()
      await loadStatements(bankAccountId)
      await loadStatement(String(imported.id))
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Bank statement could not be imported.')
    } finally {
      setSaving(false)
    }
  }

  const candidatesForLine = (line: NonNullable<BankStatement['lines']>[number]) =>
    journalEntries.flatMap(entry =>
      entry.lines
        .filter(
          journalLine =>
            journalLine.id !== undefined &&
            journalLine.ledger_account_id === selectedBankAccount?.ledger_account_id &&
            (journalLine.currency_code ?? selectedBankAccount.currency) === selectedBankAccount.currency &&
            entry.entry_date.slice(0, 10) === line.transaction_date.slice(0, 10) &&
            cents(journalLine.debit) - cents(journalLine.credit) === cents(line.amount)
        )
        .map(journalLine => ({ entry, journalLine }))
    )

  const matchLine = async (lineId: number) => {
    if (!statement || !matchSelections[lineId]) {
      setError('Choose a matching posted ledger line first.')

      return
    }

    setSaving(true)
    setError(null)

    try {
      await matchBankStatementLine(statement.id, lineId, Number(matchSelections[lineId]))
      toast.success('Statement transaction matched.')
      await loadStatement(String(statement.id))
      onRefresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Transaction could not be matched.')
    } finally {
      setSaving(false)
    }
  }

  const reconcile = async () => {
    if (!statement || !window.confirm(`Reconcile statement ${statement.statement_reference}? This locks its transactions.`)) return

    setSaving(true)
    setError(null)

    try {
      await reconcileBankStatement(statement.id)
      toast.success('Bank statement reconciled and account balance updated.')
      await loadStatements(bankAccountId)
      await loadStatement(String(statement.id))
      onRefresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Statement could not be reconciled.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <div className='flex flex-col gap-4'>
      {error && (
        <Alert variant='destructive'>
          <AlertTitle>Bank reconciliation needs attention</AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}

      <Card>
        <CardHeader>
          <CardTitle>Bank accounts</CardTitle>
          <CardDescription>Link each bank account to an active asset ledger account in the same currency.</CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-4'>
          <form onSubmit={saveBankAccount} className='flex flex-col gap-4 rounded-lg border p-4'>
            <h3 className='font-medium'>Add a bank account</h3>
            <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-3'>
              <Field>
                <FieldLabel htmlFor='bank-label'>Display name</FieldLabel>
                <Input id='bank-label' value={newAccount.name} onChange={event => setNewAccount(current => ({ ...current, name: event.target.value }))} maxLength={255} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='bank-name'>Bank</FieldLabel>
                <Input id='bank-name' value={newAccount.bankName} onChange={event => setNewAccount(current => ({ ...current, bankName: event.target.value }))} maxLength={255} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='bank-account-name'>Account name</FieldLabel>
                <Input id='bank-account-name' value={newAccount.accountName} onChange={event => setNewAccount(current => ({ ...current, accountName: event.target.value }))} maxLength={255} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='bank-account-number'>Account number · optional</FieldLabel>
                <Input id='bank-account-number' value={newAccount.accountNumber} onChange={event => setNewAccount(current => ({ ...current, accountNumber: event.target.value }))} maxLength={255} />
              </Field>
              <Field>
                <FieldLabel htmlFor='bank-branch'>Branch · optional</FieldLabel>
                <Input id='bank-branch' value={newAccount.branch} onChange={event => setNewAccount(current => ({ ...current, branch: event.target.value }))} maxLength={255} />
              </Field>
              <Field>
                <FieldLabel>Asset ledger account</FieldLabel>
                <Select value={ledgerAccountId} onValueChange={value => value && setLedgerAccountId(value)}>
                  <SelectTrigger className='w-full'><SelectValue placeholder='Choose account' /></SelectTrigger>
                  <SelectContent><SelectGroup>
                    {activeAssetAccounts.map(account => <SelectItem key={account.id} value={String(account.id)}>{account.code} · {account.name} · {account.currency}</SelectItem>)}
                  </SelectGroup></SelectContent>
                </Select>
              </Field>
            </FieldGroup>
            <Button type='submit' disabled={saving || !ledgerAccountId}>Link bank account</Button>
          </form>

          <div className='grid gap-3 sm:grid-cols-2 xl:grid-cols-3'>
            {bankAccounts.map(account => (
              <button
                type='button'
                key={account.id}
                onClick={() => void loadStatements(String(account.id))}
                className={`rounded-lg border p-4 text-left transition-colors hover:bg-muted/50 ${bankAccountId === String(account.id) ? 'border-primary bg-muted/40' : ''}`}
              >
                <span className='block font-medium'>{account.name}</span>
                <span className='text-muted-foreground mt-1 block text-xs'>{account.bank_name} · {account.currency} · {account.account_number_masked ?? 'number not recorded'}</span>
                <span className='mt-2 block font-mono text-sm tabular-nums'>Balance {amountText(account.current_balance)}</span>
              </button>
            ))}
            {!bankAccounts.length && <p className='text-muted-foreground text-sm'>{loading ? 'Loading bank accounts…' : 'No bank accounts are configured.'}</p>}
          </div>
        </CardContent>
      </Card>

      {selectedBankAccount && (
        <Card>
          <CardHeader>
            <CardTitle>Statements · {selectedBankAccount.name}</CardTitle>
            <CardDescription>Import a CSV or OFX file; CSV requires transaction_date (or date) and amount headers.</CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-5'>
            <form onSubmit={importStatementFile} className='flex flex-col gap-4 rounded-lg border p-4'>
              <h3 className='font-medium'>Import statement · {selectedBankAccount.currency}</h3>
              <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-3'>
                <Field>
                  <FieldLabel htmlFor='statement-reference'>Statement reference</FieldLabel>
                  <Input id='statement-reference' value={statementForm.reference} onChange={event => setStatementForm(current => ({ ...current, reference: event.target.value }))} maxLength={255} required />
                </Field>
                <Field>
                  <FieldLabel htmlFor='statement-start'>Period start</FieldLabel>
                  <Input id='statement-start' type='date' value={statementForm.periodStart} onChange={event => setStatementForm(current => ({ ...current, periodStart: event.target.value }))} required />
                </Field>
                <Field>
                  <FieldLabel htmlFor='statement-end'>Period end</FieldLabel>
                  <Input id='statement-end' type='date' min={statementForm.periodStart} value={statementForm.periodEnd} onChange={event => setStatementForm(current => ({ ...current, periodEnd: event.target.value }))} required />
                </Field>
                <Field>
                  <FieldLabel htmlFor='statement-opening'>Opening balance</FieldLabel>
                  <Input id='statement-opening' type='number' step='0.01' value={statementForm.openingBalance} onChange={event => setStatementForm(current => ({ ...current, openingBalance: event.target.value }))} required />
                </Field>
                <Field>
                  <FieldLabel htmlFor='statement-closing'>Closing balance</FieldLabel>
                  <Input id='statement-closing' type='number' step='0.01' value={statementForm.closingBalance} onChange={event => setStatementForm(current => ({ ...current, closingBalance: event.target.value }))} required />
                </Field>
                <Field>
                  <FieldLabel htmlFor='statement-file'>CSV or OFX file</FieldLabel>
                  <Input id='statement-file' type='file' accept='.csv,.ofx,.txt' onChange={event => setStatementForm(current => ({ ...current, file: event.target.files?.[0] ?? null }))} required />
                </Field>
              </FieldGroup>
              <Button type='submit' disabled={saving || !statementForm.file}>Import statement</Button>
            </form>

            <Field>
              <FieldLabel>Imported statements</FieldLabel>
              <Select value={statementId} onValueChange={value => value && void loadStatement(value)}>
                <SelectTrigger className='w-full sm:max-w-xl'><SelectValue placeholder='Select statement' /></SelectTrigger>
                <SelectContent><SelectGroup>
                  {statements.map(item => <SelectItem key={item.id} value={String(item.id)}>{item.statement_reference} · {item.period_start.slice(0, 10)} – {item.period_end.slice(0, 10)} · {item.status}</SelectItem>)}
                </SelectGroup></SelectContent>
              </Select>
            </Field>

            {statement && (
              <>
                <div className='flex flex-wrap items-center justify-between gap-3 rounded-lg border p-4'>
                  <div>
                    <p className='font-medium'>{statement.statement_reference}</p>
                    <p className='text-muted-foreground text-xs'>{statement.period_start.slice(0, 10)} – {statement.period_end.slice(0, 10)} · Opening {amountText(statement.opening_balance)} · Closing {amountText(statement.closing_balance)}</p>
                  </div>
                  <Badge variant={statement.status === 'reconciled' ? 'secondary' : 'outline'}>{statement.status}</Badge>
                </div>
                <DataTable
                  data={statement.lines ?? []}
                  columns={[
                    { accessorKey: 'transaction_date', header: 'Date', cell: ({ row }) => row.original.transaction_date.slice(0, 10) },
                    {
                      id: 'description',
                      header: 'Reference / description',
                      cell: ({ row }) => (
                        <div>
                          <p>{row.original.description ?? '—'}</p>
                          <p className='text-muted-foreground text-xs'>{row.original.reference ?? ''}</p>
                        </div>
                      )
                    },
                    {
                      accessorKey: 'amount',
                      header: 'Amount',
                      cell: ({ row }) => <span className='font-mono tabular-nums'>{amountText(row.original.amount)}</span>
                    },
                    {
                      accessorKey: 'journal_entry_line_id',
                      header: 'Match',
                      cell: ({ row }) => (
                        <Badge variant={row.original.journal_entry_line_id ? 'secondary' : 'outline'}>
                          {row.original.journal_entry_line_id ? 'matched' : 'unmatched'}
                        </Badge>
                      )
                    },
                    {
                      id: 'ledger-line',
                      header: 'Ledger line',
                      cell: ({ row }) => {
                        const line = row.original
                        const candidates = candidatesForLine(line)

                        return line.journal_entry_line_id ? (
                          <span className='font-mono text-xs'>{line.journal_entry_line?.entry?.entry_number ?? `Line ${line.journal_entry_line_id}`}</span>
                        ) : (
                          <Select value={matchSelections[line.id] ?? ''} onValueChange={value => value && setMatchSelections(current => ({ ...current, [line.id]: value }))}>
                            <SelectTrigger className='w-full min-w-64'><SelectValue placeholder={candidates.length ? 'Choose exact amount/date match' : 'No exact ledger match'} /></SelectTrigger>
                            <SelectContent><SelectGroup>
                              {candidates.map(({ entry, journalLine }) => <SelectItem key={journalLine.id} value={String(journalLine.id)}>{entry.entry_number} · {entry.entry_date.slice(0, 10)} · {journalLine.description ?? entry.description}</SelectItem>)}
                            </SelectGroup></SelectContent>
                          </Select>
                        )
                      }
                    },
                    {
                      id: 'actions',
                      header: 'Action',
                      enableHiding: false,
                      cell: ({ row }) => !row.original.journal_entry_line_id && statement.status === 'imported'
                        ? <Button size='sm' variant='outline' onClick={() => void matchLine(row.original.id)} disabled={saving || !matchSelections[row.original.id]}>Match</Button>
                        : '—'
                    }
                  ]}
                  tableOptions={{ getRowId: line => String(line.id) }}
                  enableRowSelection={false}
                  emptyState='No statement transactions found.'
                  tableClassName='min-w-[840px]'
                  getHeaderCellProps={header => ({ className: header.column.id === 'amount' ? 'text-right' : undefined })}
                  getBodyCellProps={cell => ({ className: cell.column.id === 'amount' ? 'text-right' : undefined })}
                />
                {statement.status === 'imported' && (
                  <div className='flex flex-wrap items-center justify-between gap-3'>
                    <p className='text-muted-foreground text-xs'>Every transaction and every posted bank ledger line in the period must match. Opening plus transactions must equal closing.</p>
                    <Button onClick={() => void reconcile()} disabled={saving || !statement.lines?.length || statement.lines.some(line => !line.journal_entry_line_id)}>Reconcile statement</Button>
                  </div>
                )}
              </>
            )}
          </CardContent>
        </Card>
      )}
    </div>
  )
}

const amountText = (value: string | number) =>
  new Intl.NumberFormat('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value))

export default AccountingBankPanel
