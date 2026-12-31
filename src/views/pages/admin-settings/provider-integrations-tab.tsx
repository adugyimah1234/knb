'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'

import {
  CheckCircle2,
  CreditCard,
  LoaderCircle,
  Mail,
  MessageSquareText,
  RefreshCw,
  ShieldCheck,
  Wifi
} from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { PasswordInput } from '@/components/shared/password-input'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import {
  createProviderIntegration,
  getProviderIntegrations,
  sendIntegrationTestEmail,
  sendIntegrationTestSms,
  testPaystackIntegration,
  updateProviderIntegration,
  type ProviderDriver,
  type ProviderIntegrationRecord
} from '@/lib/admin-settings-api'

const paystackChannels = [
  { value: 'card', label: 'Debit and credit cards' },
  { value: 'mobile_money', label: 'Mobile money' },
  { value: 'bank_transfer', label: 'Bank transfer' },
  { value: 'bank', label: 'Bank' },
  { value: 'ussd', label: 'USSD' },
  { value: 'qr', label: 'QR' },
  { value: 'eft', label: 'EFT' }
] as const

type ProviderForm = {
  credentials: Record<string, string>
  callbackUrl: string
  returnUrl: string
  cancellationUrl: string
  accountNumber: string
  collectionAccount: string
  feeDisclosure: string
  paystackChannels: string[]
  senderId: string
  isTestMode: boolean
  isEnabled: boolean
  isDefault: boolean
}

type ManagedDriver = 'paystack' | 'hubtel_checkout' | 'expresspay' | 'smtp' | 'hubtel_sms' | 'google'

const blankForm = (): ProviderForm => ({
  credentials: {},
  callbackUrl: '',
  returnUrl: '',
  cancellationUrl: '',
  accountNumber: '',
  collectionAccount: '',
  feeDisclosure: '',
  paystackChannels: ['card', 'mobile_money', 'bank_transfer'],
  senderId: '',
  isTestMode: true,
  isEnabled: false,
  isDefault: false
})

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const fieldLabel: Record<ManagedDriver, string> = {
  paystack: 'Paystack',
  hubtel_checkout: 'Hubtel Checkout',
  expresspay: 'ExpressPay',
  smtp: 'Email delivery (SMTP)',
  hubtel_sms: 'SMS delivery (Hubtel)',
  google: 'Google customer sign-in'
}

type ProviderIntegrationsTabProps = {
  section?: 'all' | 'payments' | 'messaging' | 'signin'
}

