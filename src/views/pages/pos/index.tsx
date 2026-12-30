'use client'

import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent, type KeyboardEvent } from 'react'

import {
  AlertCircle,
  Banknote,
  Barcode,
  Check,
  Clock3,
  CreditCard,
  CloudOff,
  CloudUpload,
  LoaderCircle,
  Minus,
  Package,
  Pause,
  Plus,
  Printer,
  RefreshCw,
  Search,
  ShoppingCart,
  Smartphone,
  Trash2,
  UserRound,
  X,
} from 'lucide-react'
import { useRouter } from 'next/navigation'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import ProductImage from '@/components/product-image'
import CurrencyAmount from '@/components/shared/currency-amount'
import { useBranding } from '@/components/shared/BrandingProvider'
import {
  Card,
  CardAction,
  CardContent,
  CardDescription,
  CardHeader,
  CardTitle,
} from '@/components/ui/card'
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
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group'
import { ScrollArea } from '@/components/ui/scroll-area'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Separator } from '@/components/ui/separator'
import { Skeleton } from '@/components/ui/skeleton'
import {
  ApiError,
  cancelPosHold,
  checkoutPosSale,
  closeCashierShift,
  createPosHold,
  getAccessToken,
  getAuthenticatedUser,
  getHeldPosCarts,
  getOpenCashierShifts,
  getPosBootstrap,
  getPosCustomerLoyalty,
  getPosCustomers,
  openCashierShift,
  syncOfflineSale,
  type OfflineSalePayload,
  type CashierShift,
  type CashierShiftSummary,
  type CustomerRecord,
  type PosBootstrapData,
  type PosHold,
  type PosPaymentMethod,
  type PosProduct,
  type PosProductVariant,
  type PosSale,
} from '@/lib/retail-api'
import {
  addOfflineSale,
  cachePosBootstrap,
  getCachedPosBootstrap,
  getOfflineSales,
  retryFailedOfflineSales,
  syncOfflineSaleQueue,
  type OfflineSaleQueueEntry,
} from '@/lib/offline-pos-queue'

type CatalogItem = {
  key: string
  product: PosProduct
  variant?: PosProductVariant
}

type CartLine = {
  item: CatalogItem
  quantity: number
}

type PaymentLine = {
  method: PosPaymentMethod
  currencyCode: string
  amount: string
  reference: string
}

type PricedLine = {
  line: CartLine
  unitPrice: number
  subtotalCents: number
  taxCents: number
  taxBreakdown: { name: string; amountCents: number }[]
}

const paymentMethods: { value: PosPaymentMethod; label: string; icon: typeof Banknote }[] = [
  { value: 'cash', label: 'Cash', icon: Banknote },
  { value: 'mobile_money', label: 'Mobile money', icon: Smartphone },
  { value: 'card', label: 'Card', icon: CreditCard },
]

const isPaymentMethod = (value: string | null): value is PosPaymentMethod =>
  paymentMethods.some(method => method.value === value)

const itemPrice = (item: CatalogItem, currency: string) =>
  Number(
    item.variant?.unit_price_by_currency[currency] ??
      item.product.unit_price_by_currency[currency] ??
      item.variant?.unit_price ??
      item.product.unit_price
  )

const itemStock = (item: CatalogItem) =>
  Number(item.variant?.available_quantity ?? item.product.available_quantity)

const itemName = (item: CatalogItem) => {
  if (!item.variant) return item.product.name
  const attributes = item.variant.attributes.map(attribute => attribute.value).join(' · ')

  return attributes ? `${item.product.name} · ${attributes}` : `${item.product.name} · ${item.variant.sku}`
}

const formatMoneyText = (amount: number, currency: string) => {
  try {
    return new Intl.NumberFormat('en-GH', {
      style: 'currency',
      currency,
      minimumFractionDigits: 2,
      maximumFractionDigits: 2,
    }).format(amount)
  } catch {
    return `${currency} ${amount.toFixed(2)}`
  }
}

const formatMoney = (amount: number, currency: string) => (
  <CurrencyAmount amount={amount} currency={currency} />
)

const calculateLine = (line: CartLine, currency: string): PricedLine => {
  const unitPrice = itemPrice(line.item, currency)
  const unitPriceCents = Math.round(unitPrice * 100)
  const subtotalCents = Math.round(unitPriceCents * line.quantity)
  let taxCents = 0
  const taxBreakdown: PricedLine['taxBreakdown'] = []

  for (const rate of line.item.product.tax_rates) {
    const taxBaseCents = subtotalCents + (rate.is_compound ? taxCents : 0)
    const amountCents = Math.round((taxBaseCents * Number(rate.rate)) / 100)

    taxCents += amountCents
    taxBreakdown.push({ name: rate.name, amountCents })
  }

  return { line, unitPrice, subtotalCents, taxCents, taxBreakdown }
}

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const isConnectivityError = (error: unknown) =>
  !(error instanceof ApiError) &&
  (typeof navigator !== 'undefined' && !navigator.onLine ||
    error instanceof Error && error.message.includes('Unable to reach the RetailPro API.'))

