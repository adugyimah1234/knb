'use client'

import { useCallback, useEffect, useState } from 'react'

import {
  AlertCircle,
  ArrowDownRight,
  ArrowRight,
  ArrowUpRight,
  CalendarDays,
  CircleDollarSign,
  Clock3,
  LoaderCircle,
  Package,
  RefreshCw,
  ShoppingBasket,
  TrendingUp,
  Users,
  Wheat,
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
    color: '#1d2b3a',
  },
} satisfies ChartConfig

const metricCardBackgrounds = ['#8f2638', '#17665f', '#805b13', '#254c70'] as const

const formatMoney = (amount: number, currency: string) => {
  try {
    return new Intl.NumberFormat('en-GH', {
      style: 'currency',
      currency,
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(amount)
  } catch {
    return `${currency} ${amount.toLocaleString('en-GH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
  }
}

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
            <Card key={index}>
              <CardHeader>
                <Skeleton className='h-4 w-28' />
                <Skeleton className='mt-3 h-8 w-36' />
              </CardHeader>
            </Card>
          ))}
        </div>
        <div className='grid gap-4 xl:grid-cols-[minmax(0,1.65fr)_minmax(300px,0.9fr)]'>
          <Card className='min-h-80'>
            <CardHeader>
              <Skeleton className='h-5 w-36' />
              <Skeleton className='h-4 w-52' />
            </CardHeader>
            <CardContent>
              <Skeleton className='h-52 w-full' />
            </CardContent>
          </Card>
          <Card className='min-h-80'>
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
      value: formatMoney(dashboard.salesToday, dashboard.baseCurrency),
      change: dashboard.salesChange,
      icon: CircleDollarSign,
    },
    {
      label: 'Transactions',
      value: dashboard.transactionsToday.toLocaleString('en-GH'),
      change: dashboard.transactionsChange,
      icon: ShoppingBasket,
    },
    {
      label: 'Average basket',
      value: formatMoney(dashboard.averageBasket, dashboard.baseCurrency),
      change: dashboard.averageBasketChange,
      icon: TrendingUp,
    },
    {
      label: 'Customers served',
      value: dashboard.customersToday.toLocaleString('en-GH'),
      change: dashboard.customersChange,
      icon: Users,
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
    <div className='flex flex-col gap-6 pb-10'>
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

      <section aria-label='Today at a glance' className='grid gap-4 sm:grid-cols-2 xl:grid-cols-4' data-tour='overview-metrics'>
        {metrics.map(({ label, value, change, icon: Icon }, index) => (
          <Card
            key={label}
            className='border-0 text-white shadow-sm ring-0 [--card-foreground:#ffffff] [--muted-foreground:#ffffff]'
            style={{ backgroundColor: metricCardBackgrounds[index] }}
          >
            <CardHeader className='pb-2'>
              <CardDescription>{label}</CardDescription>
              <CardAction>
                <Icon aria-hidden='true' className='size-5 text-white' />
              </CardAction>
              <CardTitle className='font-mono text-2xl font-semibold tracking-tight tabular-nums'>{value}</CardTitle>
            </CardHeader>
            <CardContent>
              <p className='flex items-center gap-1 text-xs'>
                {change === null ? (
                  'No prior period'
                ) : (
                  <>
                    {change < 0 ? <ArrowDownRight aria-hidden='true' /> : <ArrowUpRight aria-hidden='true' />}
                    {formatChange(change)}
                  </>
                )}
                <span>vs. yesterday</span>
              </p>
            </CardContent>
          </Card>
        ))}
      </section>

      <section className='grid gap-4 xl:grid-cols-[minmax(0,1.65fr)_minmax(300px,0.9fr)]'>
        <Card data-tour='overview-sales' className='border-0 bg-white text-[#1d2b3a] shadow-sm ring-0 [--card-foreground:#1d2b3a] [--muted-foreground:#1d2b3a]'>
          <CardHeader>
            <CardDescription>Sales overview</CardDescription>
            <CardTitle className='font-mono text-2xl tabular-nums'>
              {formatMoney(dashboard.weeklySalesTotal, dashboard.baseCurrency)}
            </CardTitle>
            <CardAction>
              <Badge variant='outline' className='border-0 text-[#1d2b3a]'>
                {salesChange === null ? 'No prior week' : formatChange(salesChange)}
              </Badge>
            </CardAction>
            <CardDescription>
              This week · Previous week {formatMoney(dashboard.previousWeekSalesTotal, dashboard.baseCurrency)}
            </CardDescription>
          </CardHeader>
          <CardContent>
            <ChartContainer config={chartConfig} className='h-[240px] w-full aspect-auto'>
              <AreaChart data={dashboard.weeklySales} margin={{ top: 8, right: 8, left: -20, bottom: 0 }}>
                <CartesianGrid vertical={false} stroke='#dce5ef' />
                <XAxis dataKey='day' axisLine={false} tickLine={false} tickMargin={10} tick={{ fill: '#1d2b3a' }} />
                <YAxis
                  axisLine={false}
                  tickLine={false}
                  tick={{ fill: '#1d2b3a' }}
                  tickFormatter={value => new Intl.NumberFormat('en-GH', { notation: 'compact' }).format(Number(value))}
                />
                <ChartTooltip
                  cursor={false}
                  content={<ChartTooltipContent formatter={value => formatMoney(Number(value), dashboard.baseCurrency)} />}
                />
                <Area
                  dataKey='total'
                  type='monotone'
                  stroke='var(--color-total)'
                  strokeWidth={3}
                  fill='none'
                  activeDot={{ r: 5 }}
                />
              </AreaChart>
            </ChartContainer>
          </CardContent>
        </Card>

        <Card data-tour='overview-stock-watch' className='border-0 bg-white text-[#1d2b3a] shadow-sm ring-0 [--card-foreground:#1d2b3a] [--muted-foreground:#1d2b3a]'>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'>
              <Package className='text-[#1d2b3a]' />
              Stock to watch
            </CardTitle>
            <CardDescription>Low inventory and products nearing expiry</CardDescription>
            <CardAction>
              <Badge variant='outline' className='border-0 text-[#1d2b3a]'>
                {stockWatch.length} {stockWatch.length === 1 ? 'item' : 'items'}
              </Badge>
            </CardAction>
          </CardHeader>
          <CardContent className='flex flex-col gap-3'>
            {stockWatch.map(product => (
              <div key={product.id} className='flex items-center gap-3 rounded-lg border p-3'>
                <ProductImage name={product.name} src={product.image?.url} alt={product.image?.alt_text} className='size-9 rounded-lg' iconClassName='size-5' />
                <div className='min-w-0 flex-1'>
                  <p className='truncate text-sm font-medium'>{product.name}</p>
                  <p className='truncate text-xs text-muted-foreground'>{product.detail}</p>
                </div>
                <span className='text-xs font-medium'>{product.amount}</span>
              </div>
            ))}
            {stockWatch.length === 0 && (
              <div className='flex min-h-36 flex-col items-center justify-center gap-2 text-center'>
                <Package className='text-[#1d2b3a]' />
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
          className='border-0 bg-white text-[#1d2b3a] shadow-sm ring-0 [--card-foreground:#1d2b3a] [--muted-foreground:#1d2b3a]'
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
                  <TableHead className='pl-6'>Sale</TableHead>
                  <TableHead>Customer</TableHead>
                  <TableHead>Cashier</TableHead>
                  <TableHead>Payment</TableHead>
                  <TableHead className='pr-6 text-right'>Amount</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {dashboard.recentSales.map(sale => (
                  <TableRow key={sale.id}>
                    <TableCell className='pl-6'>
                      <p className='font-medium'>{sale.saleNumber}</p>
                      <p className='mt-1 flex items-center gap-1 text-xs text-muted-foreground'>
                        <Clock3 aria-hidden='true' />
                        {new Intl.DateTimeFormat('en-GH', { hour: 'numeric', minute: '2-digit' }).format(new Date(sale.createdAt))}
                      </p>
                    </TableCell>
                    <TableCell>{sale.customer}</TableCell>
                    <TableCell>{sale.cashier}</TableCell>
                    <TableCell>
                      <span className='text-sm'>{sale.paymentMethod.replace(/_/g, ' ')}</span>
                    </TableCell>
                    <TableCell className='pr-6 text-right'>
                      <p className='font-mono font-medium tabular-nums'>{formatMoney(sale.amount, sale.currency)}</p>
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

        <Card className='border-0 bg-white text-[#1d2b3a] shadow-sm ring-0 [--card-foreground:#1d2b3a] [--muted-foreground:#1d2b3a]'>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'>
              <Wheat className='text-[#1d2b3a]' />
              Popular this week
            </CardTitle>
            <CardDescription>Best sellers by base-currency revenue</CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-5'>
            {dashboard.topProducts.map((product, index) => (
              <div key={product.id} className='flex flex-col gap-2'>
                <div className='flex items-center gap-3'>
                  <ProductImage name={product.name} src={product.image?.url} alt={product.image?.alt_text} className='size-10 rounded' iconClassName='size-5' />
                  <span className='grid size-8 shrink-0 place-items-center rounded-md text-xs font-semibold text-[#1d2b3a]'>
                    {String(index + 1).padStart(2, '0')}
                  </span>
                  <div className='min-w-0 flex-1'>
                    <div className='flex items-baseline justify-between gap-2'>
                      <p className='truncate text-sm font-medium'>{product.name}</p>
                      <span className='whitespace-nowrap font-mono text-xs tabular-nums'>
                        {formatMoney(product.revenue, dashboard.baseCurrency)}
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
                  className='pl-11 [&_[data-slot=progress-indicator]]:bg-[#1d2b3a] [&_[data-slot=progress-track]]:bg-white'
                />
              </div>
            ))}
            {dashboard.topProducts.length === 0 && (
              <div className='flex min-h-36 flex-col items-center justify-center gap-2 text-center'>
                <TrendingUp className='text-[#1d2b3a]' />
                <p className='text-sm font-medium'>Sales insights will appear here</p>
                <p className='text-xs text-muted-foreground'>Best sellers are ranked after your first checkout.</p>
              </div>
            )}
            <div className='rounded-lg p-3'>
              <div className='flex items-center gap-2 text-sm font-medium'>
                <TrendingUp className='text-[#1d2b3a]' />
                Product performance
              </div>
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
