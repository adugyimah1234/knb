'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import type { ColumnDef, PaginationState, RowSelectionState, Updater } from '@tanstack/react-table'
import { getCoreRowModel, useReactTable } from '@tanstack/react-table'
import { Award, Gift, History, LoaderCircle, Pencil, Plus, RefreshCw, Search, UserRound, Users } from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import CurrencyAmount from '@/components/shared/currency-amount'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Separator } from '@/components/ui/separator'
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet'
import { Skeleton } from '@/components/ui/skeleton'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import {
  adjustCustomerLoyalty,
  ApiError,
  clearAccessToken,
  createCustomer,
  getCustomer,
  getCustomerLoyalty,
  getCustomers,
  getLoyaltyProgram,
  updateCustomer,
  updateLoyaltyProgram,
  type CustomerRecord,
  type LoyaltyAccount,
  type LoyaltyProgram,
  type LoyaltyTransaction,
  type PaginatedData,
} from '@/lib/retail-api'

type CustomerDraft = {
  name: string
  phone: string
  email: string
  notes: string
}

type CustomerLoyaltyData = {
  account: (LoyaltyAccount & { customer: Pick<CustomerRecord, 'id' | 'name' | 'phone'> }) | null
  transactions: PaginatedData<LoyaltyTransaction> | []
}

const blankDraft = (): CustomerDraft => ({ name: '', phone: '', email: '', notes: '' })
const points = (value: string | number) => Number(value || 0).toLocaleString('en-GH', { maximumFractionDigits: 3 })
const transactionList = (value: CustomerLoyaltyData['transactions']) => (Array.isArray(value) ? [] : value.data)

