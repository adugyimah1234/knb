'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import {
  AlertCircle,
  CalendarDays,
  ChartNoAxesCombined,
  CircleDollarSign,
  Clock3,
  LoaderCircle,
  Package,
  RefreshCw,
  ReceiptText,
  TriangleAlert
} from 'lucide-react'
import { useRouter } from 'next/navigation'
import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { ChartContainer, ChartTooltip, ChartTooltipContent, type ChartConfig } from '@/components/ui/chart'
import ReportsAssistant from '@/views/pages/reports/reports-assistant'
import { Field, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import ProductImage from '@/components/product-image'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import {
  ApiError,
  clearAccessToken,
  getAccessToken,
  getInventoryReport,
  getSalesReport,
  type InventoryReport,
  type SalesReport
} from '@/lib/retail-api'

const revenueConfig = {
  revenue: {
    label: 'Revenue',
    color: 'var(--primary)'
  }
} satisfies ChartConfig

const toDateInput = (date: Date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')

  return `${year}-${month}-${day}`
}

const initialDateRange = () => {
  const today = new Date()
  const monthStart = new Date(today.getFullYear(), today.getMonth(), 1)

  return {
    from: toDateInput(monthStart),
    to: toDateInput(today)
  }
}

const formatAmount = (value: number) =>
  new Intl.NumberFormat('en-GH', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2
  }).format(value)

const formatDate = (value: string) => {
  const date = new Date(`${value}T00:00:00`)

  return Number.isNaN(date.getTime())
    ? 'Unknown date'
    : new Intl.DateTimeFormat('en-GH', {
        day: 'numeric',
        month: 'short',
        year: 'numeric'
      }).format(date)
}

const formatQuantity = (value: string | number) =>
  new Intl.NumberFormat('en-GH', { maximumFractionDigits: 3 }).format(Number(value))