const PosPage = () => {
  const router = useRouter()
  const { settings: branding } = useBranding()
  const searchRef = useRef<HTMLInputElement>(null)
  const [bootstrap, setBootstrap] = useState<PosBootstrapData | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [isRefreshing, setIsRefreshing] = useState(false)
  const [apiError, setApiError] = useState<string | null>(null)
  const [shiftError, setShiftError] = useState<string | null>(null)
  const [holdsError, setHoldsError] = useState<string | null>(null)
  const [shift, setShift] = useState<(CashierShift & { cash_summary?: CashierShiftSummary }) | null>(null)
  const [heldCarts, setHeldCarts] = useState<PosHold[]>([])
  const [cart, setCart] = useState<CartLine[]>([])
  const [activeHold, setActiveHold] = useState<PosHold | null>(null)
  const [currencyCode, setCurrencyCode] = useState('')
  const [query, setQuery] = useState('')
  const [customerQuery, setCustomerQuery] = useState('')
  const [walkInDetailsOpen, setWalkInDetailsOpen] = useState(false)
  const [walkInName, setWalkInName] = useState('')
  const [walkInPhone, setWalkInPhone] = useState('')
  const [customerResults, setCustomerResults] = useState<CustomerRecord[]>([])
  const [customerError, setCustomerError] = useState<string | null>(null)
  const [customer, setCustomer] = useState<CustomerRecord | null>(null)

  const [loyaltySummary, setLoyaltySummary] = useState<{
    is_enabled: boolean
    redemption_points_per_base_currency: string
    points_balance: string
  } | null>(null)

  const [loyaltyLoading, setLoyaltyLoading] = useState(false)
  const [loyaltyError, setLoyaltyError] = useState<string | null>(null)
  const [pointsToRedeem, setPointsToRedeem] = useState('')
  const loyaltyRequest = useRef(0)
  const [notice, setNotice] = useState<string | null>(null)
  const [isWorking, setIsWorking] = useState(false)
  const [isCheckoutOpen, setIsCheckoutOpen] = useState(false)
  const [isHoldsOpen, setIsHoldsOpen] = useState(false)
  const [isOpenShiftOpen, setIsOpenShiftOpen] = useState(false)
  const [isCloseShiftOpen, setIsCloseShiftOpen] = useState(false)
  const [isSaleCompleteOpen, setIsSaleCompleteOpen] = useState(false)
  const [isOfflineQueueOpen, setIsOfflineQueueOpen] = useState(false)
  const [offlineSales, setOfflineSales] = useState<OfflineSaleQueueEntry[]>([])
  const [isOnline, setIsOnline] = useState(true)
  const [isUsingCachedCatalog, setIsUsingCachedCatalog] = useState(false)
  const [queuedOrderId, setQueuedOrderId] = useState<string | null>(null)
  const [sale, setSale] = useState<PosSale | null>(null)
  const [openingFloat, setOpeningFloat] = useState('0.00')
  const [countedCash, setCountedCash] = useState('0.00')
  const [closingNote, setClosingNote] = useState('')
  const [paymentLines, setPaymentLines] = useState<PaymentLine[]>([])
  const [checkoutError, setCheckoutError] = useState<string | null>(null)
  const queueSyncInProgress = useRef(false)

  const user = getAuthenticatedUser()
  const isCashier = user?.role === 'cashier'

  const catalog = useMemo<CatalogItem[]>(
    () =>
      (bootstrap?.products ?? []).flatMap(product => {
        const baseItem: CatalogItem = { key: `${product.id}:base`, product }

        return [
          baseItem,
          ...product.variants.map(variant => ({
            key: `${product.id}:${variant.id}`,
            product,
            variant,
          })),
        ]
      }),
    [bootstrap]
  )

  const selectedCurrency =
    bootstrap?.currencies.find(currency => currency.code === currencyCode) ??
    bootstrap?.currencies.find(currency => currency.is_base)

  const baseCurrency = bootstrap?.currencies.find(currency => currency.is_base)

  const pricedLines = useMemo(
    () => cart.map(line => calculateLine(line, currencyCode || baseCurrency?.code || 'GHS')),
    [cart, currencyCode, baseCurrency?.code]
  )

  const subtotalCents = pricedLines.reduce((sum, line) => sum + line.subtotalCents, 0)
  const taxCents = pricedLines.reduce((sum, line) => sum + line.taxCents, 0)
  const totalCents = subtotalCents + taxCents
  const totalQuantity = cart.reduce((sum, line) => sum + line.quantity, 0)

  const paymentTotalBaseCents = paymentLines.reduce(
    (sum, payment) => {
      const rate = Number(bootstrap?.currencies.find(currency => currency.code === payment.currencyCode)?.rate_to_base ?? 0)

      return sum + Math.round((Number(payment.amount) || 0) * 100 * rate)
    },
    0
  )

  const totalBaseCents = Math.round(totalCents * Number(selectedCurrency?.rate_to_base ?? 1))
  const baseCurrencyCode = baseCurrency?.code ?? currencyCode
  const pointsRate = Number(loyaltySummary?.redemption_points_per_base_currency ?? 0)
  const pointsValue = Number(pointsToRedeem) || 0

  const redemptionCurrencyCents = pointsRate > 0 && selectedCurrency
    ? Math.floor((pointsValue / pointsRate / Number(selectedCurrency.rate_to_base)) * 100 + 1e-8)
    : 0

  const redemptionBaseCents = Math.round(redemptionCurrencyCents * Number(selectedCurrency?.rate_to_base ?? 1))

  const maximumRedeemablePoints = Math.floor(
    Math.min(
      Number(loyaltySummary?.points_balance ?? 0),
      (totalBaseCents / 100) * pointsRate
    ) * 1000
  ) / 1000

  const invalidRedemption = pointsValue > 0 && (
    !loyaltySummary?.is_enabled ||
    pointsRate <= 0 ||
    pointsValue > Number(loyaltySummary?.points_balance ?? 0) ||
    redemptionBaseCents > totalBaseCents
  )

  const balanceDueBaseCents = Math.max(0, totalBaseCents - redemptionBaseCents)

  const canCheckout = cart.length > 0 && (!isCashier || shift?.status === 'open')

  const walkInCustomerDetails = !customer && walkInDetailsOpen ? {
    ...(walkInName.trim() ? { customer_name: walkInName.trim() } : {}),
    ...(walkInPhone.trim() ? { customer_phone: walkInPhone.trim() } : {}),
  } : {}

  const selectPosCustomer = async (nextCustomer: CustomerRecord | null) => {
    const requestId = ++loyaltyRequest.current

    setCustomer(nextCustomer)
    setPointsToRedeem('')
    setLoyaltySummary(null)
    setLoyaltyError(null)
    setLoyaltyLoading(Boolean(nextCustomer))

    if (!nextCustomer) return

    try {
      const summary = await getPosCustomerLoyalty(nextCustomer.id)

      if (requestId === loyaltyRequest.current) setLoyaltySummary(summary)
    } catch (error) {
      if (requestId === loyaltyRequest.current) setLoyaltyError(getErrorMessage(error))
    } finally {
      if (requestId === loyaltyRequest.current) setLoyaltyLoading(false)
    }
  }

  const changePointsToRedeem = (value: string) => {
    setPointsToRedeem(value)
    const nextPoints = Number(value) || 0
    const rate = Number(loyaltySummary?.redemption_points_per_base_currency ?? 0)

    const redemptionCents = rate > 0 && selectedCurrency
      ? Math.floor((nextPoints / rate / Number(selectedCurrency.rate_to_base)) * 100 + 1e-8)
      : 0

    const remainingBaseCents = Math.max(0, totalBaseCents - Math.round(redemptionCents * Number(selectedCurrency?.rate_to_base ?? 1)))

    setPaymentLines(current => {
      if (current.length !== 1) return current
      const payment = current[0]
      const paymentRate = Number(bootstrap?.currencies.find(currency => currency.code === payment.currencyCode)?.rate_to_base ?? 0)

      if (paymentRate <= 0) return current

      return [{ ...payment, amount: (Math.round(remainingBaseCents / paymentRate) / 100).toFixed(2) }]
    })
  }

  const refreshLists = useCallback(async () => {
    const [shiftResult, holdResult] = await Promise.allSettled([getOpenCashierShifts(), getHeldPosCarts()])

    if (shiftResult.status === 'fulfilled') {
      const currentShift = shiftResult.value.data.find(item => item.cashier_id === user?.id)

      setShift(currentShift ?? null)
      setShiftError(null)
    } else {
      setShiftError(getErrorMessage(shiftResult.reason))
    }

    if (holdResult.status === 'fulfilled') {
      setHeldCarts(holdResult.value.data)
      setHoldsError(null)
    } else {
      setHoldsError(getErrorMessage(holdResult.reason))
    }
  }, [user?.id])

  const refreshOfflineSales = useCallback(async () => {
    if (!user?.id) return

    try {
      setOfflineSales(await getOfflineSales(user.id))
    } catch (error) {
      setNotice(getErrorMessage(error))
    }
  }, [user?.id])

  const syncOfflineQueue = useCallback(async () => {
    if (!user?.id || typeof navigator === 'undefined' || !navigator.onLine || queueSyncInProgress.current) return

    queueSyncInProgress.current = true

    try {
      const results = await syncOfflineSaleQueue(user.id, syncOfflineSale)
      const syncedCount = results.filter(entry => entry.status === 'synced').length

      if (syncedCount > 0) {
        setNotice(`${syncedCount} offline sale${syncedCount === 1 ? '' : 's'} synced successfully.`)

        try {
          const latestBootstrap = await getPosBootstrap()

          setBootstrap(latestBootstrap)
          setIsUsingCachedCatalog(false)
          setApiError(null)
          await cachePosBootstrap(user.id, latestBootstrap)
        } catch (error) {
          setApiError(`Offline sales synced, but current stock could not be refreshed: ${getErrorMessage(error)}`)
        }
      }

      await refreshOfflineSales()
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        router.replace('/pages/auth/login')
      } else {
        setNotice(getErrorMessage(error))
      }
    } finally {
      queueSyncInProgress.current = false
    }
  }, [refreshOfflineSales, router, user?.id])

  useEffect(() => {
    void Promise.resolve().then(refreshOfflineSales)
  }, [refreshOfflineSales])

  useEffect(() => {
    const handleOnline = () => {
      setIsOnline(true)
      void syncOfflineQueue()
    }

    const handleOffline = () => setIsOnline(false)

    window.addEventListener('online', handleOnline)
    window.addEventListener('offline', handleOffline)
    void Promise.resolve().then(() => {
      setIsOnline(navigator.onLine)
      if (navigator.onLine) void syncOfflineQueue()
    })

    return () => {
      window.removeEventListener('online', handleOnline)
      window.removeEventListener('offline', handleOffline)
    }
  }, [syncOfflineQueue])

  useEffect(() => {
    let active = true

    if (!getAccessToken()) {
      router.replace('/pages/auth/login')

      return () => {
        active = false
      }
    }

    Promise.allSettled([getPosBootstrap(), getOpenCashierShifts(), getHeldPosCarts()]).then(async results => {
      if (!active) return

      const [bootstrapResult, shiftResult, holdResult] = results

      if (bootstrapResult.status === 'fulfilled') {
        setBootstrap(bootstrapResult.value)
        setIsUsingCachedCatalog(false)

        if (user?.id) {
          void cachePosBootstrap(user.id, bootstrapResult.value).catch(error => {
            if (active) setNotice(`POS catalog loaded, but could not be cached for offline use: ${getErrorMessage(error)}`)
          })
        }

        const base = bootstrapResult.value.currencies.find(item => item.is_base)

        setCurrencyCode(base?.code ?? bootstrapResult.value.currencies[0]?.code ?? '')
      } else {
        const error = bootstrapResult.reason

        if (error instanceof ApiError && error.status === 401) {
          router.replace('/pages/auth/login')

          return
        }

        const cachedCatalog = user?.id ? await getCachedPosBootstrap(user.id).catch(() => null) : null

        if (!active) return

        if (active && cachedCatalog) {
          setBootstrap(cachedCatalog.bootstrap)
          setIsUsingCachedCatalog(true)
          const base = cachedCatalog.bootstrap.currencies.find(item => item.is_base)

          setCurrencyCode(base?.code ?? cachedCatalog.bootstrap.currencies[0]?.code ?? '')
          setApiError(`Offline mode: using the catalog saved ${new Date(cachedCatalog.cached_at).toLocaleString('en-GH')}.`)
        } else {
          setApiError(getErrorMessage(error))
        }
      }

      if (shiftResult.status === 'fulfilled') {
        setShift(shiftResult.value.data.find(item => item.cashier_id === user?.id) ?? null)
      } else {
        setShiftError(getErrorMessage(shiftResult.reason))
      }

      if (holdResult.status === 'fulfilled') {
        setHeldCarts(holdResult.value.data)
      } else {
        setHoldsError(getErrorMessage(holdResult.reason))
      }

      setIsLoading(false)
    })

    return () => {
      active = false
    }
  }, [router, user?.id])

  useEffect(() => {
    const trimmedQuery = customerQuery.trim()

    if (trimmedQuery.length < 2) return

    let active = true

    const timeout = window.setTimeout(() => {
      getPosCustomers(trimmedQuery)
        .then(result => {
          if (active) {
            setCustomerResults(result.data)
            setCustomerError(null)
          }
        })
        .catch(error => {
          if (active) setCustomerError(getErrorMessage(error))
        })
    }, 250)

    return () => {
      active = false
      window.clearTimeout(timeout)
    }
  }, [customerQuery])

  const refreshCatalog = async () => {
    setIsRefreshing(true)
    setApiError(null)

    try {
      const nextBootstrap = await getPosBootstrap()

      setBootstrap(nextBootstrap)
      setIsUsingCachedCatalog(false)

      if (user?.id) {
        void cachePosBootstrap(user.id, nextBootstrap).catch(error => {
          setNotice(`Catalog refreshed, but could not be cached for offline use: ${getErrorMessage(error)}`)
        })
      }

      if (!nextBootstrap.currencies.some(item => item.code === currencyCode)) {
        setCurrencyCode(nextBootstrap.currencies.find(item => item.is_base)?.code ?? '')
      }

      await refreshLists()
    } catch (error) {
      setApiError(getErrorMessage(error))
    } finally {
      setIsRefreshing(false)
    }
  }

  const addToCart = (item: CatalogItem) => {
    if (activeHold) return

    const available = itemStock(item)

    if (available <= 0) return

    setNotice(null)
    const existing = cart.find(line => line.item.key === item.key)

    if (existing) {
      if (existing.quantity + 1 > available) {
        setNotice(`Only ${available} ${item.product.unit} available for ${itemName(item)}.`)

        return
      }

      setCart(current =>
        current.map(line => (line.item.key === item.key ? { ...line, quantity: line.quantity + 1 } : line))
      )

      return
    }

    setCart(current => [...current, { item, quantity: 1 }])
  }

  const addScannedItem = (event: KeyboardEvent<HTMLInputElement>) => {
    if (event.key !== 'Enter') return

    const scannedCode = query.trim().toLowerCase()

    if (!scannedCode) return

    const match = catalog.find(item =>
      [item.variant?.barcode, item.variant?.sku, item.product.barcode, item.product.sku]
        .filter((value): value is string => Boolean(value))
        .some(value => value.toLowerCase() === scannedCode)
    )

    if (match) {
      addToCart(match)
      setQuery('')
    } else {
      setNotice(`No product matched barcode or SKU “${query.trim()}”.`)
    }
  }

  const changeQuantity = (key: string, quantity: number) => {
    const line = cart.find(item => item.item.key === key)

    if (!line) return

    if (quantity <= 0) {
      setCart(current => current.filter(item => item.item.key !== key))

      return
    }

    if (quantity > itemStock(line.item)) {
      setNotice(`Only ${itemStock(line.item)} ${line.item.product.unit} available for ${itemName(line.item)}.`)

      return
    }

    setNotice(null)
    setCart(current => current.map(item => (item.item.key === key ? { ...item, quantity } : item)))
  }

  const beginCheckout = () => {
    if (!canCheckout || !selectedCurrency) return
    setCheckoutError(null)
    setQueuedOrderId(null)
    setPointsToRedeem('')
    setPaymentLines([{ method: 'cash', currencyCode, amount: (totalCents / 100).toFixed(2), reference: '' }])
    setIsCheckoutOpen(true)
  }

  const submitCheckout = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setCheckoutError(null)
    const validPayments = paymentLines.filter(line => Number(line.amount) > 0)

    if (pointsValue > 0 && (loyaltyLoading || !loyaltySummary || invalidRedemption)) {
      setCheckoutError('Choose a valid loyalty redemption within the customer balance and sale total.')

      return
    }

    if ((validPayments.length === 0 && balanceDueBaseCents > 0) || paymentTotalBaseCents !== balanceDueBaseCents) {
      setCheckoutError(`Payment amounts must cover the remaining ${formatMoneyText(balanceDueBaseCents / 100, baseCurrencyCode)} after loyalty redemption.`)

      return
    }

    if (!bootstrap) return

    setIsWorking(true)

    try {
      const completedSale = await checkoutPosSale({
        store_location_id: bootstrap.location.id,
        currency: currencyCode,
        ...(customer ? {
          customer_id: customer.id,
          customer_name: customer.name,
          ...(customer.phone ? { customer_phone: customer.phone } : {}),
        } : walkInCustomerDetails),
        ...(pointsValue > 0 ? { points_to_redeem: pointsToRedeem } : {}),
        ...(activeHold ? { pos_hold_id: activeHold.id } : {
          items: cart.map(line => ({
            product_id: line.item.product.id,
            ...(line.item.variant ? { product_variant_id: line.item.variant.id } : {}),
            quantity: line.quantity,
          })),
        }),
        ...(validPayments.length > 0 ? {
          payments: validPayments.map(payment => ({
            method: payment.method,
            amount: Number(payment.amount).toFixed(2),
            currency_code: payment.currencyCode,
            ...(payment.reference.trim() ? { reference: payment.reference.trim() } : {}),
          })),
        } : {}),
      })

      setSale(completedSale)
      setQueuedOrderId(null)
      setIsCheckoutOpen(false)
      setIsSaleCompleteOpen(true)
      setCart([])
      setActiveHold(null)
      void selectPosCustomer(null)
      setCustomerQuery('')
      setWalkInDetailsOpen(false)
      setWalkInName('')
      setWalkInPhone('')
      setQuery('')
      setNotice(null)

      try {
        const nextBootstrap = await getPosBootstrap()

        setBootstrap(nextBootstrap)
        setIsUsingCachedCatalog(false)
        setApiError(null)

        if (user?.id) {
          void cachePosBootstrap(user.id, nextBootstrap).catch(error => {
            setNotice(`Stock refreshed, but could not be cached for offline use: ${getErrorMessage(error)}`)
          })
        }

        await refreshLists()
      } catch (error) {
        setApiError(`Sale completed, but the POS could not refresh its stock: ${getErrorMessage(error)}`)
      }
    } catch (error) {
      if (error instanceof ApiError && error.status === 401) {
        router.replace('/pages/auth/login')

        return
      }

      const offlineReady =
        !isCashier &&
        !activeHold &&
        pointsValue === 0 &&
        currencyCode === 'GHS' &&
        validPayments.length > 0 &&
        validPayments.every(payment => payment.currencyCode === 'GHS')

      if (isConnectivityError(error) && offlineReady && user?.id) {
        const clientOrderId = crypto.randomUUID()

        const payload: OfflineSalePayload = {
          client_order_id: clientOrderId,
          catalog_snapshot_id: bootstrap.catalog_snapshot_id,
          client_completed_at: new Date().toISOString(),
          store_location_id: bootstrap.location.id,
          ...(customer
            ? {
                customer_id: customer.id,
                customer_name: customer.name,
                ...(customer.phone ? { customer_phone: customer.phone } : {}),
                ...(customer.email ? { customer_email: customer.email } : {})
              }
            : walkInCustomerDetails),
          currency: 'GHS',
          payments: validPayments.map(payment => ({
            method: payment.method,
            amount: Number(payment.amount).toFixed(2),
            ...(payment.reference.trim() ? { reference: payment.reference.trim() } : {})
          })),
          items: cart.map(line => ({
            product_id: line.item.product.id,
            ...(line.item.variant ? { product_variant_id: line.item.variant.id } : {}),
            quantity: line.quantity
          }))
        }

        try {
          await addOfflineSale(user.id, payload)
          setQueuedOrderId(clientOrderId)
          setSale(null)
          setIsCheckoutOpen(false)
          setIsSaleCompleteOpen(true)
          setCart([])
          setActiveHold(null)
          void selectPosCustomer(null)
          setCustomerQuery('')
          setWalkInDetailsOpen(false)
          setWalkInName('')
          setWalkInPhone('')
          setQuery('')
          setNotice('Sale stored on this device. It is not in the server ledger until synchronization succeeds.')
          setIsOnline(false)
          void refreshOfflineSales()

          return
        } catch (storageError) {
          setCheckoutError(
            `The network is unavailable and the sale could not be saved to this device: ${getErrorMessage(storageError)}`
          )
          setIsCheckoutOpen(true)

          return
        }
      }

      if (isConnectivityError(error)) {
        setIsOnline(false)

        const reason = isCashier
          ? 'Offline checkout is disabled for cashier accounts so sales remain tied to an open cashier shift.'
          : activeHold
            ? 'Held baskets cannot be queued offline.'
            : pointsValue > 0
              ? 'Loyalty redemption cannot be queued offline.'
              : currencyCode !== 'GHS' || validPayments.some(payment => payment.currencyCode !== 'GHS')
                ? 'Offline sales currently support GHS payments only.'
                : !user?.id
                  ? 'Your account could not be verified for device-local storage.'
                  : 'This sale could not be saved to the device.'

        setCheckoutError(`Network unavailable. ${reason} Keep this checkout open and retry when connected.`)
        setIsCheckoutOpen(true)

        return
      }

      setCheckoutError(getErrorMessage(error))
      setIsCheckoutOpen(true)
    } finally {
      setIsWorking(false)
    }
  }

  const holdCurrentCart = async () => {
    if (!bootstrap || !cart.length || isWorking) return
    setIsWorking(true)
    setNotice(null)

    try {
      const hold = await createPosHold({
        store_location_id: bootstrap.location.id,
        currency: currencyCode,
        ...(customer ? { customer_id: customer.id } : {}),
        items: cart.map(line => ({
          product_id: line.item.product.id,
          ...(line.item.variant ? { product_variant_id: line.item.variant.id } : {}),
          quantity: line.quantity,
        })),
      })

      setCart([])
      void selectPosCustomer(null)
      setCustomerQuery('')
      setWalkInDetailsOpen(false)
      setWalkInName('')
      setWalkInPhone('')
      setActiveHold(null)
      setNotice(`Sale held as ${hold.hold_number}.`)
      await refreshLists()
    } catch (error) {
      setNotice(getErrorMessage(error))
    } finally {
      setIsWorking(false)
    }
  }

  const resumeHold = (hold: PosHold) => {
    const restoredCart = hold.items.flatMap(heldItem => {
      const item = catalog.find(candidate =>
        candidate.product.id === heldItem.product_id &&
        (candidate.variant?.id ?? null) === heldItem.product_variant_id
      )

      return item ? [{ item, quantity: Number(heldItem.quantity) }] : []
    })

    if (restoredCart.length !== hold.items.length) {
      setNotice('This held basket contains a product that is no longer available in the POS catalog.')

      return
    }

    setCart(restoredCart)
    setActiveHold(hold)
    setCurrencyCode(hold.currency)
    void selectPosCustomer(hold.customer ?? null)
    setCustomerQuery('')
    setWalkInDetailsOpen(false)
    setWalkInName('')
    setWalkInPhone('')
    setQuery('')
    setIsHoldsOpen(false)
    setNotice(`Resumed ${hold.hold_number}. Checkout will revalidate current prices, tax, and stock.`)
  }

  const cancelHold = async (hold: PosHold) => {
    setIsWorking(true)

    try {
      await cancelPosHold(hold.id)
      setHeldCarts(current => current.filter(item => item.id !== hold.id))

      if (activeHold?.id === hold.id) {
        setActiveHold(null)
        setCart([])
      }
    } catch (error) {
      setHoldsError(getErrorMessage(error))
    } finally {
      setIsWorking(false)
    }
  }

  const submitOpenShift = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!bootstrap) return
    setIsWorking(true)
    setShiftError(null)

    try {
      const opened = await openCashierShift(openingFloat, bootstrap.location.id)

      setShift({ ...opened.shift, cash_summary: opened.cash_summary })
      setIsOpenShiftOpen(false)
      setOpeningFloat('0.00')
      setNotice(`Shift ${opened.shift.shift_number} is open.`)
      await refreshLists()
    } catch (error) {
      setShiftError(getErrorMessage(error))
    } finally {
      setIsWorking(false)
    }
  }

  const submitCloseShift = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!shift) return
    setIsWorking(true)
    setShiftError(null)

    try {
      const closed = await closeCashierShift(shift.id, countedCash, closingNote.trim() || undefined)

      setShift({ ...closed.shift, cash_summary: closed.cash_summary })
      setIsCloseShiftOpen(false)
      setCart([])
      setActiveHold(null)
      setClosingNote('')
      setNotice(`Shift closed. Cash difference: ${formatMoneyText(Number(closed.cash_summary.difference ?? 0), baseCurrency?.code ?? currencyCode)}.`)
      await refreshLists()
    } catch (error) {
      setShiftError(getErrorMessage(error))
    } finally {
      setIsWorking(false)
    }
  }

  const visibleCatalog = useMemo(() => {
    const searchTerm = query.trim().toLowerCase()

    const items = catalog.filter(item => {
      if (!searchTerm) return true

      return [
        itemName(item),
        item.product.sku,
        item.variant?.sku,
        item.product.barcode,
        item.variant?.barcode,
      ]
        .filter((value): value is string => Boolean(value))
        .some(value => value.toLowerCase().includes(searchTerm))
    })

    return items
  }, [catalog, query])

  if (isLoading && !bootstrap) {
    return (
      <div aria-label='Loading point of sale' className='flex flex-col gap-6'>
        <div className='flex items-end justify-between gap-4'>
          <div className='flex flex-col gap-2'>
            <Skeleton className='h-4 w-28' />
            <Skeleton className='h-9 w-48' />
          </div>
          <Skeleton className='h-9 w-40' />
        </div>
        <div className='grid gap-4 xl:grid-cols-[minmax(0,1.4fr)_minmax(360px,0.8fr)]'>
          <Skeleton className='h-[70vh] rounded-xl' />
          <Skeleton className='h-[70vh] rounded-xl' />
        </div>
      </div>
    )
  }

  if (!bootstrap) {
    return (
      <Alert variant='destructive'>
        <AlertCircle />
        <AlertTitle>Point of sale is unavailable</AlertTitle>
        <AlertDescription>{apiError ?? 'The POS could not load its product catalog.'}</AlertDescription>
        <div className='mt-3'>
          <Button variant='outline' onClick={() => void refreshCatalog()} disabled={isRefreshing}>
            {isRefreshing ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <RefreshCw data-icon='inline-start' />}
            Retry
          </Button>
        </div>
      </Alert>
    )
  }

  return (
    <div className='flex flex-col gap-5 pb-8'>
      <div className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <div className='mb-2 flex items-center gap-2 text-xs text-muted-foreground'>
            <span className='size-2 rounded-full bg-primary' />
            {bootstrap.location.name} <span aria-hidden='true'>/</span> Register
          </div>
          <h1 className='font-heading text-3xl font-semibold tracking-tight' data-tour='pos-heading'>Point of sale</h1>
          <p className='mt-1 text-sm text-muted-foreground'>Scan or search products, build a basket, and take payment.</p>
        </div>
        <div className='flex flex-wrap items-center gap-2'>
          <Badge variant={isOnline ? 'secondary' : 'destructive'} className='h-9 gap-2 px-3'>
            {isOnline ? <CloudUpload data-icon='inline-start' /> : <CloudOff data-icon='inline-start' />}
            {isOnline ? 'Online' : 'Offline'} · {offlineSales.filter(entry => entry.status !== 'synced').length} queued
          </Badge>
          <Button variant='outline' onClick={() => setIsOfflineQueueOpen(true)}>
            Offline queue
          </Button>
          {shift?.status === 'open' ? (
            <Badge variant='secondary' className='h-9 gap-2 px-3'>
              <Clock3 data-icon='inline-start' />
              Shift open · {shift.shift_number}
            </Badge>
          ) : (
            <Button variant='outline' onClick={() => setIsOpenShiftOpen(true)}>
              <Clock3 data-icon='inline-start' />
              Open shift
            </Button>
          )}
          {shift?.status === 'open' && (
            <Button
              variant='outline'
              disabled={cart.length > 0 || isWorking}
              title={cart.length > 0 ? 'Hold or remove the current basket before closing the shift.' : undefined}
              onClick={() => {
                setCountedCash(shift.cash_summary?.expected_cash ?? shift.expected_cash ?? '0.00')
                setIsCloseShiftOpen(true)
              }}
            >
              Close shift
            </Button>
          )}
          <Button variant='outline' onClick={() => void refreshCatalog()} disabled={isRefreshing}>
            {isRefreshing ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <RefreshCw data-icon='inline-start' />}
            Refresh stock
          </Button>
        </div>
      </div>

      {apiError && (
        <Alert variant={isUsingCachedCatalog ? 'default' : 'destructive'}>
          {isUsingCachedCatalog ? <CloudOff /> : <AlertCircle />}
          <AlertTitle>{isUsingCachedCatalog ? 'Using saved catalog' : 'Catalog refresh failed'}</AlertTitle>
          <AlertDescription>{apiError}</AlertDescription>
        </Alert>
      )}
      {shiftError && (
        <Alert variant='destructive'>
          <AlertCircle />
          <AlertTitle>Cashier shift could not be loaded or updated</AlertTitle>
          <AlertDescription>{shiftError}</AlertDescription>
        </Alert>
      )}
      {holdsError && (
        <Alert variant='destructive'>
          <AlertCircle />
          <AlertTitle>Held baskets could not be loaded</AlertTitle>
          <AlertDescription>{holdsError}</AlertDescription>
        </Alert>
      )}
      {notice && (
        <Alert>
          <AlertDescription className='flex items-center justify-between gap-3'>
            <span>{notice}</span>
            <Button aria-label='Dismiss message' variant='ghost' size='icon-sm' onClick={() => setNotice(null)}>
              <X />
            </Button>
          </AlertDescription>
        </Alert>
      )}
      {isCashier && !shift && (
        <Alert>
          <Clock3 />
          <AlertTitle>Open a cashier shift to start selling</AlertTitle>
          <AlertDescription>
            Enter the opening cash float first. Checkout and held baskets are disabled until your shift is open.
          </AlertDescription>
          <div className='mt-3'>
            <Button size='sm' onClick={() => setIsOpenShiftOpen(true)}>
              Open shift
            </Button>
          </div>
        </Alert>
      )}
      {isCashier && !isOnline && (
        <Alert variant='destructive'>
          <CloudOff />
          <AlertTitle>Cashier checkout is paused while offline</AlertTitle>
          <AlertDescription>
            Offline queueing is disabled for cashier accounts because the server must attach each tender to an open shift. Reconnect before completing a cashier sale.
          </AlertDescription>
        </Alert>
      )}

      <div className='grid min-h-0 gap-4 xl:grid-cols-[minmax(0,1.4fr)_minmax(360px,0.8fr)]'>
        <Card className='min-w-0'>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'>
              <Package className='text-primary' />
              Product catalog
            </CardTitle>
            <CardDescription>
              {bootstrap.products.length} products · stock for {bootstrap.location.name}{isUsingCachedCatalog ? ' · saved snapshot' : ''}
            </CardDescription>
            <CardAction>
              <Badge variant='outline'>{bootstrap.catalog_snapshot_id.slice(0, 8)}</Badge>
            </CardAction>
          </CardHeader>
          <CardContent className='flex flex-col gap-4'>
            <div className='grid gap-3 sm:grid-cols-[minmax(0,1fr)_180px]'>
              <InputGroup>
                <InputGroupAddon>
                  <Search aria-hidden='true' />
                </InputGroupAddon>
                <InputGroupInput
                  data-tour='pos-product-search'
                  ref={searchRef}
                  autoFocus
                  value={query}
                  onChange={event => setQuery(event.target.value)}
                  onKeyDown={addScannedItem}
                  disabled={Boolean(activeHold)}
                  placeholder='Search product, SKU, or scan barcode'
                  aria-label='Search or scan a product'
                />
                <InputGroupAddon align='inline-end'>
                  <Barcode aria-hidden='true' />
                </InputGroupAddon>
              </InputGroup>
              <Select value={currencyCode} onValueChange={value => value && !activeHold && setCurrencyCode(value)} disabled={Boolean(activeHold)}>
                <SelectTrigger aria-label='Sale currency' className='w-full'>
                  <SelectValue placeholder='Currency' />
                </SelectTrigger>
                <SelectContent>
                  <SelectGroup>
                    {bootstrap.currencies.map(currency => (
                      <SelectItem key={currency.code} value={currency.code}>
                        {currency.code} · {currency.name}
                      </SelectItem>
                    ))}
                  </SelectGroup>
                </SelectContent>
              </Select>
            </div>

            {activeHold && (
              <Alert>
                <Pause />
                <AlertTitle>Resumed basket {activeHold.hold_number}</AlertTitle>
                <AlertDescription>Prices, tax, and stock are revalidated when this basket is checked out.</AlertDescription>
              </Alert>
            )}

            <ScrollArea className='h-[52vh] min-h-80 pr-3'>
              {visibleCatalog.length > 0 ? (
                <div className='grid gap-3 sm:grid-cols-2 2xl:grid-cols-3'>
                  {visibleCatalog.map(item => {
                    const available = itemStock(item)
                    const quantityInCart = cart.find(line => line.item.key === item.key)?.quantity ?? 0

                    return (
                      <Button
                        key={item.key}
                        variant='outline'
                        className='h-auto min-h-28 w-full justify-start p-0 text-left'
                        disabled={activeHold !== null || available <= 0}
                        onClick={() => addToCart(item)}
                      >
                        <div className='flex min-h-28 w-full items-stretch gap-3 p-2.5'>
                          <ProductImage name={itemName(item)} src={item.product.image?.url} alt={item.product.image?.alt_text} className='size-20 rounded-md' iconClassName='size-8' />
                          <div className='flex min-w-0 flex-1 flex-col justify-between gap-2 py-0.5'>
                            <div className='flex items-start justify-between gap-2'>
                              <span className='line-clamp-2 text-sm font-medium leading-snug'>{itemName(item)}</span>
                              {quantityInCart > 0 && <Badge variant='secondary'>{quantityInCart}</Badge>}
                            </div>
                            <div className='flex items-end justify-between gap-2'>
                              <div className='min-w-0'>
                                <p className='font-mono text-sm font-semibold tabular-nums'>
                                  {formatMoney(itemPrice(item, currencyCode), currencyCode)}
                                </p>
                                <p className='truncate text-xs text-muted-foreground'>
                                  {item.variant?.sku ?? item.product.sku}
                                </p>
                              </div>
                              <Badge variant={available > 0 ? 'outline' : 'destructive'}>
                                {available > 0 ? `${available} ${item.product.unit}` : 'Out of stock'}
                              </Badge>
                            </div>
                          </div>
                        </div>
                      </Button>
                    )
                  })}
                </div>
              ) : (
                <div className='flex min-h-64 flex-col items-center justify-center gap-2 text-center'>
                  <Package className='text-muted-foreground' />
                  <p className='text-sm font-medium'>No matching products</p>
                  <p className='text-xs text-muted-foreground'>Try a product name, SKU, or barcode.</p>
                </div>
              )}
            </ScrollArea>
          </CardContent>
        </Card>

        <Card className='min-w-0' data-tour='pos-current-sale'>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'>
              <ShoppingCart className='text-primary' />
              Current sale
            </CardTitle>
            <CardDescription>
              {totalQuantity} {totalQuantity === 1 ? 'item' : 'items'} · {bootstrap.location.code}
            </CardDescription>
            <CardAction>
              <Button variant='outline' size='sm' onClick={() => setIsHoldsOpen(true)}>
                <Pause data-icon='inline-start' />
                Held ({heldCarts.length})
              </Button>
            </CardAction>
          </CardHeader>
          <CardContent className='flex h-full flex-col gap-4'>
            <div className='flex flex-col gap-2' data-tour='pos-customer'>
              <div className='flex items-center gap-2 text-sm font-medium'>
                <UserRound className='text-muted-foreground' />
                Customer <span className='font-normal text-muted-foreground'>(optional)</span>
              </div>
              {customer ? (
                <div className='flex items-center justify-between gap-2 rounded-md border p-2.5'>
                  <div className='min-w-0'>
                    <p className='truncate text-sm font-medium'>{customer.name}</p>
                    <p className='truncate text-xs text-muted-foreground'>{customer.phone ?? customer.email ?? 'Registered customer'}</p>
                  </div>
                  <Button
                    variant='ghost'
                    size='icon-sm'
                    aria-label='Remove customer'
                    disabled={Boolean(activeHold)}
                    onClick={() => void selectPosCustomer(null)}
                  >
                    <X />
                  </Button>
                </div>
              ) : (
                <Input
                  value={customerQuery}
                  onChange={event => setCustomerQuery(event.target.value)}
                  placeholder='Find customer by name or phone'
                  aria-label='Search customers'
                  disabled={Boolean(activeHold)}
                />
              )}
              {customerError && <p role='alert' className='text-xs text-destructive'>{customerError}</p>}
              {!customer && customerQuery.trim().length >= 2 && customerResults.length > 0 && (
                <div className='max-h-32 overflow-y-auto rounded-md border'>
                  {customerResults.map(result => (
                    <Button
                      key={result.id}
                      variant='ghost'
                      className='h-auto w-full justify-start rounded-none px-3 py-2 text-left'
                      onClick={() => {
                        void selectPosCustomer(result)
                        setCustomerQuery('')
                        setWalkInDetailsOpen(false)
                        setWalkInName('')
                        setWalkInPhone('')
                      }}
                    >
                      <span className='flex min-w-0 flex-col items-start'>
                        <span className='truncate text-sm'>{result.name}</span>
                        <span className='truncate text-xs text-muted-foreground'>{result.phone ?? result.email}</span>
                      </span>
                    </Button>
                  ))}
                </div>
              )}
              {!customer && (
                <div className='flex flex-col gap-2'>
                  <Button
                    type='button'
                    variant='ghost'
                    size='sm'
                    className='w-fit px-2'
                    aria-expanded={walkInDetailsOpen}
                    disabled={Boolean(activeHold)}
                    onClick={() => {
                      if (walkInDetailsOpen) {
                        setWalkInName('')
                        setWalkInPhone('')
                      }

                      setWalkInDetailsOpen(open => !open)
                    }}
                  >
                    {walkInDetailsOpen ? <X data-icon='inline-start' /> : <UserRound data-icon='inline-start' />}
                    {walkInDetailsOpen ? 'Remove walk-in details' : 'Add walk-in details'}
                  </Button>
                  {walkInDetailsOpen && (
                    <div className='flex flex-col gap-3 rounded-lg border bg-muted/20 p-3'>
                      <p className='text-xs leading-5 text-muted-foreground'>
                        Optional. These details are saved only with this sale; they do not create or link a website customer account.
                      </p>
                      <label className='flex flex-col gap-1.5 text-sm'>
                        <span className='font-medium'>Customer name</span>
                        <Input
                          autoComplete='off'
                          maxLength={255}
                          value={walkInName}
                          onChange={event => setWalkInName(event.target.value)}
                          placeholder='Name for this receipt'
                          disabled={Boolean(activeHold)}
                        />
                      </label>
                      <label className='flex flex-col gap-1.5 text-sm'>
                        <span className='font-medium'>Phone number</span>
                        <Input
                          type='tel'
                          autoComplete='off'
                          maxLength={32}
                          value={walkInPhone}
                          onChange={event => setWalkInPhone(event.target.value)}
                          placeholder='Optional contact number'
                          disabled={Boolean(activeHold)}
                        />
                      </label>
                    </div>
                  )}
                </div>
              )}
            </div>

            <Separator />

            <div className='min-h-0 flex-1'>
              {cart.length > 0 ? (
                <ScrollArea className='max-h-[34vh] pr-3'>
                  <div className='flex flex-col gap-3'>
                    {pricedLines.map(({ line, unitPrice, subtotalCents: lineSubtotal, taxCents: lineTax }) => (
                      <div key={line.item.key} className='flex flex-col gap-2 rounded-lg border p-3'>
                        <div className='flex items-start justify-between gap-3'>
                          <div className='flex min-w-0 flex-1 items-center gap-2.5'>
                            <ProductImage name={itemName(line.item)} src={line.item.product.image?.url} alt={line.item.product.image?.alt_text} className='size-11 rounded' iconClassName='size-5' />
                            <div className='min-w-0'>
                              <p className='line-clamp-2 text-sm font-medium'>{itemName(line.item)}</p>
                              <p className='mt-0.5 text-xs text-muted-foreground'>
                                {formatMoney(unitPrice, currencyCode)} / {line.item.product.unit}
                              </p>
                            </div>
                          </div>
                          <Button
                            variant='ghost'
                            size='icon-sm'
                            aria-label={`Remove ${itemName(line.item)}`}
                            disabled={Boolean(activeHold)}
                            onClick={() => changeQuantity(line.item.key, 0)}
                          >
                            <Trash2 />
                          </Button>
                        </div>
                        <div className='flex items-center justify-between gap-3'>
                          <div className='flex items-center gap-1'>
                            <Button
                              variant='outline'
                              size='icon-sm'
                              aria-label={`Decrease ${itemName(line.item)} quantity`}
                              disabled={Boolean(activeHold)}
                              onClick={() => changeQuantity(line.item.key, line.quantity - 1)}
                            >
                              <Minus />
                            </Button>
                            <Input
                              className='h-8 w-20 text-center tabular-nums'
                              type='number'
                              min='0.001'
                              max={itemStock(line.item)}
                              step='0.001'
                              value={line.quantity}
                              aria-label={`${itemName(line.item)} quantity`}
                              disabled={Boolean(activeHold)}
                              onChange={event => changeQuantity(line.item.key, Number(event.target.value))}
                            />
                            <Button
                              variant='outline'
                              size='icon-sm'
                              aria-label={`Increase ${itemName(line.item)} quantity`}
                              disabled={Boolean(activeHold) || line.quantity >= itemStock(line.item)}
                              onClick={() => changeQuantity(line.item.key, line.quantity + 1)}
                            >
                              <Plus />
                            </Button>
                          </div>
                          <div className='text-right'>
                            <p className='font-mono text-sm font-semibold tabular-nums'>
                              {formatMoney((lineSubtotal + lineTax) / 100, currencyCode)}
                            </p>
                            {lineTax > 0 && (
                              <p className='text-xs text-muted-foreground'>
                                Incl. tax {formatMoney(lineTax / 100, currencyCode)}
                              </p>
                            )}
                          </div>
                        </div>
                      </div>
                    ))}
                  </div>
                </ScrollArea>
              ) : (
                <div className='flex min-h-48 flex-col items-center justify-center gap-2 text-center'>
                  <ShoppingCart className='text-muted-foreground' />
                  <p className='text-sm font-medium'>Basket is empty</p>
                  <p className='text-xs text-muted-foreground'>Select a product or scan its barcode to begin.</p>
                </div>
              )}
            </div>

            {notice && <p className='text-xs text-muted-foreground'>{notice}</p>}

            <div className='flex flex-col gap-2 rounded-lg bg-muted/50 p-3'>
              <div className='flex justify-between gap-3 text-sm'>
                <span className='text-muted-foreground'>Subtotal</span>
                <span className='font-mono tabular-nums'>{formatMoney(subtotalCents / 100, currencyCode)}</span>
              </div>
              <div className='flex justify-between gap-3 text-sm'>
                <span className='text-muted-foreground'>Tax</span>
                <span className='font-mono tabular-nums'>{formatMoney(taxCents / 100, currencyCode)}</span>
              </div>
              <Separator />
              <div className='flex items-baseline justify-between gap-3'>
                <span className='font-semibold'>Total due</span>
                <span className='font-mono text-xl font-semibold tabular-nums'>
                  {formatMoney(totalCents / 100, currencyCode)}
                </span>
              </div>
            </div>

            {notice?.startsWith('Only ') && <p role='alert' className='text-xs text-destructive'>{notice}</p>}
            <div className='grid grid-cols-2 gap-2'>
              <Button
                variant='outline'
                disabled={!cart.length || isWorking || (isCashier && !shift)}
                onClick={() => void holdCurrentCart()}
              >
                {isWorking ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Pause data-icon='inline-start' />}
                Hold sale
              </Button>
              <Button data-tour='pos-checkout' disabled={!canCheckout || isWorking} onClick={beginCheckout}>
                <CreditCard data-icon='inline-start' />
                Checkout
              </Button>
            </div>
            {activeHold && (
              <Button variant='ghost' disabled={isWorking} onClick={() => void cancelHold(activeHold)}>
                Cancel held basket
              </Button>
            )}
          </CardContent>
        </Card>
      </div>

      {sale && (
        <div id='pos-print-receipt' className='hidden text-sm print:block' style={{ width: branding.receipt_paper_width }}>
          <div className='text-center'>
            {branding.receipt_show_logo && branding.logo_url && (
              <img src={branding.logo_url} alt='' className='mx-auto mb-2 max-h-16 max-w-full object-contain' />
            )}
            <p className='text-lg font-semibold'>{branding.business_name}</p>
            {branding.legal_name && <p className='text-xs'>{branding.legal_name}</p>}
            <p className='text-xs'>{branding.receipt_heading}</p>
            {branding.receipt_show_business_contact && (
              <div className='mt-1 text-xs'>
                {branding.business_address && <p>{branding.business_address}</p>}
                {[branding.business_city, branding.business_region, branding.business_country].filter(Boolean).length > 0 && (
                  <p>{[branding.business_city, branding.business_region, branding.business_country].filter(Boolean).join(', ')}</p>
                )}
                {branding.business_phone && <p>{branding.business_phone}</p>}
                {branding.business_email && <p>{branding.business_email}</p>}
                {branding.business_website && <p>{branding.business_website}</p>}
                {branding.business_tax_id && <p>Tax ID: {branding.business_tax_id}</p>}
              </div>
            )}
          </div>
          <Separator className='my-3' />
          <div className='flex flex-col gap-1 text-xs'>
            <div className='flex justify-between gap-2'><span>Sale</span><span>{sale.sale_number}</span></div>
            <div className='flex justify-between gap-2'><span>Date</span><span>{new Intl.DateTimeFormat('en-GH', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date())}</span></div>
            {branding.receipt_show_cashier && <div className='flex justify-between gap-2'><span>Cashier</span><span>{user?.name ?? 'Staff'}</span></div>}
            {branding.receipt_show_customer && (
              <>
                <div className='flex justify-between gap-2'><span>Customer</span><span>{sale.customer_name ?? 'Walk-in'}</span></div>
                {sale.customer_phone && <div className='flex justify-between gap-2'><span>Phone</span><span>{sale.customer_phone}</span></div>}
              </>
            )}
          </div>
          <Separator className='my-3' />
          <div className='flex flex-col gap-2'>
            {sale.items.map(item => (
              <div key={item.id}>
                <div className='flex justify-between gap-2'>
                  <span>{item.product_name} × {item.quantity}</span>
                  <span>{formatMoney(Number(item.line_total), sale.currency)}</span>
                </div>
                {branding.receipt_show_tax_breakdown && item.tax_breakdown.map(tax => (
                  <div key={`${item.id}-${tax.code}`} className='flex justify-between gap-2 pl-2 text-xs'>
                    <span>{tax.name} ({tax.rate}%)</span>
                    <span>{formatMoney(Number(tax.amount), sale.currency)}</span>
                  </div>
                ))}
              </div>
            ))}
          </div>
          <Separator className='my-3' />
          <div className='flex flex-col gap-1'>
            <div className='flex justify-between gap-2'><span>Subtotal</span><span>{formatMoney(Number(sale.subtotal), sale.currency)}</span></div>
            <div className='flex justify-between gap-2'><span>Tax</span><span>{formatMoney(Number(sale.tax_total), sale.currency)}</span></div>
            <div className='flex justify-between gap-2 font-semibold'><span>Total</span><span>{formatMoney(Number(sale.total), sale.currency)}</span></div>
          </div>
          <Separator className='my-3' />
          {branding.receipt_show_payment_details && (
            <div className='flex flex-col gap-1 text-xs'>
              {sale.payments.map((payment, index) => (
                <div key={`${payment.method}-${index}`} className='flex justify-between gap-2'>
                  <span>{payment.method.replace(/_/g, ' ')}</span>
                  <span>{formatMoney(Number(payment.amount), payment.currency_code)}</span>
                </div>
              ))}
            </div>
          )}
          {branding.receipt_tax_notice && <p className='mt-4 text-center text-xs'>{branding.receipt_tax_notice}</p>}
          {branding.receipt_footer && <p className='mt-2 text-center text-xs'>{branding.receipt_footer}</p>}
        </div>
      )}

      <Dialog open={isCheckoutOpen} onOpenChange={setIsCheckoutOpen}>
        <DialogContent className='flex max-h-[calc(100dvh-2rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-2xl'>
          <DialogHeader className='shrink-0 border-b px-5 py-4 pr-12'>
            <DialogTitle>Record payment</DialogTitle>
            <DialogDescription>
              Record one or more tenders. Payment providers are not charged from this screen; verify card or mobile-money payments externally and enter a reference.
            </DialogDescription>
          </DialogHeader>
          <form className='flex min-h-0 flex-col overflow-hidden' onSubmit={submitCheckout}>
            <FieldGroup className='min-h-0 flex-1 gap-3 overflow-y-auto px-5 py-4 sm:gap-4'>
              <div className='flex items-center justify-between gap-4 rounded-lg bg-muted/50 p-3'>
                <div>
                  <div className='text-sm text-muted-foreground'>Amount due</div>
                  <div className='mt-1 text-xs text-muted-foreground'>
                    {customer?.name ?? 'Walk-in customer'} · {bootstrap.location.name}
                  </div>
                </div>
                <div className='shrink-0 text-right font-mono text-2xl font-semibold tabular-nums'>
                  {formatMoney(totalCents / 100, currencyCode)}
                </div>
              </div>

              {loyaltyLoading && customer && (
                <div className='flex items-center gap-2 text-sm text-muted-foreground'><LoaderCircle className='animate-spin' />Loading customer rewards…</div>
              )}
              {loyaltyError && <Alert variant='destructive'><AlertCircle /><AlertDescription>{loyaltyError}</AlertDescription></Alert>}
              {customer && loyaltySummary && (
                <div className='flex flex-col gap-3 rounded-lg border p-3'>
                  <div className='flex items-center justify-between gap-3'>
                    <div><p className='text-sm font-medium'>Loyalty balance</p><p className='text-xs text-muted-foreground'>{Number(loyaltySummary.points_balance).toLocaleString('en-GH', { maximumFractionDigits: 3 })} points available</p></div>
                    <Badge variant={loyaltySummary.is_enabled && pointsRate > 0 ? 'secondary' : 'outline'}>
                      {loyaltySummary.is_enabled && pointsRate > 0 ? 'Redemption available' : loyaltySummary.is_enabled ? 'Redemption not configured' : 'Program paused'}
                    </Badge>
                  </div>
                  {loyaltySummary.is_enabled && pointsRate > 0 && (
                    <Field>
                      <FieldLabel htmlFor='points-to-redeem'>Redeem points</FieldLabel>
                      <Input
                        id='points-to-redeem'
                        type='number'
                        min='0'
                        max={maximumRedeemablePoints}
                        step='0.001'
                        value={pointsToRedeem}
                        disabled={loyaltyLoading || maximumRedeemablePoints <= 0}
                        onChange={event => changePointsToRedeem(event.target.value)}
                      />
                      <FieldDescription>
                        {pointsValue > 0
                          ? `Discount: ${formatMoney(redemptionCurrencyCents / 100, currencyCode)} · Remaining: ${formatMoney(Math.max(0, totalCents - redemptionCurrencyCents) / 100, currencyCode)}`
                          : 'Enter points to apply them as a separate tender.'}
                      </FieldDescription>
                      {invalidRedemption && <p role='alert' className='text-xs text-destructive'>Redemption exceeds the available points or this sale total.</p>}
                    </Field>
                  )}
                </div>
              )}

              {paymentLines.map((payment, index) => (
                <div key={index} className='flex flex-col gap-3 rounded-lg border bg-card p-3'>
                  <div className='grid grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)_auto] items-end gap-2'>
                    <Field className='flex-1 gap-2'>
                      <FieldLabel htmlFor={`payment-method-${index}`}>Tender {index + 1}</FieldLabel>
                      <Select
                        value={payment.method}
                        onValueChange={value => {
                            if (isPaymentMethod(value)) {
                            setPaymentLines(current => current.map((item, lineIndex) =>
                                lineIndex === index ? { ...item, method: value } : item
                            ))
                          }
                        }}
                      >
                        <SelectTrigger id={`payment-method-${index}`} className='w-full'>
                          <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                          <SelectGroup>
                            {paymentMethods.map(method => (
                              <SelectItem key={method.value} value={method.value}>{method.label}</SelectItem>
                            ))}
                          </SelectGroup>
                        </SelectContent>
                      </Select>
                    </Field>
                    <Field className='gap-2'>
                      <FieldLabel htmlFor={`payment-currency-${index}`}>Currency</FieldLabel>
                      <Select
                        value={payment.currencyCode}
                        onValueChange={value => {
                          if (!value || !bootstrap.currencies.some(currency => currency.code === value)) return

                          setPaymentLines(current => current.map((item, lineIndex) =>
                            lineIndex === index ? { ...item, currencyCode: value } : item
                          ))
                        }}
                      >
                        <SelectTrigger id={`payment-currency-${index}`} className='w-full'>
                          <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                          <SelectGroup>
                            {bootstrap.currencies.map(currency => (
                              <SelectItem key={currency.code} value={currency.code}>{currency.code}</SelectItem>
                            ))}
                          </SelectGroup>
                        </SelectContent>
                      </Select>
                    </Field>
                    {paymentLines.length > 1 && (
                      <Button
                        type='button'
                        variant='ghost'
                        size='icon-sm'
                        aria-label={`Remove tender ${index + 1}`}
                        onClick={() => setPaymentLines(current => current.filter((_, lineIndex) => lineIndex !== index))}
                      >
                        <Trash2 />
                      </Button>
                    )}
                  </div>
                  <div className={payment.method !== 'cash' ? 'grid gap-3 sm:grid-cols-2' : undefined}>
                    <Field className='gap-2'>
                      <FieldLabel htmlFor={`payment-amount-${index}`}>Amount ({payment.currencyCode})</FieldLabel>
                      <Input
                        id={`payment-amount-${index}`}
                        type='number'
                        min='0'
                        step='0.01'
                        value={payment.amount}
                        onChange={event => setPaymentLines(current => current.map((item, lineIndex) =>
                          lineIndex === index ? { ...item, amount: event.target.value } : item
                        ))}
                      />
                    </Field>
                    {payment.method !== 'cash' && (
                      <Field className='gap-2'>
                        <FieldLabel htmlFor={`payment-reference-${index}`}>Reference (optional)</FieldLabel>
                        <Input
                          id={`payment-reference-${index}`}
                          value={payment.reference}
                          onChange={event => setPaymentLines(current => current.map((item, lineIndex) =>
                            lineIndex === index ? { ...item, reference: event.target.value } : item
                          ))}
                          placeholder='Provider or terminal reference'
                        />
                      </Field>
                    )}
                  </div>
                </div>
              ))}

              {paymentLines.length < 3 && (
                <Button
                  type='button'
                  variant='outline'
                  onClick={() => setPaymentLines(current => [...current, { method: 'mobile_money', currencyCode, amount: '0.00', reference: '' }])}
                >
                  <Plus data-icon='inline-start' />
                  Add split tender
                </Button>
              )}
              <div className='flex items-center justify-between text-sm'>
                <span className='text-muted-foreground'>Tendered</span>
                <span className='font-mono tabular-nums'>{formatMoney(paymentTotalBaseCents / 100, baseCurrencyCode)}</span>
              </div>
              <div className='flex items-center justify-between text-sm'>
                <span className='text-muted-foreground'>Remaining due in {baseCurrencyCode}</span>
                <Badge variant={paymentTotalBaseCents === balanceDueBaseCents && !invalidRedemption ? 'secondary' : 'outline'}>
                {paymentTotalBaseCents === balanceDueBaseCents && !invalidRedemption
                    ? 'Balanced'
                  : invalidRedemption
                    ? 'Invalid redemption'
                    : paymentTotalBaseCents < balanceDueBaseCents
                      ? `Due ${formatMoney((balanceDueBaseCents - paymentTotalBaseCents) / 100, baseCurrencyCode)}`
                      : `Over by ${formatMoney((paymentTotalBaseCents - balanceDueBaseCents) / 100, baseCurrencyCode)}`}
                </Badge>
              </div>
              {checkoutError && (
                <Alert variant='destructive'>
                  <AlertCircle />
                  <AlertDescription>{checkoutError}</AlertDescription>
                </Alert>
              )}
            </FieldGroup>
            <DialogFooter className='shrink-0 border-t bg-background px-5 py-3'>
              <Button type='button' variant='outline' onClick={() => setIsCheckoutOpen(false)} disabled={isWorking}>
                Cancel
              </Button>
              <Button type='submit' disabled={isWorking || loyaltyLoading || invalidRedemption || paymentTotalBaseCents !== balanceDueBaseCents}>
                {isWorking ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Check data-icon='inline-start' />}
                Complete sale
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={isHoldsOpen} onOpenChange={setIsHoldsOpen}>
        <DialogContent className='sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>Held baskets</DialogTitle>
            <DialogDescription>Resume a saved sale. Current prices, taxes, and available stock are checked at checkout.</DialogDescription>
          </DialogHeader>
          <div className='flex max-h-[60vh] flex-col gap-3 overflow-y-auto'>
            {heldCarts.map(hold => (
              <div key={hold.id} className='flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3'>
                <div className='min-w-0 flex-1'>
                  <div className='flex flex-wrap items-center gap-2'>
                    <p className='font-medium'>{hold.hold_number}</p>
                    <Badge variant='outline'>{hold.currency}</Badge>
                  </div>
                  <p className='mt-1 text-sm text-muted-foreground'>
                    {hold.customer?.name ?? 'Walk-in'} · {hold.items.length} products · {hold.items.reduce((sum, item) => sum + Number(item.quantity), 0)} units
                  </p>
                </div>
                <div className='flex gap-2'>
                  <Button size='sm' onClick={() => resumeHold(hold)} disabled={Boolean(activeHold) || cart.length > 0}>
                    Resume
                  </Button>
                  <Button size='icon-sm' variant='ghost' aria-label={`Cancel ${hold.hold_number}`} onClick={() => void cancelHold(hold)}>
                    <Trash2 />
                  </Button>
                </div>
              </div>
            ))}
            {heldCarts.length === 0 && (
              <div className='flex min-h-32 flex-col items-center justify-center gap-2 text-center'>
                <Pause className='text-muted-foreground' />
                <p className='text-sm font-medium'>No held baskets</p>
                <p className='text-xs text-muted-foreground'>A held basket will appear here for later checkout.</p>
              </div>
            )}
          </div>
          <DialogFooter showCloseButton />
        </DialogContent>
      </Dialog>

      <Dialog open={isOpenShiftOpen} onOpenChange={setIsOpenShiftOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Open cashier shift</DialogTitle>
            <DialogDescription>
              Record the cash float in the base currency before you begin selling at {bootstrap.location.name}.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={submitOpenShift}>
            <FieldGroup className='gap-4'>
              <Field className='gap-2'>
                <FieldLabel htmlFor='opening-float'>Opening cash float ({baseCurrency?.code ?? currencyCode})</FieldLabel>
                <Input
                  id='opening-float'
                  type='number'
                  min='0'
                  step='0.01'
                  value={openingFloat}
                  onChange={event => setOpeningFloat(event.target.value)}
                  required
                />
                <FieldDescription>This is the starting drawer cash and will appear in the shift cash-up.</FieldDescription>
              </Field>
              {shiftError && <Alert variant='destructive'><AlertDescription>{shiftError}</AlertDescription></Alert>}
              <DialogFooter>
                <Button type='button' variant='outline' onClick={() => setIsOpenShiftOpen(false)} disabled={isWorking}>Cancel</Button>
                <Button type='submit' disabled={isWorking}>
                  {isWorking ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Clock3 data-icon='inline-start' />}
                  Open shift
                </Button>
              </DialogFooter>
            </FieldGroup>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={isCloseShiftOpen} onOpenChange={setIsCloseShiftOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Close cashier shift</DialogTitle>
            <DialogDescription>Count the drawer and compare it with expected cash before closing.</DialogDescription>
          </DialogHeader>
          <form onSubmit={submitCloseShift}>
            <FieldGroup className='gap-4'>
              <div className='rounded-lg bg-muted/50 p-3 text-sm'>
                <div className='flex justify-between gap-3'>
                  <span className='text-muted-foreground'>Expected cash</span>
                  <span className='font-mono tabular-nums'>
                    {formatMoney(Number(shift?.cash_summary?.expected_cash ?? shift?.expected_cash ?? 0), baseCurrency?.code ?? currencyCode)}
                  </span>
                </div>
              </div>
              <Field className='gap-2'>
                <FieldLabel htmlFor='counted-cash'>Counted cash ({baseCurrency?.code ?? currencyCode})</FieldLabel>
                <Input
                  id='counted-cash'
                  type='number'
                  min='0'
                  step='0.01'
                  value={countedCash}
                  onChange={event => setCountedCash(event.target.value)}
                  required
                />
              </Field>
              <Field className='gap-2'>
                <FieldLabel htmlFor='closing-note'>Closing note (optional)</FieldLabel>
                <Input
                  id='closing-note'
                  value={closingNote}
                  onChange={event => setClosingNote(event.target.value)}
                  maxLength={2000}
                />
              </Field>
              {shiftError && <Alert variant='destructive'><AlertDescription>{shiftError}</AlertDescription></Alert>}
              <DialogFooter>
                <Button type='button' variant='outline' onClick={() => setIsCloseShiftOpen(false)} disabled={isWorking}>Cancel</Button>
                <Button type='submit' disabled={isWorking}>
                  {isWorking ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Check data-icon='inline-start' />}
                  Confirm cash-up
                </Button>
              </DialogFooter>
            </FieldGroup>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={isSaleCompleteOpen} onOpenChange={setIsSaleCompleteOpen}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle className='flex items-center gap-2'>
              {queuedOrderId ? <CloudOff className='text-destructive' /> : <Check className='text-primary' />}
              {queuedOrderId ? 'Sale queued offline' : 'Sale completed'}
            </DialogTitle>
            <DialogDescription>
              {queuedOrderId
                ? 'This sale is saved on this device only. It has not been recorded by the server, and stock has not been updated.'
                : 'The recorded tender is on the sale and inventory was updated.'}
            </DialogDescription>
          </DialogHeader>
          {queuedOrderId && (
            <Alert>
              <CloudOff />
              <AlertTitle>Not yet server-confirmed</AlertTitle>
              <AlertDescription className='break-all'>
                Order ID: {queuedOrderId}. Keep this device and account available until the queue reports a successful sync.
              </AlertDescription>
            </Alert>
          )}
          {sale && (
            <div className='flex flex-col gap-4'>
              <div className='rounded-lg border p-4'>
                <div className='flex items-center justify-between gap-3'>
                  <span className='text-sm text-muted-foreground'>Sale number</span>
                  <Badge variant='outline'>{sale.sale_number}</Badge>
                </div>
                <Separator className='my-3' />
                <div className='flex flex-col gap-2 text-sm'>
                  <div className='flex justify-between gap-3'><span className='text-muted-foreground'>Subtotal</span><span>{formatMoney(Number(sale.subtotal), sale.currency)}</span></div>
                  <div className='flex justify-between gap-3'><span className='text-muted-foreground'>Tax</span><span>{formatMoney(Number(sale.tax_total), sale.currency)}</span></div>
                  <div className='flex justify-between gap-3 font-semibold'><span>Total paid</span><span>{formatMoney(Number(sale.total), sale.currency)}</span></div>
                </div>
              </div>
              <Alert>
                <AlertCircle />
                <AlertTitle>GRA E-VAT is manual for now</AlertTitle>
                <AlertDescription>
                  Tax amounts are saved with this sale. Use the official GRA process to submit the invoice until the client receives approved credentials and integration instructions.
                </AlertDescription>
              </Alert>
            </div>
          )}
          <DialogFooter>
            {sale && (
              <Button type='button' variant='outline' onClick={() => window.print()}>
                <Printer data-icon='inline-start' />
                Print receipt
              </Button>
            )}
            {queuedOrderId && (
              <Button type='button' variant='outline' onClick={() => { setIsSaleCompleteOpen(false); setIsOfflineQueueOpen(true) }}>
                View queue
              </Button>
            )}
            <Button onClick={() => { setIsSaleCompleteOpen(false); searchRef.current?.focus() }}>Start next sale</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={isOfflineQueueOpen} onOpenChange={setIsOfflineQueueOpen}>
        <DialogContent className='max-h-[85vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>Offline sales queue</DialogTitle>
            <DialogDescription>
              Pending orders stay on this device and are scoped to your account. A sale only affects stock after the server confirms synchronization.
            </DialogDescription>
          </DialogHeader>
          <div className='flex flex-col gap-3'>
            {offlineSales.length === 0 ? (
              <div className='rounded-lg border p-5 text-sm text-muted-foreground'>There are no locally queued sales.</div>
            ) : offlineSales.map(entry => (
              <div key={entry.client_order_id} className='flex flex-col gap-2 rounded-lg border p-4'>
                <div className='flex flex-wrap items-center justify-between gap-2'>
                  <span className='break-all font-mono text-xs'>{entry.client_order_id}</span>
                  <Badge variant={entry.status === 'synced' ? 'secondary' : entry.status === 'failed' ? 'destructive' : 'outline'}>
                    {entry.status}
                  </Badge>
                </div>
                <div className='flex flex-wrap justify-between gap-2 text-sm text-muted-foreground'>
                  <span>{entry.payload.items.length} item lines · {formatMoney(entry.payload.payments.reduce((sum, payment) => sum + Number(payment.amount), 0), 'GHS')}</span>
                  <span>{new Date(entry.created_at).toLocaleString('en-GH')}</span>
                </div>
                {entry.sale_number && <p className='text-sm'>Server sale: <span className='font-medium'>{entry.sale_number}</span></p>}
                {entry.last_error && <p className='text-sm text-destructive'>{entry.last_error}</p>}
              </div>
            ))}
          </div>
          <DialogFooter className='flex-col sm:flex-row'>
            <Button
              type='button'
              variant='outline'
              disabled={!isOnline || isWorking || !user?.id}
              onClick={() => void syncOfflineQueue()}
            >
              <CloudUpload data-icon='inline-start' />
              Sync pending
            </Button>
            <Button
              type='button'
              disabled={!isOnline || isWorking || !user?.id || !offlineSales.some(entry => entry.status === 'failed')}
              onClick={async () => {
                if (!user?.id) return
                await retryFailedOfflineSales(user.id)
                await refreshOfflineSales()
                await syncOfflineQueue()
              }}
            >
              Retry failed
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  )
}

export default PosPage