const money = (amount: string, currency: string) => {
  return <CurrencyAmount amount={amount} currency={currency} />
}

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const CustomersPage = () => {
  const router = useRouter()
  const [tab, setTab] = useState('customers')
  const [customers, setCustomers] = useState<CustomerRecord[]>([])
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(25)
  const [rowSelection, setRowSelection] = useState<RowSelectionState>({})
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [refresh, setRefresh] = useState(0)
  const [busy, setBusy] = useState(false)

  const [customerDialogOpen, setCustomerDialogOpen] = useState(false)
  const [editingCustomer, setEditingCustomer] = useState<CustomerRecord | null>(null)
  const [customerDraft, setCustomerDraft] = useState<CustomerDraft>(blankDraft())
  const [selectedCustomer, setSelectedCustomer] = useState<CustomerRecord | null>(null)
  const [customerDetailOpen, setCustomerDetailOpen] = useState(false)
  const [loyaltyDetail, setLoyaltyDetail] = useState<CustomerLoyaltyData | null>(null)
  const [detailError, setDetailError] = useState<string | null>(null)
  const [loyaltyError, setLoyaltyError] = useState<string | null>(null)
  const [detailLoading, setDetailLoading] = useState(false)

  const [program, setProgram] = useState<LoyaltyProgram | null>(null)
  const [programDraft, setProgramDraft] = useState({ is_enabled: false, points_per_base_currency: '1', redemption_points_per_base_currency: '100' })
  const [programLoading, setProgramLoading] = useState(false)
  const [programError, setProgramError] = useState<string | null>(null)
  const [adjustDialogOpen, setAdjustDialogOpen] = useState(false)
  const [adjustPoints, setAdjustPoints] = useState('')
  const [adjustReason, setAdjustReason] = useState('')

  const handleError = useCallback((cause: unknown) => {
    if (cause instanceof ApiError && cause.status === 401) {
      clearAccessToken()
      router.replace('/pages/auth/login')

      return
    }

    setError(getErrorMessage(cause))
  }, [router])

  useEffect(() => {
    const timeout = window.setTimeout(() => {
      setSearch(searchInput.trim())
      setPage(1)
      setRowSelection({})
    }, 250)

    return () => window.clearTimeout(timeout)
  }, [searchInput])

  useEffect(() => {
    let active = true

    void (async () => {
      await Promise.resolve()
      if (!active) return
      setLoading(true)
      setError(null)

      try {
        const result = await getCustomers({ page, perPage, query: search })

        if (!active) return
        setCustomers(result.data)
        setLastPage(result.last_page)
        setTotal(result.total)
      } catch (cause) {
        if (active) handleError(cause)
      } finally {
        if (active) setLoading(false)
      }
    })()

    return () => {
      active = false
    }
  }, [handleError, page, perPage, refresh, search])

  useEffect(() => {
    if (tab !== 'program') return

    let active = true

    void (async () => {
      await Promise.resolve()
      if (!active) return
      setProgramLoading(true)
      setProgramError(null)

      try {
        const result = await getLoyaltyProgram()

        if (!active) return
        setProgram(result)
        setProgramDraft({
          is_enabled: result.is_enabled,
          points_per_base_currency: result.points_per_base_currency,
          redemption_points_per_base_currency: result.redemption_points_per_base_currency,
        })
      } catch (cause) {
        if (active) setProgramError(getErrorMessage(cause))
      } finally {
        if (active) setProgramLoading(false)
      }
    })()

    return () => {
      active = false
    }
  }, [tab, refresh])

  const openNewCustomer = () => {
    setEditingCustomer(null)
    setCustomerDraft(blankDraft())
    setCustomerDialogOpen(true)
  }

  const openEditCustomer = (customer: CustomerRecord) => {
    setEditingCustomer(customer)
    setCustomerDraft({
      name: customer.name,
      phone: customer.phone ?? '',
      email: customer.email ?? '',
      notes: customer.notes ?? '',
    })
    setCustomerDialogOpen(true)
  }

  const openCustomer = async (customer: CustomerRecord) => {
    setSelectedCustomer(customer)
    setCustomerDetailOpen(true)
    setDetailLoading(true)
    setDetailError(null)
    setLoyaltyError(null)
    setLoyaltyDetail(null)

    const [customerResult, loyaltyResult] = await Promise.allSettled([
      getCustomer(customer.id),
      getCustomerLoyalty(customer.id),
    ])

    if (customerResult.status === 'fulfilled') {
      setSelectedCustomer(customerResult.value)
    } else {
      setDetailError(getErrorMessage(customerResult.reason))
    }

    if (loyaltyResult.status === 'fulfilled') {
      setLoyaltyDetail(loyaltyResult.value)
    } else {
      setLoyaltyError(getErrorMessage(loyaltyResult.reason))
    }

    setDetailLoading(false)
  }

  const saveCustomer = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setBusy(true)

    try {
      const saved = editingCustomer
        ? await updateCustomer(editingCustomer.id, {
          name: customerDraft.name.trim(),
          phone: customerDraft.phone.trim() || null,
          email: customerDraft.email.trim() || null,
          notes: customerDraft.notes.trim() || null,
        })
        : await createCustomer({
          name: customerDraft.name.trim(),
          phone: customerDraft.phone.trim() || undefined,
          email: customerDraft.email.trim() || undefined,
          notes: customerDraft.notes.trim() || undefined,
        })

      setCustomerDialogOpen(false)
      setRefresh(value => value + 1)
      toast.success(editingCustomer ? 'Customer details updated.' : 'Customer added.')

      if (customerDetailOpen) {
        setSelectedCustomer(current => current ? { ...saved, sales: current.sales } : saved)
      }
    } catch (cause) {
      toast.error(getErrorMessage(cause))
    } finally {
      setBusy(false)
    }
  }

  const saveProgram = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setBusy(true)

    try {
      const saved = await updateLoyaltyProgram({
        is_enabled: programDraft.is_enabled,
        points_per_base_currency: programDraft.points_per_base_currency,
        redemption_points_per_base_currency: programDraft.redemption_points_per_base_currency,
      })

      setProgram(saved)
      toast.success('Loyalty program settings saved.')
    } catch (cause) {
      toast.error(getErrorMessage(cause))
    } finally {
      setBusy(false)
    }
  }

  const submitAdjustment = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!selectedCustomer) return
    setBusy(true)

    try {
      await adjustCustomerLoyalty(selectedCustomer.id, adjustPoints, adjustReason.trim())
      const account = await getCustomerLoyalty(selectedCustomer.id)

      setLoyaltyDetail(account)
      setAdjustDialogOpen(false)
      setAdjustPoints('')
      setAdjustReason('')
      toast.success('Points adjustment recorded.')
    } catch (cause) {
      toast.error(getErrorMessage(cause))
    } finally {
      setBusy(false)
    }
  }

  const changeTab = (next: string) => {
    setTab(next)
    if (next === 'program' && !program) setProgramError(null)
  }

  const customerColumns = useMemo<ColumnDef<CustomerRecord>[]>(
    () => [
      {
        accessorKey: 'name',
        header: 'Customer',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex items-center gap-3'>
            <span className='flex size-9 items-center justify-center rounded-full bg-muted'>
              <UserRound aria-hidden='true' />
            </span>
            <span className='font-medium'>{row.original.name}</span>
          </div>
        )
      },
      { accessorKey: 'phone', header: 'Phone', enableSorting: false, cell: ({ row }) => row.original.phone || '—' },
      { accessorKey: 'email', header: 'Email', enableSorting: false, cell: ({ row }) => row.original.email || '—' },
      {
        accessorKey: 'notes',
        header: 'Notes',
        enableSorting: false,
        cell: ({ row }) => (
          <span className='block max-w-56 truncate text-muted-foreground'>{row.original.notes || '—'}</span>
        )
      }
    ],
    []
  )

  const paginationState: PaginationState = { pageIndex: page - 1, pageSize: perPage }

  const handlePaginationChange = (updater: Updater<PaginationState>) => {
    const nextPagination = typeof updater === 'function' ? updater(paginationState) : updater

    if (nextPagination.pageSize !== perPage) {
      setPerPage(nextPagination.pageSize)
      setPage(1)
      setRowSelection({})
    } else if (nextPagination.pageIndex !== page - 1) {
      setPage(nextPagination.pageIndex + 1)
    }
  }

  // eslint-disable-next-line react-hooks/incompatible-library
  const customerTable = useReactTable({
    data: customers,
    columns: customerColumns,
    getCoreRowModel: getCoreRowModel(),
    getRowId: customer => String(customer.id),
    enableRowSelection: true,
    manualPagination: true,
    pageCount: lastPage,
    state: { pagination: paginationState, rowSelection },
    onPaginationChange: handlePaginationChange,
    onRowSelectionChange: setRowSelection
  })

  return (
    <div className='flex flex-col gap-6 pb-8'>
      <header className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <div className='mb-2 flex items-center gap-2 text-xs text-muted-foreground'>
            <span className='size-2 rounded-full bg-primary' />
            Store <span aria-hidden='true'>/</span> Customer relationships
          </div>
          <h1 className='font-heading text-3xl font-semibold tracking-tight' data-tour='customers-heading'>Customers & loyalty</h1>
          <p className='mt-1 text-sm text-muted-foreground'>Keep customer records accurate and manage rewards transparently.</p>
        </div>
        {tab === 'customers' && (
          <Button data-tour='customers-add' onClick={openNewCustomer}><Plus data-icon='inline-start' />Add customer</Button>
        )}
      </header>

      <Tabs value={tab} onValueChange={changeTab}>
        <TabsList>
          <TabsTrigger value='customers' data-tour='customers-tab'><Users data-icon='inline-start' />Customers</TabsTrigger>
          <TabsTrigger value='program' data-tour='customers-program-tab'><Award data-icon='inline-start' />Loyalty program</TabsTrigger>
        </TabsList>

        <TabsContent value='customers'>
          {error && <Alert variant='destructive'><AlertTitle>Customer register unavailable</AlertTitle><AlertDescription>{error}</AlertDescription></Alert>}
          <Card data-tour='customers-register'>
            <CardHeader className='gap-4 sm:flex-row sm:items-center sm:justify-between'>
              <div>
                <CardTitle>Customer register</CardTitle>
                <CardDescription>{total.toLocaleString()} active customer{total === 1 ? '' : 's'} · Search by name, phone or email.</CardDescription>
              </div>
              <div className='flex gap-2'>
                <div className='relative w-full sm:w-72'>
                  <Search className='absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground' />
                  <Input aria-label='Search customers' className='pl-9' placeholder='Search customers' value={searchInput} onChange={event => setSearchInput(event.target.value)} />
                </div>
                <Button aria-label='Refresh customer list' variant='outline' size='icon' onClick={() => setRefresh(value => value + 1)}><RefreshCw /></Button>
              </div>
            </CardHeader>
            <CardContent>
              <DataTableShell
                table={customerTable}
                loading={loading}
                emptyState={search ? 'No customers match your search.' : 'No customers have been added yet.'}
                rowCount={total}
                renderRowActions={row => (
                  <>
                    <DropdownMenuItem onClick={() => void openCustomer(row.original)}>View profile</DropdownMenuItem>
                    <DropdownMenuItem onClick={() => openEditCustomer(row.original)}>Edit customer</DropdownMenuItem>
                  </>
                )}
                pagination={{
                  pageIndex: page - 1,
                  pageCount: lastPage,
                  pageSize: perPage,
                  rowCount: total,
                  onPageChange: pageIndex => setPage(pageIndex + 1),
                  onPageSizeChange: nextPageSize => {
                    setPerPage(nextPageSize)
                    setPage(1)
                    setRowSelection({})
                  }
                }}
                pageSizeOptions={[10, 25, 50, 100]}
              />
            </CardContent>
          </Card>
        </TabsContent>

        <TabsContent value='program'>
          {programError && <Alert variant='destructive'><AlertTitle>Loyalty settings unavailable</AlertTitle><AlertDescription>{programError}</AlertDescription></Alert>}
          {programLoading && !program ? (
            <div className='grid gap-4 lg:grid-cols-[minmax(0,1.3fr)_minmax(280px,0.7fr)]'><Skeleton className='h-96 rounded-xl' /><Skeleton className='h-72 rounded-xl' /></div>
          ) : program ? (
            <div className='grid gap-4 lg:grid-cols-[minmax(0,1.3fr)_minmax(280px,0.7fr)]'>
              <Card data-tour='customers-program'>
                <CardHeader>
                  <CardTitle>Program rules</CardTitle>
                  <CardDescription>Points are earned from paid sales linked to a customer. Redemptions are applied at checkout.</CardDescription>
                </CardHeader>
                <CardContent>
                  <form onSubmit={event => void saveProgram(event)} className='flex flex-col gap-6'>
                    <FieldGroup>
                      <Field>
                        <FieldLabel>Program status</FieldLabel>
                        <div className='flex items-center justify-between rounded-lg border p-4'>
                          <div><p className='font-medium'>Loyalty rewards</p><p className='text-sm text-muted-foreground'>{programDraft.is_enabled ? 'Customers can earn and redeem points.' : 'Earning and redemption are paused.'}</p></div>
                          <Button type='button' variant={programDraft.is_enabled ? 'default' : 'outline'} onClick={() => setProgramDraft(current => ({ ...current, is_enabled: !current.is_enabled }))}>{programDraft.is_enabled ? 'Enabled' : 'Disabled'}</Button>
                        </div>
                      </Field>
                      <div className='grid gap-4 sm:grid-cols-2'>
                        <Field>
                          <FieldLabel htmlFor='points-earned'>Points earned per 1 base currency</FieldLabel>
                          <Input id='points-earned' type='number' min='0' max='1000000' step='0.001' required value={programDraft.points_per_base_currency} onChange={event => setProgramDraft(current => ({ ...current, points_per_base_currency: event.target.value }))} />
                          <FieldDescription>Applied to the paid sale total in the store&apos;s base currency.</FieldDescription>
                        </Field>
                        <Field>
                          <FieldLabel htmlFor='points-redeemed'>Points required per 1 base currency redeemed</FieldLabel>
                          <Input id='points-redeemed' type='number' min='0' max='1000000' step='0.001' required value={programDraft.redemption_points_per_base_currency} onChange={event => setProgramDraft(current => ({ ...current, redemption_points_per_base_currency: event.target.value }))} />
                          <FieldDescription>Set to zero to disable redemptions while retaining earning.</FieldDescription>
                        </Field>
                      </div>
                    </FieldGroup>
                    <div className='flex justify-end'><Button type='submit' disabled={busy}>{busy && <LoaderCircle className='animate-spin' data-icon='inline-start' />}Save program rules</Button></div>
                  </form>
                </CardContent>
              </Card>
              <Card className='h-fit'>
                <CardHeader><CardTitle className='flex items-center gap-2'><Gift />At a glance</CardTitle><CardDescription>Illustrative example using the current earning rule.</CardDescription></CardHeader>
                <CardContent className='flex flex-col gap-4'>
                  <div className='rounded-lg bg-muted/50 p-4'><p className='text-sm text-muted-foreground'>Spend 100 base currency</p><p className='mt-1 text-2xl font-semibold'>{points(Number(programDraft.points_per_base_currency) * 100)} points</p></div>
                  <Separator />
                  <p className='text-sm text-muted-foreground'>Points can only be redeemed against a sale when the program is enabled. Refunds reverse earned points, while refunded redemptions restore points.</p>
                  <Badge variant={programDraft.is_enabled ? 'secondary' : 'outline'} className='w-fit'>{programDraft.is_enabled ? 'Active' : 'Paused'}</Badge>
                </CardContent>
              </Card>
            </div>
          ) : !programError ? <Skeleton className='h-80 rounded-xl' /> : null}
        </TabsContent>
      </Tabs>

      <Dialog open={customerDialogOpen} onOpenChange={setCustomerDialogOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-xl'>
          <DialogHeader><DialogTitle>{editingCustomer ? 'Edit customer' : 'Add customer'}</DialogTitle><DialogDescription>Save contact details for receipts, order updates and rewards.</DialogDescription></DialogHeader>
          <form onSubmit={event => void saveCustomer(event)}>
            <FieldGroup className='grid gap-4 sm:grid-cols-2'>
              <Field className='sm:col-span-2'><FieldLabel htmlFor='customer-name'>Full name</FieldLabel><Input id='customer-name' required maxLength={255} value={customerDraft.name} onChange={event => setCustomerDraft(current => ({ ...current, name: event.target.value }))} /></Field>
              <Field><FieldLabel htmlFor='customer-phone'>Phone</FieldLabel><Input id='customer-phone' type='tel' maxLength={32} value={customerDraft.phone} onChange={event => setCustomerDraft(current => ({ ...current, phone: event.target.value }))} /></Field>
              <Field><FieldLabel htmlFor='customer-email'>Email</FieldLabel><Input id='customer-email' type='email' maxLength={255} value={customerDraft.email} onChange={event => setCustomerDraft(current => ({ ...current, email: event.target.value }))} /></Field>
              <Field className='sm:col-span-2'><FieldLabel htmlFor='customer-notes'>Notes</FieldLabel><Textarea id='customer-notes' maxLength={2000} value={customerDraft.notes} onChange={event => setCustomerDraft(current => ({ ...current, notes: event.target.value }))} /></Field>
            </FieldGroup>
            <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setCustomerDialogOpen(false)}>Cancel</Button><Button type='submit' disabled={busy}>{busy && <LoaderCircle className='animate-spin' data-icon='inline-start' />}{editingCustomer ? 'Save changes' : 'Add customer'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Sheet open={customerDetailOpen} onOpenChange={setCustomerDetailOpen}>
        <SheetContent className='w-full overflow-y-auto sm:max-w-xl'>
          <SheetHeader>
            <SheetTitle>{selectedCustomer?.name ?? 'Customer profile'}</SheetTitle>
            <SheetDescription>{selectedCustomer?.phone || selectedCustomer?.email || 'Customer account and recent activity'}</SheetDescription>
          </SheetHeader>
          <div className='flex flex-col gap-5 px-4 pb-6'>
            {detailError && <Alert variant='destructive'><AlertDescription>{detailError}</AlertDescription></Alert>}
            {detailLoading && <Skeleton className='h-40 rounded-xl' />}
            {!detailLoading && selectedCustomer && (
              <>
                <Card>
                  <CardHeader className='flex-row items-start justify-between'>
                    <div><CardTitle className='text-base'>Contact details</CardTitle><CardDescription>Customer since {selectedCustomer.created_at ? new Date(selectedCustomer.created_at).toLocaleDateString('en-GH') : '—'}</CardDescription></div>
                    <Button size='sm' variant='outline' onClick={() => openEditCustomer(selectedCustomer)}><Pencil data-icon='inline-start' />Edit</Button>
                  </CardHeader>
                  <CardContent className='grid gap-3 text-sm sm:grid-cols-2'>
                    <div><p className='text-muted-foreground'>Phone</p><p className='font-medium'>{selectedCustomer.phone || 'Not provided'}</p></div>
                    <div><p className='text-muted-foreground'>Email</p><p className='font-medium'>{selectedCustomer.email || 'Not provided'}</p></div>
                    {selectedCustomer.notes && <div className='sm:col-span-2'><p className='text-muted-foreground'>Notes</p><p className='font-medium'>{selectedCustomer.notes}</p></div>}
                  </CardContent>
                </Card>
                <Card>
                  <CardHeader className='flex-row items-start justify-between'>
                    <div><CardTitle className='flex items-center gap-2 text-base'><Award />Loyalty balance</CardTitle><CardDescription>Points activity is available to authorized staff.</CardDescription></div>
                    {loyaltyDetail && <Button size='sm' variant='outline' onClick={() => setAdjustDialogOpen(true)}>Adjust points</Button>}
                  </CardHeader>
                  <CardContent>
                    {loyaltyError ? <Alert variant='destructive'><AlertDescription>{loyaltyError}</AlertDescription></Alert> : loyaltyDetail ? (
                      <>
                        <div className='grid grid-cols-2 gap-3'>
                          <div className='rounded-lg bg-muted/50 p-4'><p className='text-sm text-muted-foreground'>Available</p><p className='mt-1 text-2xl font-semibold'>{points(loyaltyDetail.account?.points_balance ?? 0)}</p><p className='text-xs text-muted-foreground'>points</p></div>
                          <div className='rounded-lg bg-muted/50 p-4'><p className='text-sm text-muted-foreground'>Lifetime earned</p><p className='mt-1 text-2xl font-semibold'>{points(loyaltyDetail.account?.lifetime_points ?? 0)}</p><p className='text-xs text-muted-foreground'>points</p></div>
                        </div>
                        <div className='mt-5 flex items-center gap-2 text-sm text-muted-foreground'><History />Recent points activity</div>
                        <div className='mt-3 flex flex-col gap-3'>
                          {transactionList(loyaltyDetail.transactions).slice(0, 8).map(transaction => (
                            <div key={transaction.id} className='flex items-start justify-between gap-3 text-sm'>
                              <div><p className='font-medium'>{transaction.description}</p><p className='text-xs text-muted-foreground'>{new Date(transaction.created_at).toLocaleString('en-GH')}{transaction.sale ? ` · ${transaction.sale.sale_number}` : ''}</p></div>
                              <Badge variant={Number(transaction.points) >= 0 ? 'secondary' : 'outline'}>{Number(transaction.points) > 0 ? '+' : ''}{points(transaction.points)}</Badge>
                            </div>
                          ))}
                          {!transactionList(loyaltyDetail.transactions).length && <p className='text-sm text-muted-foreground'>No loyalty activity yet.</p>}
                        </div>
                      </>
                    ) : !detailLoading ? <p className='text-sm text-muted-foreground'>Loading account…</p> : null}
                  </CardContent>
                </Card>
                <Card>
                  <CardHeader><CardTitle className='text-base'>Recent sales</CardTitle><CardDescription>Latest 10 sales linked to this customer.</CardDescription></CardHeader>
                  <CardContent className='flex flex-col gap-3'>
                    {selectedCustomer.sales?.map(recentSale => (
                      <div key={recentSale.id} className='flex items-center justify-between gap-3 text-sm'><div><p className='font-medium'>{recentSale.sale_number}</p><p className='text-xs text-muted-foreground'>{new Date(recentSale.created_at).toLocaleDateString('en-GH')} · {recentSale.status}</p></div><p className='font-medium'>{money(recentSale.total, recentSale.currency)}</p></div>
                    ))}
                    {!selectedCustomer.sales?.length && <p className='text-sm text-muted-foreground'>No linked sales yet.</p>}
                  </CardContent>
                </Card>
              </>
            )}
          </div>
        </SheetContent>
      </Sheet>

      <Dialog open={adjustDialogOpen} onOpenChange={setAdjustDialogOpen}>
        <DialogContent>
          <DialogHeader><DialogTitle>Adjust loyalty points</DialogTitle><DialogDescription>Record a signed adjustment and the reason. Adjustments cannot take the balance below zero.</DialogDescription></DialogHeader>
          <form onSubmit={event => void submitAdjustment(event)}>
            <FieldGroup>
              <Field><FieldLabel htmlFor='adjust-points'>Points to add or remove</FieldLabel><Input id='adjust-points' type='number' step='0.001' min='-999999999.999' max='999999999.999' required value={adjustPoints} onChange={event => setAdjustPoints(event.target.value)} /><FieldDescription>Use a positive number to add points or a negative number to remove them.</FieldDescription></Field>
              <Field><FieldLabel htmlFor='adjust-reason'>Reason</FieldLabel><Textarea id='adjust-reason' required maxLength={500} value={adjustReason} onChange={event => setAdjustReason(event.target.value)} /></Field>
            </FieldGroup>
            <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setAdjustDialogOpen(false)}>Cancel</Button><Button type='submit' disabled={busy || Number(adjustPoints) === 0}>{busy && <LoaderCircle className='animate-spin' data-icon='inline-start' />}Record adjustment</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  )
}

export default CustomersPage
