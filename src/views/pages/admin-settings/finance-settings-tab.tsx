'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import type { ColumnDef } from '@tanstack/react-table'
import { getCoreRowModel, getPaginationRowModel, useReactTable } from '@tanstack/react-table'
import { CircleDollarSign, LoaderCircle, Plus, ReceiptText, RefreshCw } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DataTableShell } from '@/components/shared/data-table-shell'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import {
  createAdminCurrency,
  createAdminTaxRate,
  createCurrencyRate,
  getAdminCurrencies,
  getAdminTaxRates,
  getCurrencyRates,
  setBaseCurrency,
  updateAdminCurrency,
  updateAdminTaxRate,
  type CurrencyRecord,
  type ExchangeRateRecord,
  type TaxRatePayload,
  type TaxRateRecord,
} from '@/lib/admin-settings-api'

type TaxDraft = TaxRatePayload
type CurrencyDraft = { code: string; name: string; symbol: string }

const blankTax = (): TaxDraft => ({
  name: '',
  code: '',
  rate: '',
  is_compound: false,
  position: 0,
  is_active: true,
})

const blankCurrency = (): CurrencyDraft => ({ code: '', name: '', symbol: '' })

const localDateTimeValue = () => {
  const now = new Date()

  return new Date(now.getTime() - now.getTimezoneOffset() * 60_000).toISOString().slice(0, 16)
}

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const FinanceSettingsTab = () => {
  const [currencies, setCurrencies] = useState<CurrencyRecord[]>([])
  const [taxRates, setTaxRates] = useState<TaxRateRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [updatingTaxId, setUpdatingTaxId] = useState<number | null>(null)
  const [updatingCurrencyId, setUpdatingCurrencyId] = useState<number | null>(null)

  const [isTaxDialogOpen, setIsTaxDialogOpen] = useState(false)
  const [editingTax, setEditingTax] = useState<TaxRateRecord | null>(null)
  const [taxDraft, setTaxDraft] = useState<TaxDraft>(blankTax)
  const [taxError, setTaxError] = useState<string | null>(null)

  const [isCurrencyDialogOpen, setIsCurrencyDialogOpen] = useState(false)
  const [editingCurrency, setEditingCurrency] = useState<CurrencyRecord | null>(null)
  const [currencyDraft, setCurrencyDraft] = useState<CurrencyDraft>(blankCurrency)
  const [currencyError, setCurrencyError] = useState<string | null>(null)

  const [isRatesDialogOpen, setIsRatesDialogOpen] = useState(false)
  const [rateCurrency, setRateCurrency] = useState<CurrencyRecord | null>(null)
  const [rates, setRates] = useState<ExchangeRateRecord[]>([])
  const [rateValue, setRateValue] = useState('')
  const [effectiveAt, setEffectiveAt] = useState(localDateTimeValue)
  const [rateError, setRateError] = useState<string | null>(null)
  const [isRatesLoading, setIsRatesLoading] = useState(false)

  const loadData = useCallback(async () => {
    try {
      const [currencyResponse, taxResponse] = await Promise.all([getAdminCurrencies(), getAdminTaxRates()])

      setCurrencies(currencyResponse)
      setTaxRates(taxResponse)
      setLoadError(null)
    } catch (error) {
      setLoadError(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }, [])

  const refreshData = useCallback(async () => {
    setIsLoading(true)
    setLoadError(null)
    await loadData()
  }, [loadData])

  useEffect(() => {
    // Load asynchronously on mount; state updates follow the API responses.

    void loadData()
  }, [loadData])

  const openNewTax = () => {
    setEditingTax(null)
    setTaxDraft(blankTax())
    setTaxError(null)
    setIsTaxDialogOpen(true)
  }

  const openEditTax = (taxRate: TaxRateRecord) => {
    setEditingTax(taxRate)
    setTaxDraft({
      name: taxRate.name,
      code: taxRate.code,
      rate: taxRate.rate,
      is_compound: taxRate.is_compound,
      position: taxRate.position,
      is_active: taxRate.is_active,
    })
    setTaxError(null)
    setIsTaxDialogOpen(true)
  }

  const saveTax = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setTaxError(null)
    setIsSaving(true)

    try {
      const payload = {
        ...taxDraft,
        name: taxDraft.name.trim(),
        code: taxDraft.code.trim().toUpperCase(),
        rate: Number(taxDraft.rate).toFixed(3),
      }

      if (editingTax) {
        await updateAdminTaxRate(editingTax.id, payload)
      } else {
        await createAdminTaxRate(payload)
      }

      toast.success(editingTax ? 'Tax rate updated.' : 'Tax rate created.')
      setIsTaxDialogOpen(false)
      await loadData()
    } catch (error) {
      setTaxError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const toggleTaxActive = useCallback(async (taxRate: TaxRateRecord, isActive: boolean) => {
    setUpdatingTaxId(taxRate.id)

    try {
      await updateAdminTaxRate(taxRate.id, { is_active: isActive })
      toast.success(`${taxRate.name} ${isActive ? 'enabled' : 'disabled'}.`)
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setUpdatingTaxId(null)
    }
  }, [loadData])

  const openNewCurrency = () => {
    setEditingCurrency(null)
    setCurrencyDraft(blankCurrency())
    setCurrencyError(null)
    setIsCurrencyDialogOpen(true)
  }

  const openEditCurrency = (currency: CurrencyRecord) => {
    setEditingCurrency(currency)
    setCurrencyDraft({ code: currency.code, name: currency.name, symbol: currency.symbol })
    setCurrencyError(null)
    setIsCurrencyDialogOpen(true)
  }

  const saveCurrency = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setCurrencyError(null)
    setIsSaving(true)

    try {
      if (editingCurrency) {
        await updateAdminCurrency(editingCurrency.id, {
          name: currencyDraft.name.trim(),
          symbol: currencyDraft.symbol.trim(),
        })
      } else {
        await createAdminCurrency({
          code: currencyDraft.code.trim().toUpperCase(),
          name: currencyDraft.name.trim(),
          symbol: currencyDraft.symbol.trim(),
          decimal_places: 2,
        })
      }

      toast.success(editingCurrency ? 'Currency updated.' : 'Currency added.')
      setIsCurrencyDialogOpen(false)
      await loadData()
    } catch (error) {
      setCurrencyError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const toggleCurrencyActive = async (currency: CurrencyRecord, isActive: boolean) => {
    setUpdatingCurrencyId(currency.id)

    try {
      await updateAdminCurrency(currency.id, { is_active: isActive })
      toast.success(`${currency.code} ${isActive ? 'enabled' : 'disabled'}.`)
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setUpdatingCurrencyId(null)
    }
  }

  const changeBaseCurrency = async (currency: CurrencyRecord) => {
    const confirmed = window.confirm(
      `Set ${currency.code} as the base currency? The backend blocks this after financial records exist.`
    )

    if (!confirmed) return

    try {
      await setBaseCurrency(currency.code)
      toast.success(`${currency.code} is now the base currency.`)
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    }
  }

  const loadRates = async (currency: CurrencyRecord) => {
    setIsRatesLoading(true)
    setRateError(null)

    try {
      const response = await getCurrencyRates(currency.id)

      setRates(response.data)
    } catch (error) {
      setRateError(getErrorMessage(error))
    } finally {
      setIsRatesLoading(false)
    }
  }

  const openRates = async (currency: CurrencyRecord) => {
    setRateCurrency(currency)
    setRateValue('')
    setEffectiveAt(localDateTimeValue())
    setRateError(null)
    setRates([])
    setIsRatesDialogOpen(true)
    await loadRates(currency)
  }

  const saveRate = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!rateCurrency) return
    setRateError(null)
    setIsSaving(true)

    try {
      await createCurrencyRate(rateCurrency.id, rateValue, new Date(effectiveAt).toISOString())
      toast.success(`Exchange rate saved for ${rateCurrency.code}.`)
      setRateValue('')
      setEffectiveAt(localDateTimeValue())
      await loadRates(rateCurrency)
      await loadData()
    } catch (error) {
      setRateError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const taxColumns = useMemo<ColumnDef<TaxRateRecord>[]>(
    () => [
      { accessorKey: 'name', header: 'Tax component', enableSorting: false, cell: ({ row }) => <div><div className='font-medium'>{row.original.name}</div><div className='text-muted-foreground text-xs'>{row.original.code} - order {row.original.position}</div></div> },
      { accessorKey: 'rate', header: 'Rate', enableSorting: false, cell: ({ row }) => `${Number(row.original.rate).toFixed(3)}%` },
      { accessorKey: 'is_compound', header: 'Mode', enableSorting: false, cell: ({ row }) => <Badge variant={row.original.is_compound ? 'secondary' : 'outline'}>{row.original.is_compound ? 'Compound' : 'Standard'}</Badge> },
      {
        accessorKey: 'is_active',
        header: 'Active',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex items-center gap-2'>
            <Switch
              aria-label={`${row.original.is_active ? 'Disable' : 'Enable'} ${row.original.name}`}
              checked={row.original.is_active}
              disabled={updatingTaxId === row.original.id}
              onCheckedChange={checked => void toggleTaxActive(row.original, Boolean(checked))}
            />
            <Badge variant={row.original.is_active ? 'default' : 'outline'}>{row.original.is_active ? 'Active' : 'Inactive'}</Badge>
          </div>
        )
      }
    ],
    [toggleTaxActive, updatingTaxId]
  )

  const currencyColumns = useMemo<ColumnDef<CurrencyRecord>[]>(
    () => [
      { accessorKey: 'code', header: 'Currency', enableSorting: false, cell: ({ row }) => <div><div className='font-medium'>{row.original.code} - {row.original.symbol}</div><div className='text-muted-foreground text-xs'>{row.original.name}</div></div> },
      { accessorKey: 'exchange_rate', header: 'Current rate', enableSorting: false, cell: ({ row }) => row.original.is_base ? '1.00000000 (base)' : Number(row.original.exchange_rate).toFixed(4) },
      { accessorKey: 'is_active', header: 'Status', enableSorting: false, cell: ({ row }) => <div className='flex flex-wrap gap-1'>{row.original.is_base && <Badge variant='secondary'>Base</Badge>}<Badge variant={row.original.is_active ? 'default' : 'outline'}>{row.original.is_active ? 'Active' : 'Inactive'}</Badge></div> }
    ],
    []
  )

  const rateColumns = useMemo<ColumnDef<ExchangeRateRecord>[]>(
    () => [
      { accessorKey: 'effective_at', header: 'Effective', enableSorting: false, cell: ({ row }) => new Date(row.original.effective_at).toLocaleString() },
      { accessorKey: 'rate_to_base', header: 'Rate', enableSorting: false, cell: ({ row }) => Number(row.original.rate_to_base).toFixed(8) },
      { accessorKey: 'source', header: 'Source', enableSorting: false, cell: ({ row }) => <Badge variant='outline'>{row.original.source}</Badge> }
    ],
    []
  )

  // eslint-disable-next-line react-hooks/incompatible-library
  const taxTable = useReactTable({ data: taxRates, columns: taxColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: row => String(row.id) })

  const currencyTable = useReactTable({ data: currencies, columns: currencyColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: row => String(row.id) })

  const rateTable = useReactTable({ data: rates, columns: rateColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: row => String(row.id) })

  if (isLoading) {
    return (
      <div className='grid gap-4 xl:grid-cols-2'>
        <Skeleton className='h-96 w-full' />
        <Skeleton className='h-96 w-full' />
      </div>
    )
  }

  if (loadError) {
    return (
      <Alert variant='destructive'>
        <AlertTitle>Tax and currency settings could not load</AlertTitle>
        <AlertDescription className='flex flex-col gap-3'>
          <span>{loadError}</span>
          <Button className='w-fit' onClick={() => void refreshData()}>
            Retry
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  return (
    <>
      <div className='grid items-start gap-5 xl:grid-cols-2'>
        <Card data-tour='settings-tax'>
          <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <CardTitle>Tax rates</CardTitle>
              <CardDescription className='mt-1'>Configure tax components used by product records and receipts.</CardDescription>
            </div>
            <Button onClick={openNewTax}>
              <Plus data-icon='inline-start' />
              Add tax rate
            </Button>
          </CardHeader>
          <CardContent className='flex flex-col gap-4'>
            <Alert>
              <ReceiptText />
              <AlertTitle>Confirm tax rules before applying them</AlertTitle>
              <AlertDescription>
                Validate current rates and compound order with the business accountant or GRA. A tax rate is applied to
                a sale only when assigned to its products.
              </AlertDescription>
            </Alert>
            <DataTableShell
              table={taxTable}
              rowCount={taxRates.length}
              emptyState='No tax rates configured.'
              renderRowActions={row => <DropdownMenuItem onClick={() => openEditTax(row.original)}>Edit tax rate</DropdownMenuItem>}
            />
            </CardContent>
        </Card>

        <Card>
          <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <CardTitle>Currency & exchange rates</CardTitle>
              <CardDescription className='mt-1'>
                Maintain the base ledger currency and effective-dated manual conversion rates.
              </CardDescription>
            </div>
            <Button onClick={openNewCurrency}>
              <Plus data-icon='inline-start' />
              Add currency
            </Button>
          </CardHeader>
          <CardContent className='flex flex-col gap-4'>
            <Alert>
              <CircleDollarSign />
              <AlertTitle>Base currency is a one-time setup choice</AlertTitle>
              <AlertDescription>
                Changing it is blocked once financial activity exists. Exchange rates are stored as dated records and
                new transactions use the latest effective rate.
              </AlertDescription>
            </Alert>
            <DataTableShell
              table={currencyTable}
              rowCount={currencies.length}
              emptyState='No currencies configured.'
              renderRowActions={row => (
                <>
                  {!row.original.is_base && <DropdownMenuItem onClick={() => void changeBaseCurrency(row.original)}>Set as base currency</DropdownMenuItem>}
                  {!row.original.is_base && <DropdownMenuItem onClick={() => void openRates(row.original)}>View rate history</DropdownMenuItem>}
                  <DropdownMenuItem onClick={() => openEditCurrency(row.original)}>Edit currency</DropdownMenuItem>
                  <DropdownMenuItem
                    disabled={row.original.is_base || updatingCurrencyId === row.original.id}
                    onClick={() => void toggleCurrencyActive(row.original, !row.original.is_active)}
                  >
                    {row.original.is_active ? 'Disable currency' : 'Enable currency'}
                  </DropdownMenuItem>
                </>
              )}
            />
            </CardContent>
        </Card>
      </div>

      <Dialog
        open={isTaxDialogOpen}
        onOpenChange={open => {
          if (!isSaving) setIsTaxDialogOpen(open)
        }}
      >
        <DialogContent className='sm:max-w-xl'>
          <DialogHeader>
            <DialogTitle>{editingTax ? 'Edit tax rate' : 'Add tax rate'}</DialogTitle>
            <DialogDescription>Enter the confirmed rate and its calculation order. Do not assume legal rates.</DialogDescription>
          </DialogHeader>
          <form onSubmit={saveTax}>
            <FieldGroup className='gap-4'>
              {taxError && (
                <Alert variant='destructive'>
                  <AlertTitle>Tax rate was not saved</AlertTitle>
                  <AlertDescription>{taxError}</AlertDescription>
                </Alert>
              )}
              <div className='grid gap-4 sm:grid-cols-2'>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='tax-name'>Tax name</FieldLabel>
                  <Input id='tax-name' value={taxDraft.name} onChange={event => setTaxDraft({ ...taxDraft, name: event.target.value })} required />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='tax-code'>Tax code</FieldLabel>
                  <Input
                    id='tax-code'
                    value={taxDraft.code}
                    onChange={event => setTaxDraft({ ...taxDraft, code: event.target.value.toUpperCase() })}
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='tax-rate'>Rate (%)</FieldLabel>
                  <Input
                    id='tax-rate'
                    type='number'
                    min='0'
                    max='100'
                    step='0.001'
                    value={taxDraft.rate}
                    onChange={event => setTaxDraft({ ...taxDraft, rate: event.target.value })}
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='tax-position'>Calculation order</FieldLabel>
                  <Input
                    id='tax-position'
                    type='number'
                    min='0'
                    max='1000'
                    step='1'
                    value={taxDraft.position}
                    onChange={event => setTaxDraft({ ...taxDraft, position: Number(event.target.value) })}
                    required
                  />
                </Field>
              </div>
              <div className='flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between'>
                <div>
                  <div className='font-medium'>Compound tax</div>
                  <p className='text-muted-foreground text-sm'>Calculate this component after earlier tax components.</p>
                </div>
                <Switch
                  aria-label='Compound tax'
                  checked={taxDraft.is_compound}
                  onCheckedChange={checked => setTaxDraft({ ...taxDraft, is_compound: Boolean(checked) })}
                />
              </div>
              <div className='flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between'>
                <div>
                  <div className='font-medium'>Tax active</div>
                  <p className='text-muted-foreground text-sm'>Active rates can be assigned to sellable products.</p>
                </div>
                <Switch
                  aria-label='Tax rate active'
                  checked={taxDraft.is_active}
                  onCheckedChange={checked => setTaxDraft({ ...taxDraft, is_active: Boolean(checked) })}
                />
              </div>
            </FieldGroup>
            <DialogFooter className='mt-6'>
              <Button type='button' variant='outline' onClick={() => setIsTaxDialogOpen(false)} disabled={isSaving}>
                Cancel
              </Button>
              <Button type='submit' disabled={isSaving}>
                {isSaving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                {isSaving ? 'Saving...' : editingTax ? 'Save tax rate' : 'Create tax rate'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog
        open={isCurrencyDialogOpen}
        onOpenChange={open => {
          if (!isSaving) setIsCurrencyDialogOpen(open)
        }}
      >
        <DialogContent className='sm:max-w-xl'>
          <DialogHeader>
            <DialogTitle>{editingCurrency ? `Edit ${editingCurrency.code}` : 'Add currency'}</DialogTitle>
            <DialogDescription>
              {editingCurrency ? 'Currency code cannot be changed after creation.' : 'Rates are entered separately after adding a currency.'}
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={saveCurrency}>
            <FieldGroup className='gap-4'>
              {currencyError && (
                <Alert variant='destructive'>
                  <AlertTitle>Currency was not saved</AlertTitle>
                  <AlertDescription>{currencyError}</AlertDescription>
                </Alert>
              )}
              <div className='grid gap-4 sm:grid-cols-2'>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='currency-code'>Currency code</FieldLabel>
                  <Input
                    id='currency-code'
                    value={currencyDraft.code}
                    maxLength={3}
                    disabled={Boolean(editingCurrency)}
                    onChange={event => setCurrencyDraft({ ...currencyDraft, code: event.target.value.toUpperCase() })}
                    required
                  />
                  <FieldDescription>Three-letter ISO code, such as GHS or USD.</FieldDescription>
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='currency-name'>Currency name</FieldLabel>
                  <Input
                    id='currency-name'
                    value={currencyDraft.name}
                    onChange={event => setCurrencyDraft({ ...currencyDraft, name: event.target.value })}
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='currency-symbol'>Symbol</FieldLabel>
                  <Input
                    id='currency-symbol'
                    value={currencyDraft.symbol}
                    onChange={event => setCurrencyDraft({ ...currencyDraft, symbol: event.target.value })}
                    required
                  />
                </Field>
                {!editingCurrency && (
                  <Field className='gap-2'>
                    <FieldLabel>Decimal places</FieldLabel>
                    <Input value='2' readOnly />
                  </Field>
                )}
              </div>
            </FieldGroup>
            <DialogFooter className='mt-6'>
              <Button type='button' variant='outline' onClick={() => setIsCurrencyDialogOpen(false)} disabled={isSaving}>
                Cancel
              </Button>
              <Button type='submit' disabled={isSaving}>
                {isSaving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                {isSaving ? 'Saving...' : editingCurrency ? 'Save currency' : 'Add currency'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog
        open={isRatesDialogOpen}
        onOpenChange={open => {
          if (!isSaving) setIsRatesDialogOpen(open)
        }}
      >
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>{rateCurrency?.code} exchange rates</DialogTitle>
            <DialogDescription>
              Record the number of base-currency units equal to one {rateCurrency?.code}. Rates cannot be future dated.
            </DialogDescription>
          </DialogHeader>
          <div className='flex flex-col gap-4'>
            {rateError && (
              <Alert variant='destructive'>
                <AlertTitle>Rate operation failed</AlertTitle>
                <AlertDescription>{rateError}</AlertDescription>
              </Alert>
            )}
            <Card className='shadow-none'>
              <CardHeader className='pb-3'>
                <CardTitle className='text-base'>Add effective rate</CardTitle>
              </CardHeader>
              <CardContent>
                <form onSubmit={saveRate} className='flex flex-col gap-4'>
                  <FieldGroup className='gap-4 sm:grid sm:grid-cols-2'>
                    <Field className='gap-2'>
                      <FieldLabel htmlFor='exchange-rate'>Rate to base currency</FieldLabel>
                      <Input
                        id='exchange-rate'
                        type='number'
                        min='0.00000001'
                        step='0.00000001'
                        value={rateValue}
                        onChange={event => setRateValue(event.target.value)}
                        required
                      />
                    </Field>
                    <Field className='gap-2'>
                      <FieldLabel htmlFor='exchange-effective-at'>Effective date and time</FieldLabel>
                      <Input
                        id='exchange-effective-at'
                        type='datetime-local'
                        max={localDateTimeValue()}
                        value={effectiveAt}
                        onChange={event => setEffectiveAt(event.target.value)}
                        required
                      />
                    </Field>
                  </FieldGroup>
                  <Button type='submit' className='self-end' disabled={isSaving || !rateCurrency}>
                    {isSaving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                    {isSaving ? 'Saving rate...' : 'Save exchange rate'}
                  </Button>
                </form>
              </CardContent>
            </Card>
            <div className='flex items-center justify-between'>
              <div>
                <h3 className='font-medium'>Rate history</h3>
                <p className='text-muted-foreground text-xs'>Most recent 50 records</p>
              </div>
              {rateCurrency && (
                <Button variant='ghost' size='sm' onClick={() => void loadRates(rateCurrency)} disabled={isRatesLoading}>
                  <RefreshCw data-icon='inline-start' />
                  Refresh
                </Button>
              )}
            </div>
            <DataTableShell
              table={rateTable}
              loading={isRatesLoading}
              rowCount={rates.length}
              enableRowSelection={false}
              emptyState='No exchange-rate history found.'
              pageSizeOptions={[10, 20, 50]}
            />
          </div>
        </DialogContent>
      </Dialog>
    </>
  )
}

export default FinanceSettingsTab
