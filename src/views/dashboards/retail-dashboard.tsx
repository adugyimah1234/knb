'use client'

import { useCallback, useEffect, useState } from 'react'

import {
  AlertCircle,
  ArrowDownRight,
  ArrowRight,
  ArrowUpRight,
  CalendarDays,
  Clock3,
  LoaderCircle,
  RefreshCw,
} from 'lucide-react'
import {
  Area,
  AreaChart,
  CartesianGrid,
  XAxis,
  YAxis,
} from 'recharts'
import { useRouter } from 'next/navigation'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import ProductImage from '@/components/product-image'
import CurrencyAmount from '@/components/shared/currency-amount'
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from '@/components/ui/card'
import {
  ChartContainer,
  ChartTooltip,
  ChartTooltipContent,
  type ChartConfig,
} from '@/components/ui/chart'
import { Progress } from '@/components/ui/progress'
import { Skeleton } from '@/components/ui/skeleton'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import {
  ApiError,
  clearAccessToken,
  getAccessToken,
  getAuthenticatedUser,
  getDashboard,
  type DashboardData,
} from '@/lib/retail-api'

const chartConfig = {
  total: {
    label: 'Sales',
    color: 'var(--retail-sales)',
  },
} satisfies ChartConfig

const formatChange = (change: number | null) => {
  if (change === null) return 'No prior period'

  return `${change > 0 ? '+' : ''}${change.toFixed(1)}%`
}

const getGreeting = () => {
  const hour = new Date().getHours()

  if (hour < 12) return 'Good morning'
  if (hour < 17) return 'Good afternoon'

  return 'Good evening'
}