const ReportsPage = () => {
  const router = useRouter()
  const [range, setRange] = useState(initialDateRange)
  const [appliedRange, setAppliedRange] = useState(initialDateRange)
  const [sales, setSales] = useState<SalesReport | null>(null)
  const [inventory, setInventory] = useState<InventoryReport | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [dateError, setDateError] = useState<string | null>(null)
  const [reloadKey, setReloadKey] = useState(0)

  const refresh = useCallback(() => {
    setError(null)
    setLoading(true)
    setReloadKey(current => current + 1)
  }, [])

  useEffect(() => {
    let active = true

    if (!getAccessToken()) {
      router.replace('/pages/auth/login')

      return () => {
        active = false
      }
    }

    Promise.all([getSalesReport(appliedRange.from, appliedRange.to), getInventoryReport()])
      .then(([salesReport, inventoryReport]) => {
        if (!active) return

        setSales(salesReport)
        setInventory(inventoryReport)
      })
      .catch((requestError: unknown) => {
        if (!active) return

        if (requestError instanceof ApiError && requestError.status === 401) {
          clearAccessToken()
          router.replace('/pages/auth/login')

          return
        }

        setError(requestError instanceof Error ? requestError.message : 'Unable to load reports.')
      })
      .finally(() => {
        if (active) setLoading(false)
      })

    return () => {
      active = false
    }
  }, [appliedRange.from, appliedRange.to, reloadKey, router])

  const chartData = useMemo(() => [...(sales?.top_products ?? [])].reverse(), [sales?.top_products])

  const updateRange = (key: 'from' | 'to', value: string) => {
    setRange(current => ({ ...current, [key]: value }))
    setDateError(null)
  }

  const applyRange = (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    if (range.from > range.to) {
      setDateError('The start date must be on or before the end date.')

      return
    }

    setDateError(null)
    setError(null)
    setLoading(true)
    setAppliedRange({ ...range })
    setReloadKey(current => current + 1)
  }

  const metrics = [
    {
      label: 'Sales total',
      value: sales ? formatAmount(sales.sales_total) : '—',
      note: 'Net of completed refunds',
      icon: CircleDollarSign
    },
    {
      label: 'Transactions',
      value: sales?.transactions.toLocaleString('en-GH') ?? '—',
      note: 'Paid and partially refunded',
      icon: ReceiptText
    },
    {
      label: 'Average basket',
      value: sales ? formatAmount(sales.average_basket) : '—',
      note: 'Net sale value per transaction',
      icon: ChartNoAxesCombined
    },
    {
      label: 'Tax collected',
      value: sales ? formatAmount(sales.tax_total) : '—',
      note: 'After completed returns',
      icon: CalendarDays
    }
  ]

  return (
    <div className='flex flex-col gap-6'>
      <header className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <p className='text-primary text-sm font-medium'>STORE OPERATIONS / REPORTS</p>
          <h1 className='font-heading mt-2 text-3xl font-semibold tracking-tight' data-tour='reports-heading'>Sales & inventory reports</h1>
          <p className='text-muted-foreground mt-1 text-sm'>
            Review sales performance, product movement, and stock that needs attention.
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

      <Card data-tour='reports-period'>
        <CardHeader>
          <CardTitle>Sales period</CardTitle>
          <CardDescription>Choose the dates used for sales, tax, cashier, and product totals.</CardDescription>
        </CardHeader>
        <CardContent>
          <form onSubmit={applyRange} className='flex flex-col gap-4'>
            <FieldGroup className='grid gap-4 sm:grid-cols-2 lg:grid-cols-[minmax(180px,240px)_minmax(180px,240px)_auto] lg:items-end'>
              <Field>
                <FieldLabel htmlFor='report-from'>From</FieldLabel>
                <Input
                  id='report-from'
                  type='date'
                  value={range.from}
                  max={range.to}
                  onChange={event => updateRange('from', event.target.value)}
                  required
                />
              </Field>
              <Field>
                <FieldLabel htmlFor='report-to'>To</FieldLabel>
                <Input
                  id='report-to'
                  type='date'
                  value={range.to}
                  min={range.from}
                  onChange={event => updateRange('to', event.target.value)}
                  required
                />
              </Field>
              <Button type='submit' disabled={loading}>
                <CalendarDays data-icon='inline-start' />
                Apply dates
              </Button>
            </FieldGroup>
            {dateError && (
              <p role='alert' className='text-destructive text-sm'>
                {dateError}
              </p>
            )}
          </form>
        </CardContent>
      </Card>

      {error && (
        <Alert variant='destructive'>
          <AlertCircle />
          <AlertTitle>Reports could not be loaded</AlertTitle>
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}

      <section aria-label='Sales summary' className='grid gap-4 sm:grid-cols-2 xl:grid-cols-4' data-tour='reports-metrics'>
        {metrics.map(metric => {
          const Icon = metric.icon

          return (
            <Card key={metric.label}>
              <CardHeader className='gap-2'>
                <CardDescription className='flex items-center justify-between gap-2'>
                  {metric.label}
                  <Icon className='text-muted-foreground' />
                </CardDescription>
                {loading && !sales ? (
                  <Skeleton className='h-8 w-32' />
                ) : (
                  <CardTitle className='font-mono text-2xl tabular-nums'>{metric.value}</CardTitle>
                )}
              </CardHeader>
              <CardContent>
                <p className='text-muted-foreground text-xs'>{metric.note}</p>
              </CardContent>
            </Card>
          )
        })}
      </section>

      <Alert>
        <TriangleAlert />
        <AlertTitle>Amounts use the currency recorded on each sale</AlertTitle>
        <AlertDescription>
          If transactions used multiple currencies, the sales report does not convert them to the store&apos;s base
          currency.
        </AlertDescription>
      </Alert>

      <section className='grid gap-4 xl:grid-cols-[minmax(0,1.3fr)_minmax(340px,0.9fr)]' data-tour='reports-breakdowns'>
        <Card>
          <CardHeader>
            <CardTitle>Top products</CardTitle>
            <CardDescription>
              Best sellers by net revenue from {sales ? formatDate(sales.from) : 'the selected start date'} to{' '}
              {sales ? formatDate(sales.to) : 'the selected end date'}.
            </CardDescription>
          </CardHeader>
          <CardContent>
            {loading && !sales ? (
              <Skeleton className='h-[280px] w-full' />
            ) : chartData.length > 0 ? (
              <ChartContainer config={revenueConfig} className='aspect-auto h-[280px] w-full'>
                <BarChart
                  accessibilityLayer
                  data={chartData}
                  layout='vertical'
                  margin={{ top: 4, right: 12, bottom: 4, left: 4 }}
                >
                  <CartesianGrid horizontal={false} />
                  <XAxis
                    type='number'
                    axisLine={false}
                    tickLine={false}
                    tickFormatter={value =>
                      new Intl.NumberFormat('en-GH', { notation: 'compact' }).format(Number(value))
                    }
                  />
                  <YAxis
                    type='category'
                    dataKey='product_name'
                    width={125}
                    axisLine={false}
                    tickLine={false}
                    tick={{ fontSize: 11 }}
                  />
                  <ChartTooltip
                    cursor={false}
                    content={<ChartTooltipContent formatter={value => formatAmount(Number(value))} />}
                  />
                  <Bar dataKey='revenue' fill='var(--color-revenue)' radius={4} maxBarSize={22} />
                </BarChart>
              </ChartContainer>
            ) : (
              <p className='text-muted-foreground py-12 text-center text-sm'>
                No paid product sales were recorded in this period.
              </p>
            )}
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Sales by cashier</CardTitle>
            <CardDescription>Transactions and net sales attributed to each cashier or channel.</CardDescription>
          </CardHeader>
          <CardContent>
            <div className='overflow-x-auto'>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Cashier / channel</TableHead>
                    <TableHead className='text-right'>Sales</TableHead>
                    <TableHead className='text-right'>Transactions</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {sales?.by_cashier.length ? (
                    sales.by_cashier.map(row => (
                      <TableRow key={row.cashier}>
                        <TableCell className='font-medium'>{row.cashier}</TableCell>
                        <TableCell className='text-right font-mono tabular-nums'>
                          {formatAmount(row.sales_total)}
                        </TableCell>
                        <TableCell className='text-right tabular-nums'>{row.transactions}</TableCell>
                      </TableRow>
                    ))
                  ) : (
                    <TableRow>
                      <TableCell colSpan={3} className='text-muted-foreground h-24 text-center'>
                        {loading ? 'Loading sales…' : 'No sales for this period.'}
                      </TableCell>
                    </TableRow>
                  )}
                </TableBody>
              </Table>
            </div>
          </CardContent>
        </Card>
      </section>

      <section className='grid gap-4 xl:grid-cols-2'>
        <Card>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'>
              <Package className='text-primary' />
              Low stock
            </CardTitle>
            <CardDescription>Active products at or below their reorder level.</CardDescription>
          </CardHeader>
          <CardContent>
            <div className='overflow-x-auto'>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Product</TableHead>
                    <TableHead>SKU</TableHead>
                    <TableHead className='text-right'>Available</TableHead>
                    <TableHead className='text-right'>Reorder at</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {inventory?.low_stock.length ? (
                    inventory.low_stock.map(item => (
                      <TableRow key={item.id}>
                        <TableCell><div className='flex items-center gap-3'><ProductImage name={item.name} src={item.media.find(media => media.media_type === 'image')?.url} alt={item.media.find(media => media.media_type === 'image')?.alt_text} className='size-10 rounded' iconClassName='size-5' /><span className='font-medium'>{item.name}</span></div></TableCell>
                        <TableCell className='font-mono text-xs'>{item.sku}</TableCell>
                        <TableCell className='text-right tabular-nums'>
                          {formatQuantity(item.stock)} {item.unit}
                        </TableCell>
                        <TableCell className='text-right tabular-nums'>
                          {formatQuantity(item.reorder_level)} {item.unit}
                        </TableCell>
                      </TableRow>
                    ))
                  ) : (
                    <TableRow>
                      <TableCell colSpan={4} className='text-muted-foreground h-24 text-center'>
                        {loading ? 'Loading inventory…' : 'No low-stock products.'}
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
              <Clock3 className='text-primary' />
              Expiring in 30 days
            </CardTitle>
            <CardDescription>Products with a recorded expiry date in the next 30 days.</CardDescription>
          </CardHeader>
          <CardContent>
            <div className='overflow-x-auto'>
              <Table>
                <TableHeader>
                  <TableRow>
                    <TableHead>Product</TableHead>
                    <TableHead>SKU</TableHead>
                    <TableHead className='text-right'>Expiry</TableHead>
                    <TableHead className='text-right'>Stock</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {inventory?.expiring_soon.length ? (
                    inventory.expiring_soon.map(item => (
                      <TableRow key={item.id}>
                        <TableCell><div className='flex items-center gap-3'><ProductImage name={item.name} src={item.media.find(media => media.media_type === 'image')?.url} alt={item.media.find(media => media.media_type === 'image')?.alt_text} className='size-10 rounded' iconClassName='size-5' /><span className='font-medium'>{item.name}</span></div></TableCell>
                        <TableCell className='font-mono text-xs'>{item.sku}</TableCell>
                        <TableCell className='text-right'>{formatDate(item.expiry_date)}</TableCell>
                        <TableCell className='text-right tabular-nums'>
                          {formatQuantity(item.stock)} {item.unit}
                        </TableCell>
                      </TableRow>
                    ))
                  ) : (
                    <TableRow>
                      <TableCell colSpan={4} className='text-muted-foreground h-24 text-center'>
                        {loading ? 'Loading expiry data…' : 'No products expiring soon.'}
                      </TableCell>
                    </TableRow>
                  )}
                </TableBody>
              </Table>
            </div>
          </CardContent>
        </Card>
      </section>

      <ReportsAssistant />
    </div>
  )
}

export default ReportsPage