const ProviderIntegrationsTab = ({ section = 'all' }: ProviderIntegrationsTabProps) => {
  const [integrations, setIntegrations] = useState<ProviderIntegrationRecord[]>([])

  const [forms, setForms] = useState<Record<ManagedDriver, ProviderForm>>({
    paystack: blankForm(),
    hubtel_checkout: blankForm(),
    expresspay: blankForm(),
    smtp: blankForm(),
    hubtel_sms: blankForm(),
    google: blankForm()
  })

  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [savingDriver, setSavingDriver] = useState<ManagedDriver | null>(null)
  const [credentialInputResetKey, setCredentialInputResetKey] = useState(0)
  const [testingId, setTestingId] = useState<number | null>(null)
  const [emailRecipient, setEmailRecipient] = useState('')
  const [smsRecipient, setSmsRecipient] = useState('')
  const [sendingTest, setSendingTest] = useState<'email' | 'sms' | null>(null)
  const [messagingChannel, setMessagingChannel] = useState<'email' | 'sms'>('email')
  const [paymentProvider, setPaymentProvider] = useState<'paystack' | 'expresspay' | 'hubtel'>('paystack')

  const loadData = useCallback(async () => {
    try {
      const records = await getProviderIntegrations()

      setIntegrations(records)
      setForms(current => {
        const next = { ...current }

        for (const driver of ['paystack', 'hubtel_checkout', 'expresspay', 'smtp', 'hubtel_sms', 'google'] as const) {
          const record =
            records.find(integration => integration.driver === driver && integration.is_default) ??
            records.find(integration => integration.driver === driver)

          if (!record) continue

          const configuration = record.configuration ?? {}

          next[driver] = {
            ...current[driver],
            credentials: {},
            callbackUrl: typeof configuration.callback_url === 'string' ? configuration.callback_url : '',
            returnUrl: typeof configuration.return_url === 'string' ? configuration.return_url : '',
            cancellationUrl: typeof configuration.cancellation_url === 'string' ? configuration.cancellation_url : '',
            accountNumber: typeof configuration.account_number === 'string' ? configuration.account_number : '',
            collectionAccount:
              typeof configuration.collection_account === 'string' ? configuration.collection_account : '',
            feeDisclosure: typeof configuration.fee_disclosure === 'string' ? configuration.fee_disclosure : '',
            paystackChannels: Array.isArray(configuration.channels)
              ? configuration.channels.filter((channel): channel is string => typeof channel === 'string')
              : ['card', 'mobile_money', 'bank_transfer'],
            senderId: typeof configuration.sender_id === 'string' ? configuration.sender_id : '',
            isTestMode: record.is_test_mode,
            isEnabled: record.is_enabled,
            isDefault: record.is_default
          }
        }

        return next
      })
      setLoadError(null)
    } catch (error) {
      setLoadError(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }, [])

  useEffect(() => {
    // Load provider settings after the component mounts.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadData()
  }, [loadData])

  const integrationByDriver = useMemo(() => {
    const result = new Map<ManagedDriver, ProviderIntegrationRecord>()

    for (const driver of ['paystack', 'hubtel_checkout', 'expresspay', 'smtp', 'hubtel_sms', 'google'] as const) {
      const selected =
        integrations.find(item => item.driver === driver && item.is_default) ??
        integrations.find(item => item.driver === driver)

      if (selected) result.set(driver, selected)
    }

    return result
  }, [integrations])

  const patchForm = (driver: ManagedDriver, patch: Partial<ProviderForm>) => {
    setForms(current => {
      const form = { ...current[driver], ...patch }

      if (patch.isEnabled === false) form.isDefault = false

      return { ...current, [driver]: form }
    })
  }

  const save = async (driver: ManagedDriver) => {
    const form = forms[driver]
    const existing = integrationByDriver.get(driver)

    const credentials = Object.fromEntries(
      Object.entries(form.credentials)
        .map(([key, value]) => [key, value.trim()])
        .filter(([, value]) => value !== '')
    )

    const configuration =
      driver === 'paystack'
        ? {
            currency: 'GHS',
            callback_url: form.callbackUrl.trim() || null,
            channels: form.paystackChannels,
            fee_disclosure: form.feeDisclosure.trim()
          }
        : driver === 'expresspay'
          ? {
              account_number: form.accountNumber.trim(),
              return_url: form.returnUrl.trim(),
              fee_disclosure: form.feeDisclosure.trim()
            }
          : driver === 'hubtel_checkout'
            ? {
                collection_account: form.collectionAccount.trim(),
                return_url: form.returnUrl.trim(),
                cancellation_url: form.cancellationUrl.trim(),
                fee_disclosure: form.feeDisclosure.trim()
              }
            : driver === 'hubtel_sms'
              ? { sender_id: form.senderId.trim() }
              : undefined

    const payload = {
      ...(existing
        ? {}
        : {
            code: driver === 'hubtel_sms' ? 'hubtel-sms-primary' : `${driver}-primary`,
            name: fieldLabel[driver],
            driver: driver as ProviderDriver
          }),
      ...(Object.keys(credentials).length > 0 ? { credentials } : {}),
      ...(configuration ? { configuration } : {}),
      is_test_mode: form.isTestMode,
      is_enabled: form.isEnabled,
      is_default: form.isDefault
    }

    setSavingDriver(driver)

    try {
      if (existing) {
        await updateProviderIntegration(existing.id, payload)
      } else {
        await createProviderIntegration(payload)
      }

      patchForm(driver, { credentials: {} })
      toast.success(`${fieldLabel[driver]} settings saved.`)
      await loadData()
      setCredentialInputResetKey(version => version + 1)
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setSavingDriver(null)
    }
  }

  const testPaystack = async (integration: ProviderIntegrationRecord) => {
    setTestingId(integration.id)

    try {
      await testPaystackIntegration(integration.id)
      toast.success('Paystack credentials verified.')
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
      await loadData()
    } finally {
      setTestingId(null)
    }
  }

  const sendEmailTest = async (integration: ProviderIntegrationRecord) => {
    setSendingTest('email')

    try {
      await sendIntegrationTestEmail(integration.id, {
        recipient: emailRecipient.trim(),
        subject: 'RetailPro email configuration test',
        content: 'This is a test email from your RetailPro notification settings.'
      })
      toast.success('Test email sent.')
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setSendingTest(null)
    }
  }

  const sendSmsTest = async (integration: ProviderIntegrationRecord) => {
    setSendingTest('sms')

    try {
      await sendIntegrationTestSms(integration.id, {
        recipient: smsRecipient.trim(),
        content: 'RetailPro SMS configuration test.'
      })
      toast.success('Test SMS accepted by Hubtel.')
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setSendingTest(null)
    }
  }

  if (isLoading) {
    return (
      <div className='grid gap-4 xl:grid-cols-2'>
        {[0, 1, 2].map(item => (
          <Skeleton key={item} className='h-80 rounded-xl' />
        ))}
      </div>
    )
  }

  if (loadError) {
    return (
      <Alert variant='destructive'>
        <AlertTitle>Provider settings could not load</AlertTitle>
        <AlertDescription className='flex flex-wrap items-center justify-between gap-3'>
          <span>{loadError}</span>
          <Button
            variant='outline'
            size='sm'
            onClick={() => {
              setIsLoading(true)
              void loadData()
            }}
          >
            <RefreshCw data-icon='inline-start' /> Retry
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  const paystack = integrationByDriver.get('paystack')
  const expresspay = integrationByDriver.get('expresspay')
  const hubtelCheckout = integrationByDriver.get('hubtel_checkout')
  const smtp = integrationByDriver.get('smtp')
  const hubtelSms = integrationByDriver.get('hubtel_sms')
  const google = integrationByDriver.get('google')
  const showPayments = section === 'all' || section === 'payments'
  const showMessaging = section === 'all' || section === 'messaging'
  const showSignIn = section === 'all' || section === 'signin'

  return (
    <div
      className='space-y-5'
      data-tour={showPayments ? 'settings-payments' : 'settings-messaging'}
    >
      {showPayments && (
        <Alert>
          <ShieldCheck />
          <AlertTitle>Merchant credentials stay private</AlertTitle>
          <AlertDescription>
            Authorized administrators manage shared business provider settings. Credentials are encrypted by Laravel and
            never returned to the dashboard or storefront.
          </AlertDescription>
        </Alert>
      )}

      {showPayments && (
        <Alert>
          <CreditCard />
          <AlertTitle>Storefront payment method</AlertTitle>
          <AlertDescription>
            Enable a payment provider and mark it as default. The storefront displays that provider and its fee
            disclosure; the disclosure is informational and does not add a checkout surcharge.
          </AlertDescription>
        </Alert>
      )}

      <div className='grid gap-4 xl:grid-cols-2'>
        {showSignIn && (
          <section className='w-full xl:col-span-2'>
            <header>
              <div className='flex items-start justify-between gap-3'>
                <div>
                  <h2 className='flex items-center gap-2 text-base font-medium'>
                    <ShieldCheck className='size-5' /> Google customer sign-in
                  </h2>
                  <p className='mt-1 text-sm text-muted-foreground'>
                    Allow storefront customers to create or sign in to accounts with Google.
                  </p>
                </div>
                <StatusBadge integration={google} />
              </div>
            </header>
            <div className='mt-5 max-w-3xl space-y-4'>
              <FieldGroup>
                <CredentialInput
                  resetKey={credentialInputResetKey}
                  label='Google OAuth client ID'
                  configured={google?.credential_fields.includes('client_id') ?? false}
                  value={forms.google.credentials.client_id ?? ''}
                  onChange={value =>
                    patchForm('google', { credentials: { ...forms.google.credentials, client_id: value } })
                  }
                  required={!google}
                />
              </FieldGroup>
              <ProviderToggles
                driver='google'
                form={forms.google}
                onChange={patch => patchForm('google', patch)}
              />
              <div className='flex flex-wrap gap-2'>
                <Button onClick={() => void save('google')} disabled={savingDriver !== null}>
                  {savingDriver === 'google' && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                  {google ? 'Save Google settings' : 'Add Google sign-in'}
                </Button>
              </div>
              <FieldDescription>
                Use the OAuth 2.0 web client ID ending in <code>.apps.googleusercontent.com</code>. Do not enter or save
                the client secret in the storefront or this dashboard.
              </FieldDescription>
            </div>
          </section>
        )}
        {showPayments && (
          <>
            <div className='xl:col-span-2 space-y-5'>
              <div className='flex w-fit rounded-lg border bg-muted/40 p-1' role='tablist' aria-label='Payment provider'>
                {([
                  ['paystack', 'Paystack'],
                  ['expresspay', 'ExpressPay'],
                  ['hubtel', 'Hubtel Checkout']
                ] as const).map(([key, label]) => (
                  <Button
                    key={key}
                    type='button'
                    size='sm'
                    variant={paymentProvider === key ? 'secondary' : 'ghost'}
                    onClick={() => setPaymentProvider(key)}
                    role='tab'
                    aria-selected={paymentProvider === key}
                  >
                    {label}
                  </Button>
                ))}
              </div>

            {paymentProvider === 'paystack' && (
            <section className='w-full space-y-5'>
              <header>
                <div className='flex items-start justify-between gap-3'>
                  <div>
                    <h2 className='flex items-center gap-2 text-base font-medium'>
                      <CreditCard className='size-5' /> Paystack checkout
                    </h2>
                    <p className='mt-1 text-sm text-muted-foreground'>
                      Hosted checkout with server-side initialization and payment verification.
                    </p>
                  </div>
                  <StatusBadge integration={paystack} />
                </div>
              </header>
              <div className='space-y-5'>
                <FieldGroup>
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='Secret key'
                    configured={paystack?.credential_fields.includes('secret_key') ?? false}
                    value={forms.paystack.credentials.secret_key ?? ''}
                    onChange={value =>
                      patchForm('paystack', { credentials: { ...forms.paystack.credentials, secret_key: value } })
                    }
                    required={!paystack}
                  />
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='Public key (optional)'
                    configured={paystack?.credential_fields.includes('public_key') ?? false}
                    value={forms.paystack.credentials.public_key ?? ''}
                    onChange={value =>
                      patchForm('paystack', { credentials: { ...forms.paystack.credentials, public_key: value } })
                    }
                    required={false}
                  />
                  <Field>
                    <FieldLabel htmlFor='paystack-callback'>Storefront return URL</FieldLabel>
                    <Input
                      id='paystack-callback'
                      type='url'
                      placeholder='https://shop.example.com/checkout/complete'
                      value={forms.paystack.callbackUrl}
                      onChange={event => patchForm('paystack', { callbackUrl: event.target.value })}
                    />
                    <FieldDescription>
                      Paystack sends the shopper here after checkout. The order is confirmed by the backend, not by this
                      redirect.
                    </FieldDescription>
                  </Field>
                </FieldGroup>

                <div className='space-y-3'>
                  <div>
                    <p className='text-sm font-medium'>Payment methods</p>
                    <p className='text-muted-foreground text-xs'>
                      Paystack only displays channels enabled for your account and currency.
                    </p>
                  </div>
                  <div className='grid gap-2 sm:grid-cols-2'>
                    {paystackChannels.map(channel => (
                      <label
                        key={channel.value}
                        className='flex items-center gap-2 rounded-md border px-3 py-2 text-sm'
                      >
                        <Checkbox
                          checked={forms.paystack.paystackChannels.includes(channel.value)}
                          onCheckedChange={checked =>
                            patchForm('paystack', {
                              paystackChannels: checked
                                ? [...forms.paystack.paystackChannels, channel.value]
                                : forms.paystack.paystackChannels.filter(value => value !== channel.value)
                            })
                          }
                        />
                        {channel.label}
                      </label>
                    ))}
                  </div>
                </div>

                <ProviderToggles
                  driver='paystack'
                  form={forms.paystack}
                  onChange={patch => patchForm('paystack', patch)}
                />
                <div className='flex flex-wrap gap-2'>
                  <Button onClick={() => void save('paystack')} disabled={savingDriver !== null}>
                    {savingDriver === 'paystack' && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                    {paystack ? 'Save Paystack settings' : 'Add Paystack'}
                  </Button>
                  {paystack && (
                    <Button variant='outline' onClick={() => void testPaystack(paystack)} disabled={testingId !== null}>
                      {testingId === paystack.id ? (
                        <LoaderCircle className='animate-spin' data-icon='inline-start' />
                      ) : (
                        <Wifi data-icon='inline-start' />
                      )}
                      Test credentials
                    </Button>
                  )}
                </div>
                {paystack?.webhook_url && <WebhookAddress url={paystack.webhook_url} provider='Paystack' />}
              </div>
            </section>
            )}

            {paymentProvider === 'expresspay' && (
            <section className='w-full space-y-5'>
              <header>
                <div className='flex items-start justify-between gap-3'>
                  <div>
                    <h2 className='flex items-center gap-2 text-base font-medium'>
                      <CreditCard className='size-5' /> ExpressPay checkout
                    </h2>
                    <p className='mt-1 text-sm text-muted-foreground'>
                      Hosted card and mobile-money checkout with server-side invoice verification.
                    </p>
                  </div>
                  <StatusBadge integration={expresspay} />
                </div>
              </header>
              <div className='mt-5 space-y-4'>
                <FieldGroup className='grid gap-3 sm:grid-cols-2'>
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='Merchant ID'
                    configured={expresspay?.credential_fields.includes('merchant_id') ?? false}
                    value={forms.expresspay.credentials.merchant_id ?? ''}
                    onChange={value =>
                      patchForm('expresspay', { credentials: { ...forms.expresspay.credentials, merchant_id: value } })
                    }
                    required={!expresspay}
                  />
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='API key'
                    configured={expresspay?.credential_fields.includes('api_key') ?? false}
                    value={forms.expresspay.credentials.api_key ?? ''}
                    onChange={value =>
                      patchForm('expresspay', { credentials: { ...forms.expresspay.credentials, api_key: value } })
                    }
                    required={!expresspay}
                  />
                  <PlainInput
                    label='ExpressPay account number'
                    value={forms.expresspay.accountNumber}
                    onChange={value => patchForm('expresspay', { accountNumber: value })}
                  />
                  <PlainInput
                    label='Storefront return URL'
                    id='expresspay-return-url'
                    type='url'
                    placeholder='https://shop.example.com/checkout/complete'
                    value={forms.expresspay.returnUrl}
                    onChange={value => patchForm('expresspay', { returnUrl: value })}
                  />
                </FieldGroup>
                <ProviderToggles
                  driver='expresspay'
                  form={forms.expresspay}
                  onChange={patch => patchForm('expresspay', patch)}
                />
                <div className='flex flex-wrap gap-2'>
                  <Button onClick={() => void save('expresspay')} disabled={savingDriver !== null}>
                    {savingDriver === 'expresspay' && (
                      <LoaderCircle className='animate-spin' data-icon='inline-start' />
                    )}
                    {expresspay ? 'Save ExpressPay settings' : 'Add ExpressPay'}
                  </Button>
                </div>
              </div>
            </section>
            )}

            {paymentProvider === 'hubtel' && (
            <section className='w-full space-y-5'>
              <header>
                <div className='flex items-start justify-between gap-3'>
                  <div>
                    <h2 className='flex items-center gap-2 text-base font-medium'>
                      <CreditCard className='size-5' /> Hubtel Checkout
                    </h2>
                    <p className='mt-1 text-sm text-muted-foreground'>
                      Hosted payment checkout with callback reconciliation through Hubtel’s status API.
                    </p>
                  </div>
                  <StatusBadge integration={hubtelCheckout} />
                </div>
              </header>
              <div className='mt-5 space-y-4'>
                <FieldGroup className='grid gap-3 sm:grid-cols-2'>
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='Hubtel API ID'
                    configured={hubtelCheckout?.credential_fields.includes('api_id') ?? false}
                    value={forms.hubtel_checkout.credentials.api_id ?? ''}
                    onChange={value =>
                      patchForm('hubtel_checkout', {
                        credentials: { ...forms.hubtel_checkout.credentials, api_id: value }
                      })
                    }
                    required={!hubtelCheckout}
                  />
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='Hubtel API key'
                    configured={hubtelCheckout?.credential_fields.includes('api_key') ?? false}
                    value={forms.hubtel_checkout.credentials.api_key ?? ''}
                    onChange={value =>
                      patchForm('hubtel_checkout', {
                        credentials: { ...forms.hubtel_checkout.credentials, api_key: value }
                      })
                    }
                    required={!hubtelCheckout}
                  />
                  <PlainInput
                    label='Hubtel collection account'
                    value={forms.hubtel_checkout.collectionAccount}
                    onChange={value => patchForm('hubtel_checkout', { collectionAccount: value })}
                  />
                  <PlainInput
                    label='Storefront return URL'
                    id='hubtel-return-url'
                    type='url'
                    placeholder='https://shop.example.com/checkout/complete'
                    value={forms.hubtel_checkout.returnUrl}
                    onChange={value => patchForm('hubtel_checkout', { returnUrl: value })}
                  />
                  <PlainInput
                    label='Cancellation URL'
                    id='hubtel-cancellation-url'
                    type='url'
                    placeholder='https://shop.example.com/checkout'
                    value={forms.hubtel_checkout.cancellationUrl}
                    onChange={value => patchForm('hubtel_checkout', { cancellationUrl: value })}
                  />
                </FieldGroup>
                <ProviderToggles
                  driver='hubtel_checkout'
                  form={forms.hubtel_checkout}
                  onChange={patch => patchForm('hubtel_checkout', patch)}
                />
                <div className='flex flex-wrap gap-2'>
                  <Button onClick={() => void save('hubtel_checkout')} disabled={savingDriver !== null}>
                    {savingDriver === 'hubtel_checkout' && (
                      <LoaderCircle className='animate-spin' data-icon='inline-start' />
                    )}
                    {hubtelCheckout ? 'Save Hubtel Checkout settings' : 'Add Hubtel Checkout'}
                  </Button>
                </div>
                {hubtelCheckout?.webhook_url && <WebhookAddress url={hubtelCheckout.webhook_url} provider='Hubtel' />}
              </div>
            </section>
            )}
            </div>
          </>
        )}

        {showMessaging && (
          <>
            <div className='xl:col-span-2 space-y-4'>
            <div className='flex w-fit rounded-lg border bg-muted/40 p-1' role='tablist' aria-label='Messaging type'>
              <Button
                type='button'
                size='sm'
                variant={messagingChannel === 'email' ? 'secondary' : 'ghost'}
                onClick={() => setMessagingChannel('email')}
                role='tab'
                aria-selected={messagingChannel === 'email'}
              >
                <Mail className='size-4' /> Email
              </Button>
              <Button
                type='button'
                size='sm'
                variant={messagingChannel === 'sms' ? 'secondary' : 'ghost'}
                onClick={() => setMessagingChannel('sms')}
                role='tab'
                aria-selected={messagingChannel === 'sms'}
              >
                <MessageSquareText className='size-4' /> SMS
              </Button>
            </div>

            {messagingChannel === 'email' && (
            <section className='w-full space-y-5'>
              <header>
                <div className='flex items-start justify-between gap-3'>
                  <div>
                    <h2 className='flex items-center gap-2 text-base font-medium'>
                      <Mail className='size-5' /> Email delivery
                    </h2>
                    <p className='mt-1 text-sm text-muted-foreground'>
                      SMTP settings for customer notifications and staff password resets.
                    </p>
                  </div>
                  <StatusBadge integration={smtp} />
                </div>
              </header>
              <div className='mt-5 space-y-4'>
                <FieldGroup className='grid gap-3 sm:grid-cols-2'>
                  <PlainInput
                    label='SMTP server hostname'
                    value={forms.smtp.credentials.host ?? ''}
                    onChange={value => patchForm('smtp', { credentials: { ...forms.smtp.credentials, host: value } })}
                    placeholder='smtp.example.com'
                    description='Enter the hostname provided by your email provider, not your website URL. Do not include http://, https://, or a trailing slash.'
                  />
                  <PlainInput
                    label='Port'
                    type='number'
                    value={forms.smtp.credentials.port ?? ''}
                    onChange={value => patchForm('smtp', { credentials: { ...forms.smtp.credentials, port: value } })}
                    placeholder='587'
                  />
                  <PlainInput
                    label='Username'
                    value={forms.smtp.credentials.username ?? ''}
                    onChange={value =>
                      patchForm('smtp', { credentials: { ...forms.smtp.credentials, username: value } })
                    }
                  />
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='Password'
                    configured={smtp?.credential_fields.includes('password') ?? false}
                    value={forms.smtp.credentials.password ?? ''}
                    onChange={value =>
                      patchForm('smtp', { credentials: { ...forms.smtp.credentials, password: value } })
                    }
                    required={!smtp}
                  />
                  <PlainInput
                    label='Sender email'
                    type='email'
                    value={forms.smtp.credentials.from_address ?? ''}
                    onChange={value =>
                      patchForm('smtp', { credentials: { ...forms.smtp.credentials, from_address: value } })
                    }
                  />
                  <PlainInput
                    label='Sender name'
                    value={forms.smtp.credentials.from_name ?? ''}
                    onChange={value =>
                      patchForm('smtp', { credentials: { ...forms.smtp.credentials, from_name: value } })
                    }
                  />
                  <Field>
                    <FieldLabel htmlFor='smtp-encryption'>Encryption</FieldLabel>
                    <select
                      id='smtp-encryption'
                      className='border-input bg-background h-9 w-full rounded-md border px-3 text-sm'
                      value={forms.smtp.credentials.encryption ?? 'tls'}
                      onChange={event =>
                        patchForm('smtp', {
                          credentials: { ...forms.smtp.credentials, encryption: event.target.value }
                        })
                      }
                    >
                      <option value='tls'>TLS / STARTTLS (Gmail port 587)</option>
                      <option value='ssl'>SSL / SMTPS (Gmail port 465)</option>
                      <option value='none'>None</option>
                    </select>
                  </Field>
                </FieldGroup>
                <Alert>
                  <ShieldCheck />
                  <AlertTitle>Gmail setup</AlertTitle>
                  <AlertDescription>
                    Use <code>smtp.gmail.com</code> with port <code>465</code> and <strong>SSL / SMTPS</strong>,
                    or port <code>587</code> and <strong>TLS / STARTTLS</strong>. Use a Gmail app password,
                    not the normal account password.
                  </AlertDescription>
                </Alert>
                <ProviderToggles driver='smtp' form={forms.smtp} onChange={patch => patchForm('smtp', patch)} />
                <div className='flex flex-wrap gap-2'>
                  <Button onClick={() => void save('smtp')} disabled={savingDriver !== null}>
                    {savingDriver === 'smtp' && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                    {smtp ? 'Save SMTP settings' : 'Add SMTP'}
                  </Button>
                </div>
                {smtp?.is_enabled && (
                  <div className='flex flex-wrap gap-2 border-t pt-4'>
                    <Input
                      type='email'
                      aria-label='Email test recipient'
                      placeholder='Test recipient email'
                      value={emailRecipient}
                      onChange={event => setEmailRecipient(event.target.value)}
                    />
                    <Button
                      variant='outline'
                      disabled={!emailRecipient || sendingTest !== null}
                      onClick={() => void sendEmailTest(smtp)}
                    >
                      {sendingTest === 'email' && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                      Send test email
                    </Button>
                  </div>
                )}
              </div>
            </section>
            )}

            {messagingChannel === 'sms' && (
            <section className='w-full space-y-5'>
              <header>
                <div className='flex items-start justify-between gap-3'>
                  <div>
                    <h2 className='flex items-center gap-2 text-base font-medium'>
                      <MessageSquareText className='size-5' /> SMS delivery
                    </h2>
                    <p className='mt-1 text-sm text-muted-foreground'>
                      Hubtel credentials and approved sender ID for customer updates.
                    </p>
                  </div>
                  <StatusBadge integration={hubtelSms} />
                </div>
              </header>
              <div className='mt-5 space-y-4'>
                <FieldGroup className='grid gap-3 sm:grid-cols-2'>
                  <PlainInput
                    label='Hubtel client ID'
                    value={forms.hubtel_sms.credentials.client_id ?? ''}
                    onChange={value =>
                      patchForm('hubtel_sms', { credentials: { ...forms.hubtel_sms.credentials, client_id: value } })
                    }
                  />
                  <CredentialInput
                    resetKey={credentialInputResetKey}
                    label='Hubtel client secret'
                    configured={hubtelSms?.credential_fields.includes('client_secret') ?? false}
                    value={forms.hubtel_sms.credentials.client_secret ?? ''}
                    onChange={value =>
                      patchForm('hubtel_sms', {
                        credentials: { ...forms.hubtel_sms.credentials, client_secret: value }
                      })
                    }
                    required={!hubtelSms}
                  />
                  <PlainInput
                    label='Approved sender ID'
                    value={forms.hubtel_sms.senderId}
                    onChange={value => patchForm('hubtel_sms', { senderId: value })}
                  />
                </FieldGroup>
                <ProviderToggles
                  driver='hubtel_sms'
                  form={forms.hubtel_sms}
                  onChange={patch => patchForm('hubtel_sms', patch)}
                />
                <div className='flex flex-wrap gap-2'>
                  <Button onClick={() => void save('hubtel_sms')} disabled={savingDriver !== null}>
                    {savingDriver === 'hubtel_sms' && (
                      <LoaderCircle className='animate-spin' data-icon='inline-start' />
                    )}
                    {hubtelSms ? 'Save SMS settings' : 'Add Hubtel SMS'}
                  </Button>
                </div>
                {hubtelSms?.is_enabled && (
                  <div className='flex flex-wrap gap-2 border-t pt-4'>
                    <Input
                      type='tel'
                      aria-label='SMS test recipient'
                      placeholder='+233241234567'
                      value={smsRecipient}
                      onChange={event => setSmsRecipient(event.target.value)}
                    />
                    <Button
                      variant='outline'
                      disabled={!smsRecipient || sendingTest !== null}
                      onClick={() => void sendSmsTest(hubtelSms)}
                    >
                      {sendingTest === 'sms' && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                      Send test SMS
                    </Button>
                  </div>
                )}
              </div>
            </section>
            )}
            </div>
          </>
        )}
      </div>
      <p className='text-muted-foreground text-xs'>
        Provider secrets are write-only. To rotate a key, enter the new value and save; leaving a secret blank keeps the
        current value.
      </p>
    </div>
  )
}

function CredentialInput({
  resetKey,
  label,
  configured,
  value,
  onChange,
  required
}: {
  resetKey: number
  label: string
  configured: boolean
  value: string
  onChange: (value: string) => void
  required: boolean
}) {
  const [replacementSession, setReplacementSession] = useState<number | null>(null)
  const replacing = replacementSession === resetKey

  const inputId = `credential-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`

  return (
    <Field>
      <div className='flex items-center justify-between gap-2'>
        <FieldLabel htmlFor={inputId}>{label}</FieldLabel>
        {configured && (
          <Badge variant='secondary' className='text-xs'>
            <CheckCircle2 className='size-3' /> Configured
          </Badge>
        )}
      </div>
      {configured && !replacing ? (
        <div className='flex flex-col gap-2'>
          <Input id={inputId} type='text' value='••••••••••••' readOnly aria-label={`${label}, saved value masked`} />
          <Button
            type='button'
            variant='outline'
            size='sm'
            className='self-start'
            onClick={() => {
              onChange('')
              setReplacementSession(resetKey)
            }}
          >
            Replace saved value
          </Button>
        </div>
      ) : (
        <div className='flex flex-col gap-2'>
          <PasswordInput
            id={inputId}
            autoComplete='new-password'
            visibilityLabel={label}
            value={value}
            required={required}
            placeholder='Enter credential'
            onChange={event => onChange(event.target.value)}
          />
          {configured && replacing && (
            <Button
              type='button'
              variant='ghost'
              size='sm'
              className='self-start'
              onClick={() => {
                onChange('')
                setReplacementSession(null)
              }}
            >
              Keep saved value
            </Button>
          )}
        </div>
      )}
      {configured && (
        <FieldDescription>
          The saved value is encrypted and masked. Enter a new value only to replace it.
        </FieldDescription>
      )}
    </Field>
  )
}

function PlainInput({
  label,
  id,
  value,
  onChange,
  type = 'text',
  placeholder,
  description
}: {
  label: string
  id?: string
  value: string
  onChange: (value: string) => void
  type?: string
  placeholder?: string
  description?: string
}) {
  const inputId = id ?? `provider-${label.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`

  return (
    <Field>
      <FieldLabel htmlFor={inputId}>{label}</FieldLabel>
      <Input
        id={inputId}
        type={type}
        value={value}
        placeholder={placeholder}
        onChange={event => onChange(event.target.value)}
      />
      {description && <FieldDescription>{description}</FieldDescription>}
    </Field>
  )
}

function ProviderToggles({
  driver,
  form,
  onChange
}: {
  driver: ManagedDriver
  form: ProviderForm
  onChange: (patch: Partial<ProviderForm>) => void
}) {
  const paymentDriver = driver === 'paystack' || driver === 'hubtel_checkout' || driver === 'expresspay'

  return (
    <div className='space-y-4 rounded-lg border p-3'>
      {paymentDriver && (
        <Field>
          <FieldLabel htmlFor={`${driver}-fee-disclosure`}>Payment fee disclosure shown at storefront</FieldLabel>
          <Input
            id={`${driver}-fee-disclosure`}
            maxLength={500}
            placeholder='Confirm your exact fee and payer with the merchant agreement'
            value={form.feeDisclosure}
            onChange={event => onChange({ feeDisclosure: event.target.value })}
          />
          <FieldDescription>
            Use the fee terms supplied for this merchant account. This is informational only and does not add a
            surcharge to the checkout total.
          </FieldDescription>
        </Field>
      )}
      <div className='grid gap-3 sm:grid-cols-3'>
        {driver !== 'smtp' && (
          <div className='flex items-center justify-between gap-2'>
            <FieldLabel htmlFor={`${driver}-test-mode`} className='text-sm'>
              Test mode
            </FieldLabel>
            <Switch
              id={`${driver}-test-mode`}
              checked={form.isTestMode}
              onCheckedChange={checked => onChange({ isTestMode: Boolean(checked) })}
            />
          </div>
        )}
        <div className='flex items-center justify-between gap-2'>
          <FieldLabel htmlFor={`${driver}-enabled`} className='text-sm'>
            Provider enabled
          </FieldLabel>
          <Switch
            id={`${driver}-enabled`}
            checked={form.isEnabled}
            onCheckedChange={checked => onChange({ isEnabled: Boolean(checked) })}
          />
        </div>
        <div className='flex items-center justify-between gap-2'>
          <FieldLabel htmlFor={`${driver}-default`} className='text-sm'>
            Use as default
          </FieldLabel>
          <Switch
            id={`${driver}-default`}
            checked={form.isDefault}
            disabled={!form.isEnabled}
            onCheckedChange={checked => onChange({ isDefault: Boolean(checked) })}
          />
        </div>
      </div>
    </div>
  )
}

function StatusBadge({ integration }: { integration?: ProviderIntegrationRecord }) {
  if (!integration) return <Badge variant='outline'>Not configured</Badge>
  if (!integration.is_enabled) return <Badge variant='outline'>Disabled</Badge>
  if (integration.connection_status === 'connected')
    return (
      <Badge variant='secondary'>
        <CheckCircle2 className='size-3' /> Connected
      </Badge>
    )
  if (integration.connection_status === 'failed') return <Badge variant='destructive'>Connection failed</Badge>

  return <Badge variant='outline'>Enabled · not tested</Badge>
}

function WebhookAddress({ url, provider }: { url: string; provider: string }) {
  return (
    <div className='bg-muted/60 rounded-md p-3 text-xs'>
      <p className='mb-1 font-medium'>{provider} webhook endpoint</p>
      <code className='break-all'>{url}</code>
      <p className='text-muted-foreground mt-2'>
        Add this URL in the provider dashboard if webhook delivery is enabled for your merchant account.
      </p>
    </div>
  )
}

export default ProviderIntegrationsTab