const RetailDashboard = () => {
  const router = useRouter()
  const [isLoading, setIsLoading] = useState(true)
  const [dashboard, setDashboard] = useState<DashboardData | null>(null)
  const [apiError, setApiError] = useState<string | null>(null)
  const [userName, setUserName] = useState('team')

  const refreshDashboard = useCallback(async () => {
    setApiError(null)
    setIsLoading(true)

    if (!getAccessToken()) {
      router.replace('/pages/auth/login')
      setIsLoading(false)

      return
    }

    const user = getAuthenticatedUser()

    try {
      const data = await getDashboard()

      if (user?.name) setUserName(user.name.split(' ')[0])

      setDashboard(data)
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        clearAccessToken()
        router.replace('/pages/auth/login')

        return
      }

      setApiError(error instanceof Error ? error.message : 'Unable to load live store data.')
    } finally {
      setIsLoading(false)
    }
  }, [router])

  useEffect(() => {
    let active = true

    if (!getAccessToken()) {
      router.replace('/pages/auth/login')

      return () => {
        active = false
      }
    }

    const user = getAuthenticatedUser()

    getDashboard()
      .then(data => {
        if (!active) return

        if (user?.name) setUserName(user.name.split(' ')[0])
        setDashboard(data)
      })
      .catch(error => {
        if (!active) return

        if (error instanceof ApiError && error.status === 401) {
          clearAccessToken()
          router.replace('/pages/auth/login')

          return
        }

        setApiError(error instanceof Error ? error.message : 'Unable to load live store data.')
      })
      .finally(() => {
        if (active) setIsLoading(false)
      })

    return () => {
      active = false
    }
  }, [router])

  const dateLabel = new Intl.DateTimeFormat('en-GH', {
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  }).format(new Date())

  if (isLoading && !dashboard) {
    return (
      <div aria-label='Loading store dashboard' className='flex flex-col gap-6'>
        <div className='flex flex-wrap items-end justify-between gap-4'>
          <div className='flex flex-col gap-2'>
            <Skeleton className='h-4 w-36' />
            <Skeleton className='h-9 w-64' />
            <Skeleton className='h-4 w-72' />
          </div>
          <Skeleton className='h-10 w-36' />
        </div>
        <div className='grid gap-4 sm:grid-cols-2 xl:grid-cols-4'>
          {Array.from({ length: 4 }, (_, index) => (
            <Card key={index} className='shadow-none ring-0'>
              <CardHeader>
                <Skeleton className='h-4 w-28' />
                <Skeleton className='mt-3 h-8 w-36' />
              </CardHeader>
            </Card>
          ))}
        </div>
        <div className='grid gap-4 xl:grid-cols-[minmax(0,1.65fr)_minmax(300px,0.9fr)]'>
          <Card className='min-h-80 shadow-none ring-0'>
            <CardHeader>
              <Skeleton className='h-5 w-36' />
              <Skeleton className='h-4 w-52' />
            </CardHeader>
            <CardContent>
              <Skeleton className='h-52 w-full' />
            </CardContent>
          </Card>
          <Card className='min-h-80 shadow-none ring-0'>
            <CardHeader>
              <Skeleton className='h-5 w-32' />
              <Skeleton className='h-4 w-48' />
            </CardHeader>
            <CardContent className='flex flex-col gap-4'>
              {Array.from({ length: 3 }, (_, index) => <Skeleton key={index} className='h-12 w-full' />)}
            </CardContent>
          </Card>
        </div>
      </div>
    )
  }

  if (!dashboard) {
    return (
      <div className='flex flex-col gap-6'>
        <div>
          <p className='text-sm font-medium text-primary'>KNB Marketplace · Store operations</p>
          <h1 className='mt-2 font-heading text-3xl font-semibold tracking-tight'>Store overview</h1>
        </div>
        {apiError && (
          <Alert variant='destructive'>
            <AlertCircle />
            <AlertTitle>Dashboard data is unavailable</AlertTitle>
            <AlertDescription>{apiError}</AlertDescription>
            <div className='mt-3'>
              <Button variant='outline' onClick={() => void refreshDashboard()} disabled={isLoading}>
                {isLoading ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <RefreshCw data-icon='inline-start' />}
                Try again
              </Button>
            </div>
          </Alert>
        )}
      </div>
    )
  }

  const metrics = [
    {
      label: 'Sales today',
      value: dashboard.salesToday,
      currency: dashboard.baseCurrency,
      change: dashboard.salesChange,
      valueTone: 'text-emerald-800 dark:text-emerald-200',
    },
    {
      label: 'Transactions',
      value: dashboard.transactionsToday.toLocaleString('en-GH'),
      change: dashboard.transactionsChange,
      valueTone: 'text-sky-800 dark:text-sky-200',
    },
    {
      label: 'Average basket',
      value: dashboard.averageBasket,
      currency: dashboard.baseCurrency,
      change: dashboard.averageBasketChange,
      valueTone: 'text-amber-800 dark:text-amber-200',
    },
    {
      label: 'Customers served',
      value: dashboard.customersToday.toLocaleString('en-GH'),
      change: dashboard.customersChange,
      valueTone: 'text-teal-800 dark:text-teal-200',
    },
  ]

  const stockWatch = [
    ...dashboard.stockAlerts.map(product => ({
      id: `stock-${product.id}`,
      name: product.name,
      image: product.image,
      detail: `${product.category ?? 'General'} · Reorder at ${product.reorderLevel} ${product.unit}`,
      amount: `${product.stock} ${product.unit} left`,
      warning: false,
    })),
    ...dashboard.expiringSoon.map(product => ({
      id: `expiry-${product.id}`,
      name: product.name,
      image: product.image,
      detail: `${product.category ?? 'General'} · Expires in ${product.daysUntilExpiry} days`,
      amount: `${product.stock} ${product.unit}`,
      warning: true,
    })),
  ].slice(0, 5)

  const maxProductRevenue = Math.max(1, ...dashboard.topProducts.map(product => product.revenue))
  const salesChange = dashboard.weeklySalesChange

  return (
    <div className='flex flex-col gap-6 pb-10 [--retail-sales:#17845B] dark:[--retail-sales:#67C997]'>
      <div className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <div className='mb-2 flex items-center gap-2 text-xs font-medium text-muted-foreground'>
            <span className='size-2 rounded-full bg-primary' />
            KNB Marketplace <span aria-hidden='true'>/</span> Store operations
          </div>
          <h1 className='font-heading text-3xl font-semibold tracking-tight sm:text-4xl'>
            {getGreeting()}, {userName}<span className='text-primary'>.</span>
          </h1>
          <p className='mt-1.5 text-sm text-muted-foreground'>A clear view of today’s trading and what needs attention.</p>
        </div>
        <div className='flex flex-wrap items-center gap-2'>
          <Badge variant='outline' className='h-9 gap-2 rounded-md px-3 text-sm font-normal'>
            <CalendarDays data-icon='inline-start' />
            {dateLabel}
          </Badge>
          <Button variant='outline' onClick={() => void refreshDashboard()} disabled={isLoading}>
            {isLoading ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <RefreshCw data-icon='inline-start' />}
            Refresh
          </Button>
        </div>
      </div>

      {apiError && (
        <Alert variant='destructive'>
          <AlertCircle />
          <AlertTitle>Could not refresh dashboard data</AlertTitle>
          <AlertDescription>{apiError}</AlertDescription>
        </Alert>
      )}

      <section
        aria-label='Today at a glance'
        className='grid gap-4 sm:grid-cols-2 xl:grid-cols-4'
        data-tour='overview-metrics'
      >
        {metrics.map(({ label, value, currency, change, valueTone }) => (
          <Card
            key={label}
            className='border-border/70 bg-card text-card-foreground shadow-none ring-0'
          >
            <CardHeader className='pb-2'>
              <CardDescription>{label}</CardDescription>
              <CardTitle className={`font-mono text-2xl font-semibold tracking-tight tabular-nums ${valueTone}`}>
                {currency ? <CurrencyAmount amount={value} currency={currency} /> : value}
              </CardTitle>
            </CardHeader>
            <CardContent>
              <p className='flex items-center gap-1 text-xs'>
                {change === null ? (
                  <span className='text-muted-foreground'>No prior period</span>
                ) : (
                  <span
                    className={`flex items-center gap-1 font-medium ${change < 0 ? 'text-rose-700 dark:text-rose-300' : 'text-emerald-700 dark:text-emerald-300'}`}
                  >
                    {change < 0 ? (
                      <ArrowDownRight aria-hidden='true' className='size-3.5' />
                    ) : (
                      <ArrowUpRight aria-hidden='true' className='size-3.5' />
                    )}
                    {formatChange(change)}
                  </span>
                )}
                <span className='text-muted-foreground'>vs. yesterday</span>
              </p>
            </CardContent>
          </Card>
        ))}
      </section>

      <section className='grid gap-4 xl:grid-cols-[minmax(0,1.65fr)_minmax(300px,0.9fr)]'>
        <Card data-tour='overview-sales' className='border-border/70 bg-card text-card-foreground shadow-none ring-0'>
          <CardHeader>
            <CardDescription>Sales overview</CardDescription>
            <CardTitle className='font-mono text-2xl tabular-nums'>
              <CurrencyAmount amount={dashboard.weeklySalesTotal} currency={dashboard.baseCurrency} />
            </CardTitle>
            <CardAction>
              <Badge variant='outline' className='border-0'>
                {salesChange === null ? 'No prior week' : formatChange(salesChange)}
              </Badge>
            </CardAction>
            <CardDescription>
              This week · Previous week <CurrencyAmount amount={dashboard.previousWeekSalesTotal} currency={dashboard.baseCurrency} />
            </CardDescription>
          </CardHeader>
          <CardContent>
            <ChartContainer config={chartConfig} className='h-[240px] w-full aspect-auto'>
              <AreaChart data={dashboard.weeklySales} margin={{ top: 8, right: 8, left: -20, bottom: 0 }}>
                <defs>
                  <linearGradient id='weekly-sales-fill' x1='0' x2='0' y1='0' y2='1'>
                    <stop offset='0%' stopColor='var(--retail-sales)' stopOpacity={0.3} />
                    <stop offset='95%' stopColor='var(--retail-sales)' stopOpacity={0.02} />
                  </linearGradient>
                </defs>
                <CartesianGrid vertical={false} stroke='var(--border)' />
                <XAxis dataKey='day' axisLine={false} tickLine={false} tickMargin={10} tick={{ fill: 'var(--muted-foreground)' }} />
                <YAxis
                  axisLine={false}
                  tickLine={false}
                  tick={{ fill: 'var(--muted-foreground)' }}
                  tickFormatter={value => new Intl.NumberFormat('en-GH', { notation: 'compact' }).format(Number(value))}
                />
                <ChartTooltip
                  cursor={false}
                  content={
                    <ChartTooltipContent formatter={value => <CurrencyAmount amount={Number(value)} currency={dashboard.baseCurrency} />} />
                  }
                />
                <Area
                  dataKey='total'
                  type='monotone'
                  stroke='var(--color-total)'
                  strokeWidth={3}
                  fill='url(#weekly-sales-fill)'
                  activeDot={{ r: 5, fill: 'var(--retail-sales)', stroke: 'var(--card)', strokeWidth: 2 }}
                />
              </AreaChart>
            </ChartContainer>
          </CardContent>
        </Card>

        <Card data-tour='overview-stock-watch' className='border-border/70 bg-card text-card-foreground shadow-none ring-0'>
          <CardHeader>
            <CardTitle>Stock to watch</CardTitle>
            <CardDescription>Low inventory and products nearing expiry</CardDescription>
            <CardAction>
              <Badge variant='outline' className='border-0'>
                {stockWatch.length} {stockWatch.length === 1 ? 'item' : 'items'}
              </Badge>
            </CardAction>
          </CardHeader>
          <CardContent className='flex flex-col gap-3'>
            {stockWatch.map(product => (
              <div key={product.id} className={`flex items-center gap-3 rounded-lg border p-3 ${product.warning ? 'border-amber-200/70 bg-amber-50/60 dark:border-amber-900/50 dark:bg-amber-950/20' : 'border-border/60 bg-card/70'}`}>
                <ProductImage name={product.name} src={product.image?.url} alt={product.image?.alt_text} className='size-9 rounded-lg' iconClassName='size-4' />
                <div className='min-w-0 flex-1'>
                  <p className='truncate text-sm font-medium'>{product.name}</p>
                  <p className='truncate text-xs text-muted-foreground'>{product.detail}</p>
                </div>
                <span className={`text-xs font-medium whitespace-nowrap ${product.warning ? 'text-amber-800 dark:text-amber-300' : 'text-foreground'}`}>{product.amount}</span>
              </div>
            ))}
            {stockWatch.length === 0 && (
              <div className='flex min-h-36 flex-col items-center justify-center gap-2 text-center'>
                <p className='text-sm font-medium'>Stock looks healthy</p>
                <p className='text-xs text-muted-foreground'>No low-stock or soon-to-expire products.</p>
              </div>
            )}
          </CardContent>
        </Card>
      </section>

      <section className='grid gap-4 xl:grid-cols-[minmax(0,1.65fr)_minmax(300px,0.9fr)]'>
        <Card
          id='recent-transactions'
          data-tour='overview-transactions'
          className='border-border/70 bg-card text-card-foreground shadow-none ring-0'
        >
          <CardHeader>
            <CardTitle>Recent transactions</CardTitle>
            <CardDescription>Latest sales recorded across your register</CardDescription>
            <CardAction>
              <Button
                variant='ghost'
                size='sm'
                onClick={() => document.getElementById('recent-transactions')?.scrollIntoView({ behavior: 'smooth' })}
              >
                Latest sales <ArrowRight data-icon='inline-end' />
              </Button>
            </CardAction>
          </CardHeader>
          <CardContent className='p-0'>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead className='py-3 pl-6'>Sale</TableHead>
                  <TableHead>Customer</TableHead>
                  <TableHead>Cashier</TableHead>
                  <TableHead>Payment</TableHead>
                  <TableHead className='py-3 pr-6 text-right'>Amount</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {dashboard.recentSales.map(sale => (
                  <TableRow key={sale.id}>
                    <TableCell className='py-4 pl-6'>
                      <p className='font-medium'>{sale.saleNumber}</p>
                      <p className='mt-1 flex items-center gap-1.5 whitespace-nowrap text-xs text-muted-foreground'>
                        <Clock3 aria-hidden='true' className='size-3 shrink-0' />
                        {new Intl.DateTimeFormat('en-GH', { hour: 'numeric', minute: '2-digit' }).format(new Date(sale.createdAt))}
                      </p>
                    </TableCell>
                    <TableCell className='py-4'>{sale.customer}</TableCell>
                    <TableCell className='py-4'>{sale.cashier}</TableCell>
                    <TableCell className='py-4'>
                      <span className='text-sm'>{sale.paymentMethod.replace(/_/g, ' ')}</span>
                    </TableCell>
                    <TableCell className='py-4 pr-6 text-right'>
                      <p className='font-mono font-medium tabular-nums'>
                        <CurrencyAmount amount={sale.amount} currency={sale.currency} />
                      </p>
                      <span className='mt-1 block text-xs capitalize'>
                        {sale.status}
                      </span>
                    </TableCell>
                  </TableRow>
                ))}
                {dashboard.recentSales.length === 0 && (
                  <TableRow>
                    <TableCell colSpan={5} className='h-32 text-center text-muted-foreground'>
                      No sales have been recorded yet.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </CardContent>
        </Card>

        <Card className='border-border/70 bg-card text-card-foreground shadow-none ring-0'>
          <CardHeader>
            <CardTitle>Popular this week</CardTitle>
            <CardDescription>Best sellers by base-currency revenue</CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-5'>
            {dashboard.topProducts.map((product, index) => (
              <div key={product.id} className='flex flex-col gap-2'>
                <div className='flex items-center gap-3'>
                  <ProductImage name={product.name} src={product.image?.url} alt={product.image?.alt_text} className='size-10 rounded' iconClassName='size-4' />
                  <span className='grid size-7 shrink-0 place-items-center rounded-md bg-muted text-xs font-semibold text-muted-foreground'>
                    {String(index + 1).padStart(2, '0')}
                  </span>
                  <div className='min-w-0 flex-1'>
                    <div className='flex items-baseline justify-between gap-2'>
                      <p className='truncate text-sm font-medium'>{product.name}</p>
                      <span className='whitespace-nowrap font-mono text-xs tabular-nums'>
                        <CurrencyAmount amount={product.revenue} currency={dashboard.baseCurrency} />
                      </span>
                    </div>
                    <p className='mt-0.5 text-xs text-muted-foreground'>
                      {product.category} · {product.quantitySold} sold
                    </p>
                  </div>
                </div>
                <Progress
                  aria-label={`${product.name} revenue share`}
                  value={(product.revenue / maxProductRevenue) * 100}
                  className='pl-11 [&_[data-slot=progress-indicator]]:bg-teal-600 [&_[data-slot=progress-track]]:bg-teal-600/10 dark:[&_[data-slot=progress-indicator]]:bg-teal-400 dark:[&_[data-slot=progress-track]]:bg-teal-400/10'
                />
              </div>
            ))}
            {dashboard.topProducts.length === 0 && (
              <div className='flex min-h-36 flex-col items-center justify-center gap-2 text-center'>
                <p className='text-sm font-medium'>Sales insights will appear here</p>
                <p className='text-xs text-muted-foreground'>Best sellers are ranked after your first checkout.</p>
              </div>
            )}
            <div className='rounded-lg p-3'>
              <div className='text-sm font-medium'>Product performance</div>
              <p className='mt-1 text-xs leading-relaxed text-muted-foreground'>
                Revenue is converted to {dashboard.baseCurrency} before products are ranked.
              </p>
            </div>
          </CardContent>
        </Card>
      </section>

      <div className='flex flex-wrap items-center justify-between gap-3 border-t pt-4 text-xs text-muted-foreground'>
        <div className='flex items-center gap-2'>
          <span className='size-2 rounded-full bg-primary' />
          Live data from the RetailPro API
        </div>
        <span>Sales are recorded securely through the Laravel API.</span>
      </div>
    </div>
  )
}

export default RetailDashboard
