'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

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
import { DataTable } from '@/components/shared/data-table-shell'
import {
  approveFixedAsset,
  approveSupplierDebitNote,
  approveSupplierBill,
  createFixedAsset,
  createSupplierDebitNote,
  createSupplierBill,
  disposeFixedAsset,
  getCurrencies,
  getFixedAssetDepreciationRuns,
  getFixedAssets,
  getPayablesAging,
  getSupplierBills,
  runFixedAssetDepreciation,
  settleSupplierBill,
  type CurrencyRecord,
  type FixedAsset,
  type FixedAssetDepreciationRun,
  type LedgerAccount,
  type PayablesAging,
  type SupplierBill
} from '@/lib/accounting-api'
import { getPurchaseOrder, getPurchaseOrders, type PurchaseOrderRecord } from '@/lib/purchasing-api'

type Props = {
  accounts: LedgerAccount[]
  onAuthError: (error: unknown) => boolean
  onRefresh: () => void
}

type ReceiptLine = {
  id: number
  product: string
  quantity: string
  quantityToBill: string
}

const localDate = (date: Date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')

  return `${year}-${month}-${day}`
}

const amount = (value: string | number) =>
  new Intl.NumberFormat('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value))

const AccountingOperationsPanel = ({ accounts, onAuthError, onRefresh }: Props) => {
  const today = localDate(new Date())
  const [bills, setBills] = useState<SupplierBill[]>([])
  const [aging, setAging] = useState<PayablesAging | null>(null)
  const [assets, setAssets] = useState<FixedAsset[]>([])
  const [depreciationRuns, setDepreciationRuns] = useState<FixedAssetDepreciationRun[]>([])
  const [eligibleOrders, setEligibleOrders] = useState<PurchaseOrderRecord[]>([])
  const [currencies, setCurrencies] = useState<CurrencyRecord[]>([])
  const [selectedOrderId, setSelectedOrderId] = useState('')
  const [receiptLines, setReceiptLines] = useState<ReceiptLine[]>([])
  const [supplierInvoiceNumber, setSupplierInvoiceNumber] = useState('')
  const [billDate, setBillDate] = useState(today)
  const [billDueDate, setBillDueDate] = useState(today)
  const [billTax, setBillTax] = useState('0.00')
  const [paymentAccountId, setPaymentAccountId] = useState('')

  const [paymentMethod, setPaymentMethod] = useState<'bank_transfer' | 'cash' | 'mobile_money' | 'card' | 'other'>(
    'bank_transfer'
  )

  const [debitNoteBill, setDebitNoteBill] = useState<SupplierBill | null>(null)
  const [debitNoteDraft, setDebitNoteDraft] = useState({ reference: '', amount: '', date: today, reason: '', accountId: '' })
  const [disposalAsset, setDisposalAsset] = useState<FixedAsset | null>(null)

  const [disposalDraft, setDisposalDraft] = useState({
    disposedOn: today,
    proceeds: '0.00',
    proceedsAccountId: '',
    gainAccountId: '',
    lossAccountId: ''
  })

  const [fixedAssetDraft, setFixedAssetDraft] = useState({
    name: '',
    category: '',
    acquisitionDate: today,
    cost: '',
    residualValue: '0.00',
    usefulLifeMonths: '60',
    assetAccountId: '',
    accumulatedAccountId: '',
    expenseAccountId: '',
    fundingAccountId: ''
  })

  const [depreciationDate, setDepreciationDate] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [reloadKey, setReloadKey] = useState(0)

  const activeAccounts = useMemo(() => accounts.filter(account => account.is_active), [accounts])
  const baseCurrency = currencies.find(currency => currency.is_base)?.code ?? 'GHS'
  const assetAccounts = activeAccounts.filter(account => account.type === 'asset' && account.currency === baseCurrency)
  const expenseAccounts = activeAccounts.filter(account => account.type === 'expense' && account.currency === baseCurrency)

  const depreciationDateIsMonthEnd = depreciationDate !== '' && (() => {
    const date = new Date(`${depreciationDate}T00:00:00`)

    return new Date(date.getFullYear(), date.getMonth() + 1, 0).getDate() === date.getDate()
  })()

  const loadOperations = useCallback(async () => {
    setLoading(true)
    setError(null)

    const [receivedOrdersResult, partialOrdersResult] = await Promise.allSettled([
      getPurchaseOrders(1, 'received'),
      getPurchaseOrders(1, 'partially_received')
    ])

    const [billResult, agingResult, assetsResult, runsResult, currenciesResult] = await Promise.allSettled([
      getSupplierBills(),
      getPayablesAging(),
      getFixedAssets(),
      getFixedAssetDepreciationRuns(),
      getCurrencies()
    ])

    const failures: string[] = []

    if (billResult.status === 'fulfilled') setBills(billResult.value.data)
    else failures.push(billResult.reason instanceof Error ? billResult.reason.message : 'Supplier bills could not be loaded.')

    if (agingResult.status === 'fulfilled') setAging(agingResult.value)
    else failures.push(agingResult.reason instanceof Error ? agingResult.reason.message : 'Payables aging could not be loaded.')

    if (assetsResult.status === 'fulfilled') setAssets(assetsResult.value.data)
    else failures.push(assetsResult.reason instanceof Error ? assetsResult.reason.message : 'Fixed assets could not be loaded.')

    if (runsResult.status === 'fulfilled') setDepreciationRuns(runsResult.value.data)
    else failures.push(runsResult.reason instanceof Error ? runsResult.reason.message : 'Depreciation history could not be loaded.')

    if (currenciesResult.status === 'fulfilled') setCurrencies(currenciesResult.value)
    else failures.push(currenciesResult.reason instanceof Error ? currenciesResult.reason.message : 'Currencies could not be loaded.')

    const operationsResults = [billResult, agingResult, assetsResult, runsResult, currenciesResult]

    const authError =
      operationsResults.some(result => result.status === 'rejected' && onAuthError(result.reason)) ||
      [receivedOrdersResult, partialOrdersResult].some(
        result => result.status === 'rejected' && onAuthError(result.reason)
      )

    if (!authError) {
      if (receivedOrdersResult.status === 'fulfilled' && partialOrdersResult.status === 'fulfilled') {
        setEligibleOrders(
          [...receivedOrdersResult.value.data, ...partialOrdersResult.value.data].filter(
            order => order.status === 'received' || order.status === 'partially_received'
          )
        )
      } else {
        const orderFailure = [receivedOrdersResult, partialOrdersResult].find(result => result.status === 'rejected')

        failures.push(
          orderFailure?.status === 'rejected' && orderFailure.reason instanceof Error
            ? orderFailure.reason.message
            : 'Eligible purchase orders could not be loaded.'
        )
      }

      if (failures.length) setError(failures.join(' '))
    }

    setLoading(false)
  }, [onAuthError])

  useEffect(() => {
    void Promise.resolve().then(loadOperations)
  }, [loadOperations, reloadKey])

  const refresh = () => {
    setReloadKey(current => current + 1)
    onRefresh()
  }

  const loadOrderLines = async (value: string) => {
    setSelectedOrderId(value)
    setReceiptLines([])
    if (!value) return

    setSaving(true)

    try {
      const order = await getPurchaseOrder(Number(value))

      const lines = (order.receipts ?? []).flatMap(receipt =>
        receipt.items.map(item => ({
          id: item.id,
          product: `${item.product?.name ?? 'Received product'} · ${receipt.receipt_number}`,
          quantity: item.quantity,
          quantityToBill: ''
        }))
      )

      setReceiptLines(lines)
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Received order details could not be loaded.')
    } finally {
      setSaving(false)
    }
  }

  const submitBill = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    const order = eligibleOrders.find(item => item.id === Number(selectedOrderId))

    const lines = receiptLines
      .filter(line => Number(line.quantityToBill) > 0)
      .map(line => ({ purchase_receipt_item_id: line.id, quantity: line.quantityToBill }))

    if (!order || !supplierInvoiceNumber.trim() || !lines.length) {
      setError('Choose a received order, enter the supplier invoice number, and add at least one received quantity.')

      return
    }

    if (billDueDate < billDate) {
      setError('The due date cannot be earlier than the bill date.')

      return
    }

    setSaving(true)
    setError(null)

    try {
      await createSupplierBill({
        supplier_id: order.supplier_id,
        purchase_order_id: order.id,
        supplier_invoice_number: supplierInvoiceNumber.trim(),
        bill_date: billDate,
        due_date: billDueDate,
        tax_total: billTax,
        lines
      })
      toast.success('Supplier bill draft created. A different user must approve it.')
      setSupplierInvoiceNumber('')
      setBillTax('0.00')
      setReceiptLines(current => current.map(line => ({ ...line, quantityToBill: '' })))
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Supplier bill could not be created.')
    } finally {
      setSaving(false)
    }
  }

  const approveBill = async (bill: SupplierBill) => {
    if (!window.confirm(`Approve supplier bill ${bill.bill_number}? This posts the payable accounting event.`)) return

    setSaving(true)

    try {
      await approveSupplierBill(bill.id)
      toast.success(`${bill.bill_number} approved.`)
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Supplier bill could not be approved.')
    } finally {
      setSaving(false)
    }
  }

  const settleBill = async (bill: SupplierBill) => {
    if (!paymentAccountId) {
      setError('Select a cash-equivalent or linked bank ledger account before settling a bill.')

      return
    }

    if (!window.confirm(`Settle the full outstanding balance of ${bill.currency_code} ${amount(bill.amount_due)} for ${bill.bill_number}?`)) return

    setSaving(true)
    setError(null)

    try {
      await settleSupplierBill(bill.id, {
        settled_on: today,
        method: paymentMethod,
        amount: bill.amount_due,
        ledger_account_id: Number(paymentAccountId)
      })
      toast.success(`${bill.bill_number} settlement recorded.`)
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Supplier bill could not be settled.')
    } finally {
      setSaving(false)
    }
  }

  const submitDebitNote = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!debitNoteBill || !debitNoteDraft.accountId) return

    setSaving(true)
    setError(null)

    try {
      await createSupplierDebitNote(debitNoteBill.id, {
        supplier_reference: debitNoteDraft.reference.trim(),
        counter_account_id: Number(debitNoteDraft.accountId),
        issued_on: debitNoteDraft.date,
        amount: debitNoteDraft.amount,
        reason: debitNoteDraft.reason.trim()
      })
      toast.success('Debit note draft created. A different user must approve it.')
      setDebitNoteBill(null)
      setDebitNoteDraft({ reference: '', amount: '', date: today, reason: '', accountId: '' })
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Debit note could not be created.')
    } finally {
      setSaving(false)
    }
  }

  const approveDebitNote = async (bill: SupplierBill, debitNoteId: number) => {
    if (!window.confirm(`Approve this debit note for ${bill.bill_number}? The adjustment will be posted to accounting.`)) return

    setSaving(true)
    setError(null)

    try {
      await approveSupplierDebitNote(bill.id, debitNoteId)
      toast.success('Supplier debit note approved.')
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Debit note could not be approved.')
    } finally {
      setSaving(false)
    }
  }

  const submitFixedAsset = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSaving(true)
    setError(null)

    try {
      await createFixedAsset({
        name: fixedAssetDraft.name.trim(),
        ...(fixedAssetDraft.category.trim() ? { category: fixedAssetDraft.category.trim() } : {}),
        acquisition_date: fixedAssetDraft.acquisitionDate,
        cost: fixedAssetDraft.cost,
        residual_value: fixedAssetDraft.residualValue,
        useful_life_months: Number(fixedAssetDraft.usefulLifeMonths),
        depreciation_method: 'straight_line',
        currency_code: baseCurrency,
        fixed_asset_account_id: Number(fixedAssetDraft.assetAccountId),
        accumulated_depreciation_account_id: Number(fixedAssetDraft.accumulatedAccountId),
        depreciation_expense_account_id: Number(fixedAssetDraft.expenseAccountId),
        funding_account_id: Number(fixedAssetDraft.fundingAccountId)
      })
      toast.success('Fixed asset draft registered. A different user must approve it.')
      setFixedAssetDraft(current => ({ ...current, name: '', category: '', cost: '', residualValue: '0.00' }))
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Fixed asset could not be registered.')
    } finally {
      setSaving(false)
    }
  }

  const approveAsset = async (asset: FixedAsset) => {
    if (!window.confirm(`Approve ${asset.asset_number} · ${asset.name}? The acquisition journal will be posted.`)) return

    setSaving(true)

    try {
      await approveFixedAsset(asset.id)
      toast.success(`${asset.asset_number} approved.`)
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Fixed asset could not be approved.')
    } finally {
      setSaving(false)
    }
  }

  const submitAssetDisposal = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!disposalAsset) return

    setSaving(true)
    setError(null)

    try {
      await disposeFixedAsset(disposalAsset.id, {
        disposed_on: disposalDraft.disposedOn,
        proceeds: disposalDraft.proceeds,
        proceeds_account_id: Number(disposalDraft.proceedsAccountId),
        gain_account_id: Number(disposalDraft.gainAccountId),
        loss_account_id: Number(disposalDraft.lossAccountId)
      })
      toast.success(`${disposalAsset.asset_number} disposed and posted.`)
      setDisposalAsset(null)
      setDisposalDraft({ disposedOn: today, proceeds: '0.00', proceedsAccountId: '', gainAccountId: '', lossAccountId: '' })
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Asset disposal could not be posted.')
    } finally {
      setSaving(false)
    }
  }

  const submitDepreciation = async () => {
    if (!depreciationDateIsMonthEnd) {
      setError('Choose the final calendar day of a month for the depreciation run.')

      return
    }

    if (!window.confirm(`Post fixed asset depreciation through ${depreciationDate}?`)) return

    setSaving(true)
    setError(null)

    try {
      const run = await runFixedAssetDepreciation(depreciationDate)

      toast.success(`Depreciation posted${run.journal_entry?.entry_number ? ` in ${run.journal_entry.entry_number}` : ''}.`)
      refresh()
    } catch (requestError) {
      if (!onAuthError(requestError)) setError(requestError instanceof Error ? requestError.message : 'Depreciation could not be posted.')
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
          <CardTitle>Accounts payable</CardTitle>
          <CardDescription>Create supplier bills from goods received, approve them independently, record settlements, and monitor due balances.</CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-5'>
          <form onSubmit={submitBill} className='flex flex-col gap-4 rounded-lg border p-4'>
            <h3 className='font-medium'>Create bill from a goods receipt</h3>
            <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-4'>
              <Field>
                <FieldLabel>Received purchase order</FieldLabel>
                <Select value={selectedOrderId} onValueChange={value => value && void loadOrderLines(value)}>
                  <SelectTrigger className='w-full'>
                    <SelectValue placeholder='Choose received order' />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      {eligibleOrders.map(order => (
                        <SelectItem key={order.id} value={String(order.id)}>
                          {order.order_number} · {order.supplier?.name ?? `Supplier ${order.supplier_id}`}
                        </SelectItem>
                      ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel htmlFor='supplier-invoice-number'>Supplier invoice number</FieldLabel>
                <Input
                  id='supplier-invoice-number'
                  value={supplierInvoiceNumber}
                  onChange={event => setSupplierInvoiceNumber(event.target.value)}
                  maxLength={128}
                  required
                />
              </Field>
              <Field>
                <FieldLabel htmlFor='supplier-bill-date'>Bill date</FieldLabel>
                <Input id='supplier-bill-date' type='date' max={today} value={billDate} onChange={event => setBillDate(event.target.value)} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='supplier-bill-due'>Due date</FieldLabel>
                <Input id='supplier-bill-due' type='date' min={billDate} value={billDueDate} onChange={event => setBillDueDate(event.target.value)} required />
              </Field>
            </FieldGroup>
            {receiptLines.length > 0 && (
              <div>
                <DataTable
                  data={receiptLines}
                  columns={[
                    { accessorKey: 'product', header: 'Received item' },
                    { accessorKey: 'quantity', header: 'Received quantity' },
                    {
                      accessorKey: 'quantityToBill',
                      header: 'Bill quantity',
                      cell: ({ row }) => (
                        <Input
                          aria-label={`Quantity to bill for ${row.original.product}`}
                          type='number'
                          min='0.001'
                          max={row.original.quantity}
                          step='0.001'
                          value={row.original.quantityToBill}
                          onChange={event =>
                            setReceiptLines(current =>
                              current.map(item => (item.id === row.original.id ? { ...item, quantityToBill: event.target.value } : item))
                            )
                          }
                        />
                      )
                    }
                  ]}
                  tableOptions={{ getRowId: line => String(line.id) }}
                  enableRowSelection={false}
                  emptyState='No received items.'
                />
                <p className='text-muted-foreground mt-2 text-xs'>The API rejects quantities already billed on another non-void invoice.</p>
              </div>
            )}
            <FieldGroup className='grid gap-4 sm:grid-cols-[minmax(160px,240px)_auto] sm:items-end'>
              <Field>
                <FieldLabel htmlFor='supplier-bill-tax'>Purchase tax total</FieldLabel>
                <Input id='supplier-bill-tax' type='number' min='0' step='0.01' value={billTax} onChange={event => setBillTax(event.target.value)} />
              </Field>
              <Button type='submit' disabled={saving || !eligibleOrders.length}>Save bill draft</Button>
            </FieldGroup>
          </form>

          <FieldGroup className='grid gap-4 sm:grid-cols-[minmax(240px,400px)_1fr] sm:items-end'>
            <Field>
              <FieldLabel>Payment account for settlements</FieldLabel>
              <Select value={paymentAccountId} onValueChange={value => value && setPaymentAccountId(value)}>
                <SelectTrigger className='w-full'>
                  <SelectValue placeholder='Choose a ledger asset account' />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    {activeAccounts.filter(account => account.type === 'asset').map(account => (
                      <SelectItem key={account.id} value={String(account.id)}>
                        {account.code} · {account.name} · {account.currency}
                      </SelectItem>
                    ))}
                  </SelectGroup>
                </SelectContent>
              </Select>
            </Field>
            <Field>
              <FieldLabel>Settlement method</FieldLabel>
              <Select value={paymentMethod} onValueChange={value => value && setPaymentMethod(value as typeof paymentMethod)}>
                <SelectTrigger className='w-full'>
                  <SelectValue />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    <SelectItem value='bank_transfer'>Bank transfer</SelectItem>
                    <SelectItem value='cash'>Cash</SelectItem>
                    <SelectItem value='mobile_money'>Mobile money</SelectItem>
                    <SelectItem value='card'>Card</SelectItem>
                    <SelectItem value='other'>Other</SelectItem>
                  </SelectGroup>
                </SelectContent>
              </Select>
              <p className='text-muted-foreground text-xs'>Account must be a cash equivalent or active linked bank ledger in the bill currency.</p>
            </Field>
          </FieldGroup>

          {aging && (
            <div className='grid gap-3 sm:grid-cols-2 xl:grid-cols-5'>
              {aging.totals.map(total => (
                <div key={total.currency_code} className='rounded-lg border p-3 sm:col-span-2 xl:col-span-5'>
                  <p className='font-medium'>Outstanding payables · {total.currency_code} · As of {aging.as_of}</p>
                  <div className='mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5'>
                    {[
                      ['Current', total.current],
                      ['1–30 days', total.days_1_30],
                      ['31–60 days', total.days_31_60],
                      ['61–90 days', total.days_61_90],
                      ['Over 90 days', total.days_over_90]
                    ].map(([label, value]) => (
                      <div key={label}>
                        <p className='text-muted-foreground text-xs'>{label}</p>
                        <p className='font-mono tabular-nums'>{amount(value)}</p>
                      </div>
                    ))}
                  </div>
                </div>
              ))}
              {!aging.totals.length && (
                <p className='text-muted-foreground text-sm'>No outstanding payables.</p>
              )}
            </div>
          )}

          <DataTable
            data={bills}
            columns={[
              {
                accessorKey: 'bill_number',
                header: 'Bill',
                cell: ({ row }) => (
                  <div>
                    <p className='font-medium'>{row.original.bill_number}</p>
                    <p className='text-muted-foreground text-xs'>Invoice {row.original.supplier_invoice_number}</p>
                  </div>
                )
              },
              { id: 'supplier', header: 'Supplier', accessorFn: bill => bill.supplier?.name ?? `Supplier ${bill.supplier_id}` },
              { accessorKey: 'due_date', header: 'Due', cell: ({ row }) => row.original.due_date.slice(0, 10) },
              {
                accessorKey: 'status',
                header: 'Status',
                cell: ({ row }) => <Badge variant={row.original.status === 'draft' ? 'outline' : row.original.status === 'paid' || row.original.status === 'settled' ? 'secondary' : 'default'}>{row.original.status}</Badge>
              },
              {
                accessorKey: 'amount_due',
                header: 'Outstanding',
                cell: ({ row }) => <span className='font-mono tabular-nums'>{row.original.currency_code} {amount(row.original.amount_due)}</span>
              },
              {
                id: 'actions',
                header: 'Action',
                enableHiding: false,
                cell: ({ row }) => {
                  const bill = row.original

                  return (
                    <div className='flex min-w-44 flex-col items-start gap-2'>
                      {bill.status === 'draft' ? (
                        <Button size='sm' variant='outline' onClick={() => void approveBill(bill)} disabled={saving}>Approve</Button>
                      ) : ['approved', 'partially_paid'].includes(bill.status) ? (
                        <>
                          <Button size='sm' variant='outline' onClick={() => void settleBill(bill)} disabled={saving || Number(bill.amount_due) <= 0}>Settle balance</Button>
                          <Button
                            size='sm'
                            variant='ghost'
                            onClick={() => {
                              setDebitNoteBill(bill)
                              setDebitNoteDraft({ reference: '', amount: '', date: today, reason: '', accountId: '' })
                            }}
                            disabled={saving}
                          >
                            New debit note
                          </Button>
                        </>
                      ) : '—'}
                      {bill.debit_notes?.map(note => (
                        <div key={note.id} className='flex items-center gap-2'>
                          <Badge variant={note.status === 'approved' ? 'secondary' : 'outline'}>{note.debit_note_number} · {note.status}</Badge>
                          {note.status === 'draft' && (
                            <Button size='sm' variant='ghost' onClick={() => void approveDebitNote(bill, note.id)} disabled={saving}>Approve note</Button>
                          )}
                        </div>
                      ))}
                    </div>
                  )
                }
              }
            ]}
            tableOptions={{ getRowId: bill => String(bill.id) }}
            loading={loading}
            enableRowSelection={false}
            emptyState='No supplier bills recorded yet.'
            tableClassName='min-w-[840px]'
            getHeaderCellProps={header => ({ className: header.column.id === 'amount_due' ? 'text-right' : undefined })}
            getBodyCellProps={cell => ({ className: cell.column.id === 'amount_due' ? 'text-right' : undefined })}
          />
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Fixed assets & depreciation</CardTitle>
          <CardDescription>Register acquisitions as drafts, require a second person to approve, and post monthly depreciation to an open period.</CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-5'>
          <form onSubmit={submitFixedAsset} className='flex flex-col gap-4 rounded-lg border p-4'>
            <h3 className='font-medium'>Register an asset · {baseCurrency}</h3>
            <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-4'>
              <Field>
                <FieldLabel htmlFor='asset-name'>Asset name</FieldLabel>
                <Input id='asset-name' value={fixedAssetDraft.name} onChange={event => setFixedAssetDraft(current => ({ ...current, name: event.target.value }))} maxLength={255} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='asset-category'>Category</FieldLabel>
                <Input id='asset-category' value={fixedAssetDraft.category} onChange={event => setFixedAssetDraft(current => ({ ...current, category: event.target.value }))} maxLength={100} />
              </Field>
              <Field>
                <FieldLabel htmlFor='asset-date'>Acquisition date</FieldLabel>
                <Input id='asset-date' type='date' max={today} value={fixedAssetDraft.acquisitionDate} onChange={event => setFixedAssetDraft(current => ({ ...current, acquisitionDate: event.target.value }))} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='asset-cost'>Acquisition cost</FieldLabel>
                <Input id='asset-cost' type='number' min='0.01' step='0.01' value={fixedAssetDraft.cost} onChange={event => setFixedAssetDraft(current => ({ ...current, cost: event.target.value }))} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='asset-residual'>Residual value</FieldLabel>
                <Input id='asset-residual' type='number' min='0' step='0.01' value={fixedAssetDraft.residualValue} onChange={event => setFixedAssetDraft(current => ({ ...current, residualValue: event.target.value }))} required />
              </Field>
              <Field>
                <FieldLabel htmlFor='asset-life'>Useful life · months</FieldLabel>
                <Input id='asset-life' type='number' min='1' max='1200' step='1' value={fixedAssetDraft.usefulLifeMonths} onChange={event => setFixedAssetDraft(current => ({ ...current, usefulLifeMonths: event.target.value }))} required />
              </Field>
              <Field>
                <FieldLabel>Fixed asset account</FieldLabel>
                <AccountSelect accounts={assetAccounts} value={fixedAssetDraft.assetAccountId} placeholder='Select asset account' onChange={value => setFixedAssetDraft(current => ({ ...current, assetAccountId: value }))} />
              </Field>
              <Field>
                <FieldLabel>Accumulated depreciation</FieldLabel>
                <AccountSelect accounts={assetAccounts} value={fixedAssetDraft.accumulatedAccountId} placeholder='Select contra-asset' onChange={value => setFixedAssetDraft(current => ({ ...current, accumulatedAccountId: value }))} />
              </Field>
              <Field>
                <FieldLabel>Depreciation expense</FieldLabel>
                <AccountSelect accounts={expenseAccounts} value={fixedAssetDraft.expenseAccountId} placeholder='Select expense account' onChange={value => setFixedAssetDraft(current => ({ ...current, expenseAccountId: value }))} />
              </Field>
              <Field>
                <FieldLabel>Funding account</FieldLabel>
                <AccountSelect accounts={activeAccounts.filter(account => account.currency === baseCurrency && (account.type === 'asset' || account.type === 'liability'))} value={fixedAssetDraft.fundingAccountId} placeholder='Select funding account' onChange={value => setFixedAssetDraft(current => ({ ...current, fundingAccountId: value }))} />
              </Field>
            </FieldGroup>
            <Button type='submit' disabled={saving || !fixedAssetDraft.assetAccountId || !fixedAssetDraft.accumulatedAccountId || !fixedAssetDraft.expenseAccountId || !fixedAssetDraft.fundingAccountId}>Save asset draft</Button>
          </form>

          <FieldGroup className='grid gap-4 sm:grid-cols-[minmax(180px,260px)_auto] sm:items-end'>
            <Field>
              <FieldLabel htmlFor='depreciation-period-end'>Depreciation month end</FieldLabel>
              <Input id='depreciation-period-end' type='date' max={today} value={depreciationDate} onChange={event => setDepreciationDate(event.target.value)} />
            </Field>
            <Button onClick={() => void submitDepreciation()} disabled={saving || !depreciationDateIsMonthEnd}>Post depreciation</Button>
          </FieldGroup>
          <DataTable
            data={assets}
            columns={[
              {
                accessorKey: 'name',
                header: 'Asset',
                cell: ({ row }) => (
                  <div>
                    <p className='font-medium'>{row.original.name}</p>
                    <p className='font-mono text-xs text-muted-foreground'>{row.original.asset_number}</p>
                  </div>
                )
              },
              { accessorKey: 'acquisition_date', header: 'Acquired', cell: ({ row }) => row.original.acquisition_date.slice(0, 10) },
              { accessorKey: 'cost', header: 'Cost', cell: ({ row }) => <span className='font-mono tabular-nums'>{row.original.currency_code} {amount(row.original.cost)}</span> },
              { accessorKey: 'accumulated_depreciation', header: 'Accumulated depreciation', cell: ({ row }) => <span className='font-mono tabular-nums'>{amount(row.original.accumulated_depreciation)}</span> },
              { accessorKey: 'status', header: 'Status', cell: ({ row }) => <Badge variant={row.original.status === 'active' ? 'default' : row.original.status === 'disposed' ? 'secondary' : 'outline'}>{row.original.status}</Badge> },
              {
                id: 'actions',
                header: 'Action',
                enableHiding: false,
                cell: ({ row }) => row.original.status === 'draft' ? (
                  <Button size='sm' variant='outline' onClick={() => void approveAsset(row.original)} disabled={saving}>Approve</Button>
                ) : row.original.status === 'active' ? (
                  <Button
                    size='sm'
                    variant='outline'
                    onClick={() => {
                      setDisposalAsset(row.original)
                      setDisposalDraft({
                        disposedOn: today,
                        proceeds: '0.00',
                        proceedsAccountId: '',
                        gainAccountId: '',
                        lossAccountId: ''
                      })
                    }}
                    disabled={saving}
                  >
                    Dispose
                  </Button>
                ) : '—'
              }
            ]}
            tableOptions={{ getRowId: asset => String(asset.id) }}
            loading={loading}
            enableRowSelection={false}
            emptyState='No fixed assets registered yet.'
            tableClassName='min-w-[760px]'
            getHeaderCellProps={header => ({ className: ['cost', 'accumulated_depreciation'].includes(header.column.id) ? 'text-right' : undefined })}
            getBodyCellProps={cell => ({ className: ['cost', 'accumulated_depreciation'].includes(cell.column.id) ? 'text-right' : undefined })}
          />
          <DataTable
            data={depreciationRuns}
            columns={[
              { accessorKey: 'period_end', header: 'Depreciation period', cell: ({ row }) => row.original.period_end.slice(0, 10) },
              { accessorKey: 'status', header: 'Status', cell: ({ row }) => <Badge variant='secondary'>{row.original.status}</Badge> },
              { id: 'journal', header: 'Journal', accessorFn: run => run.journal_entry?.entry_number ?? '—' },
              { accessorKey: 'items_count', header: 'Assets' }
            ]}
            tableOptions={{ getRowId: run => String(run.id) }}
            loading={loading}
            enableRowSelection={false}
            emptyState='No depreciation runs yet.'
            getHeaderCellProps={header => ({ className: header.column.id === 'items_count' ? 'text-right' : undefined })}
            getBodyCellProps={cell => ({ className: cell.column.id === 'items_count' ? 'text-right' : undefined })}
          />
        </CardContent>
      </Card>

      <Dialog
        open={debitNoteBill !== null}
        onOpenChange={open => {
          if (!open) setDebitNoteBill(null)
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Create supplier debit note</DialogTitle>
            <DialogDescription>
              {debitNoteBill
                ? `Credit against ${debitNoteBill.bill_number}. A different user must approve the draft.`
                : 'Record a supplier credit.'}
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={submitDebitNote} className='flex flex-col gap-4'>
            <FieldGroup>
              <Field>
                <FieldLabel htmlFor='debit-note-reference'>Supplier reference</FieldLabel>
                <Input
                  id='debit-note-reference'
                  value={debitNoteDraft.reference}
                  onChange={event => setDebitNoteDraft(current => ({ ...current, reference: event.target.value }))}
                  maxLength={128}
                  required
                />
              </Field>
              <Field>
                <FieldLabel>Counter account · {debitNoteBill?.currency_code}</FieldLabel>
                <AccountSelect
                  accounts={activeAccounts.filter(account => account.currency === debitNoteBill?.currency_code)}
                  value={debitNoteDraft.accountId}
                  placeholder='Choose expense or stock account'
                  onChange={value => setDebitNoteDraft(current => ({ ...current, accountId: value }))}
                />
              </Field>
              <Field>
                <FieldLabel htmlFor='debit-note-date'>Issued date</FieldLabel>
                <Input
                  id='debit-note-date'
                  type='date'
                  max={today}
                  value={debitNoteDraft.date}
                  onChange={event => setDebitNoteDraft(current => ({ ...current, date: event.target.value }))}
                  required
                />
              </Field>
              <Field>
                <FieldLabel htmlFor='debit-note-amount'>Amount · max {debitNoteBill?.currency_code} {debitNoteBill ? amount(debitNoteBill.amount_due) : ''}</FieldLabel>
                <Input
                  id='debit-note-amount'
                  type='number'
                  min='0.01'
                  max={debitNoteBill?.amount_due}
                  step='0.01'
                  value={debitNoteDraft.amount}
                  onChange={event => setDebitNoteDraft(current => ({ ...current, amount: event.target.value }))}
                  required
                />
              </Field>
              <Field>
                <FieldLabel htmlFor='debit-note-reason'>Reason</FieldLabel>
                <Input
                  id='debit-note-reason'
                  value={debitNoteDraft.reason}
                  onChange={event => setDebitNoteDraft(current => ({ ...current, reason: event.target.value }))}
                  maxLength={2000}
                  required
                />
              </Field>
            </FieldGroup>
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setDebitNoteBill(null)}>Cancel</Button>
              <Button type='submit' disabled={saving || !debitNoteDraft.accountId}>Save draft</Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog
        open={disposalAsset !== null}
        onOpenChange={open => {
          if (!open) setDisposalAsset(null)
        }}
      >
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Dispose fixed asset</DialogTitle>
            <DialogDescription>
              {disposalAsset
                ? `${disposalAsset.asset_number} · ${disposalAsset.name} (${disposalAsset.currency_code}). The disposal journal is posted immediately in an open period.`
                : 'Record asset disposal.'}
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={submitAssetDisposal} className='flex flex-col gap-4'>
            <FieldGroup>
              <Field>
                <FieldLabel htmlFor='asset-disposed-on'>Disposal date</FieldLabel>
                <Input
                  id='asset-disposed-on'
                  type='date'
                  max={today}
                  value={disposalDraft.disposedOn}
                  onChange={event => setDisposalDraft(current => ({ ...current, disposedOn: event.target.value }))}
                  required
                />
              </Field>
              <Field>
                <FieldLabel htmlFor='asset-disposal-proceeds'>Proceeds · {disposalAsset?.currency_code}</FieldLabel>
                <Input
                  id='asset-disposal-proceeds'
                  type='number'
                  min='0'
                  step='0.01'
                  value={disposalDraft.proceeds}
                  onChange={event => setDisposalDraft(current => ({ ...current, proceeds: event.target.value }))}
                  required
                />
              </Field>
              <Field>
                <FieldLabel>Proceeds asset account</FieldLabel>
                <AccountSelect
                  accounts={activeAccounts.filter(
                    account =>
                      account.type === 'asset' &&
                      account.currency === disposalAsset?.currency_code &&
                      account.id !== disposalAsset?.fixed_asset_account_id &&
                      account.id !== disposalAsset?.accumulated_depreciation_account_id
                  )}
                  value={disposalDraft.proceedsAccountId}
                  placeholder='Choose cash or receivable'
                  onChange={value => setDisposalDraft(current => ({ ...current, proceedsAccountId: value }))}
                />
              </Field>
              <Field>
                <FieldLabel>Gain account</FieldLabel>
                <AccountSelect
                  accounts={activeAccounts.filter(account => account.type === 'income' && account.currency === disposalAsset?.currency_code)}
                  value={disposalDraft.gainAccountId}
                  placeholder='Choose income account'
                  onChange={value => setDisposalDraft(current => ({ ...current, gainAccountId: value }))}
                />
              </Field>
              <Field>
                <FieldLabel>Loss account</FieldLabel>
                <AccountSelect
                  accounts={activeAccounts.filter(account => account.type === 'expense' && account.currency === disposalAsset?.currency_code)}
                  value={disposalDraft.lossAccountId}
                  placeholder='Choose expense account'
                  onChange={value => setDisposalDraft(current => ({ ...current, lossAccountId: value }))}
                />
              </Field>
            </FieldGroup>
            <DialogFooter>
              <Button type='button' variant='outline' onClick={() => setDisposalAsset(null)}>Cancel</Button>
              <Button
                type='submit'
                disabled={
                  saving ||
                  !disposalDraft.proceedsAccountId ||
                  !disposalDraft.gainAccountId ||
                  !disposalDraft.lossAccountId
                }
              >
                Post disposal
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  )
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
            {account.code} · {account.name} · {account.currency}
          </SelectItem>
        ))}
      </SelectGroup>
    </SelectContent>
  </Select>
)

export default AccountingOperationsPanel
