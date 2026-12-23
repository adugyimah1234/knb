'use client'

import { useCallback, useEffect, useState, type ChangeEvent, type FormEvent } from 'react'

import { ImagePlus, LoaderCircle, Save, Trash2 } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { useBranding } from '@/components/shared/BrandingProvider'
import {
  deleteGeneralSettingsAsset,
  getGeneralSettings,
  saveGeneralSettings,
  uploadGeneralSettingsAsset,
  type GeneralSettingsPayload,
  type GeneralSettingsRecord,
} from '@/lib/admin-settings-api'

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const GeneralSettingsTab = () => {
  const { setSettings: setBranding } = useBranding()
  const [settings, setSettings] = useState<GeneralSettingsRecord | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [uploadingAsset, setUploadingAsset] = useState<'logo' | 'favicon' | null>(null)

  const loadSettings = useCallback(async () => {
    try {
      const response = await getGeneralSettings()

      setSettings(response)
      setLoadError(null)
    } catch (error) {
      setLoadError(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }, [])

  useEffect(() => {
    // The settings load completes asynchronously; state updates follow its API response.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadSettings()
  }, [loadSettings])

  const updateField = <K extends keyof GeneralSettingsRecord>(key: K, value: GeneralSettingsRecord[K]) => {
    setSettings(previous => previous ? { ...previous, [key]: value } : previous)
  }

  const save = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!settings) return

    setIsSaving(true)

    try {
      const payload: GeneralSettingsPayload = {
        app_name: settings.app_name,
        business_name: settings.business_name,
        legal_name: settings.legal_name,
        business_email: settings.business_email,
        business_phone: settings.business_phone,
        business_website: settings.business_website,
        business_address: settings.business_address,
        business_city: settings.business_city,
        business_region: settings.business_region,
        business_country: settings.business_country,
        business_tax_id: settings.business_tax_id,
        receipt_heading: settings.receipt_heading,
        receipt_tax_notice: settings.receipt_tax_notice,
        receipt_footer: settings.receipt_footer,
        receipt_paper_width: settings.receipt_paper_width,
        receipt_show_logo: settings.receipt_show_logo,
        receipt_show_business_contact: settings.receipt_show_business_contact,
        receipt_show_customer: settings.receipt_show_customer,
        receipt_show_cashier: settings.receipt_show_cashier,
        receipt_show_tax_breakdown: settings.receipt_show_tax_breakdown,
        receipt_show_payment_details: settings.receipt_show_payment_details,
      }

      const saved = await saveGeneralSettings(payload)

      setSettings(saved)
      setBranding(saved)
      toast.success('General settings saved.')
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const uploadAsset = async (asset: 'logo' | 'favicon', event: ChangeEvent<HTMLInputElement>) => {
    const file = event.currentTarget.files?.[0]

    event.currentTarget.value = ''
    if (!file) return

    setUploadingAsset(asset)

    try {
      const saved = await uploadGeneralSettingsAsset(asset, file)
      const urlKey = asset === 'logo' ? 'logo_url' : 'favicon_url'

      setSettings(previous => previous ? { ...previous, [urlKey]: saved[urlKey] } : saved)
      setBranding(saved)
      toast.success(`${asset === 'logo' ? 'Logo' : 'Favicon'} uploaded.`)
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setUploadingAsset(null)
    }
  }

  const removeAsset = async (asset: 'logo' | 'favicon') => {
    setUploadingAsset(asset)

    try {
      const saved = await deleteGeneralSettingsAsset(asset)
      const urlKey = asset === 'logo' ? 'logo_url' : 'favicon_url'

      setSettings(previous => previous ? { ...previous, [urlKey]: saved[urlKey] } : saved)
      setBranding(saved)
      toast.success(`${asset === 'logo' ? 'Logo' : 'Favicon'} removed.`)
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setUploadingAsset(null)
    }
  }

  if (isLoading) {
    return <Skeleton className='h-[36rem] w-full' />
  }

  if (!settings) {
    return (
      <Alert variant='destructive'>
        <AlertDescription>{loadError ?? 'General settings could not be loaded.'}</AlertDescription>
      </Alert>
    )
  }

  const textField = (
    key: Exclude<keyof GeneralSettingsRecord, 'logo_url' | 'favicon_url' | 'receipt_paper_width' |
      'receipt_show_logo' | 'receipt_show_business_contact' | 'receipt_show_customer' | 'receipt_show_cashier' |
      'receipt_show_tax_breakdown' | 'receipt_show_payment_details'>,
    label: string,
    type = 'text',
    placeholder = ''
  ) => (
    <label className='flex flex-col gap-1.5 text-sm'>
      <span className='font-medium'>{label}</span>
      <Input
        type={type}
        value={settings[key]}
        placeholder={placeholder}
        onChange={event => updateField(key, event.target.value)}
      />
    </label>
  )

  const receiptToggle = (
    key: 'receipt_show_logo' | 'receipt_show_business_contact' | 'receipt_show_customer' |
      'receipt_show_cashier' | 'receipt_show_tax_breakdown' | 'receipt_show_payment_details',
    label: string,
    description: string
  ) => (
    <div key={key} className='flex items-start justify-between gap-4 rounded-lg border p-3'>
      <div>
        <p className='text-sm font-medium'>{label}</p>
        <p className='mt-1 text-xs text-muted-foreground'>{description}</p>
      </div>
      <Switch checked={settings[key]} onCheckedChange={checked => updateField(key, checked)} aria-label={label} />
    </div>
  )

  const assetPanel = (asset: 'logo' | 'favicon') => {
    const isLogo = asset === 'logo'
    const assetUrl = isLogo ? settings.logo_url : settings.favicon_url
    const isUploading = uploadingAsset === asset

    return (
      <div className='flex flex-col gap-3 rounded-xl border bg-muted/20 p-4'>
        <div className='flex min-h-20 items-center justify-center rounded-lg border border-dashed bg-background p-3'>
          {assetUrl ? (
            <img
              src={assetUrl}
              alt={isLogo ? `${settings.business_name} logo` : `${settings.business_name} favicon`}
              className={isLogo ? 'max-h-16 max-w-full object-contain' : 'size-10 object-contain'}
            />
          ) : (
            <div className='flex flex-col items-center gap-1 text-muted-foreground'>
              <ImagePlus className='size-5' />
              <span className='text-xs'>No {asset} uploaded</span>
            </div>
          )}
        </div>
        <div>
          <p className='text-sm font-medium'>{isLogo ? 'Store logo' : 'Browser favicon'}</p>
          <p className='mt-1 text-xs text-muted-foreground'>
            {isLogo ? 'PNG, JPEG, or WebP · up to 5 MB' : 'PNG or ICO · up to 1 MB'}
          </p>
        </div>
        <div className='flex flex-wrap gap-2'>
          <label
            className={`inline-flex h-8 items-center justify-center gap-1.5 rounded-md border px-2.5 text-xs font-medium transition-colors ${
              isUploading
                ? 'pointer-events-none opacity-50'
                : 'cursor-pointer bg-background hover:bg-muted'
            }`}
          >
            <input
              type='file'
              accept={isLogo ? 'image/png,image/jpeg,image/webp' : 'image/png,image/x-icon,image/vnd.microsoft.icon'}
              className='sr-only'
              disabled={isUploading}
              onChange={event => void uploadAsset(asset, event)}
              aria-label={`Upload ${asset}`}
            />
            {isUploading ? <LoaderCircle className='size-4 animate-spin' /> : <ImagePlus className='size-4' />}
            {assetUrl ? 'Replace' : 'Upload'}
          </label>
          {assetUrl && (
            <Button type='button' variant='ghost' size='sm' disabled={isUploading} onClick={() => void removeAsset(asset)}>
              <Trash2 data-icon='inline-start' />
              Remove
            </Button>
          )}
        </div>
      </div>
    )
  }

  return (
    <form onSubmit={save} className='flex flex-col gap-5'>
      {loadError && <Alert variant='destructive'><AlertDescription>{loadError}</AlertDescription></Alert>}
      <div className='grid gap-5 xl:grid-cols-[minmax(0,1.4fr)_minmax(18rem,0.8fr)]'>
        <div className='flex flex-col gap-5'>
          <Card data-tour='settings-general'>
            <CardHeader>
              <CardTitle>Store identity</CardTitle>
              <CardDescription>These details appear across the app and on customer receipts.</CardDescription>
            </CardHeader>
            <CardContent className='grid gap-4 sm:grid-cols-2'>
              {textField('business_name', 'Store name', 'text', 'Your shop or mall name')}
              {textField('app_name', 'Browser tab name', 'text', 'Name shown in the browser tab')}
              {textField('legal_name', 'Registered business name')}
              {textField('business_tax_id', 'Tax or registration ID')}
              {textField('business_email', 'Business email', 'email')}
              {textField('business_phone', 'Business phone', 'tel')}
              {textField('business_website', 'Website', 'url', 'https://example.com')}
              {textField('business_country', 'Country')}
              {textField('business_city', 'City')}
              {textField('business_region', 'Region')}
              <label className='flex flex-col gap-1.5 text-sm sm:col-span-2'>
                <span className='font-medium'>Business address</span>
                <textarea
                  value={settings.business_address}
                  onChange={event => updateField('business_address', event.target.value)}
                  rows={2}
                  maxLength={500}
                  className='border-input bg-background placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 rounded-md border px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-3'
                />
              </label>
            </CardContent>
          </Card>

          <Card data-tour='settings-receipt'>
            <CardHeader>
              <CardTitle>Receipt layout</CardTitle>
              <CardDescription>Choose what prints on POS receipts and fit the paper used by your printer.</CardDescription>
            </CardHeader>
            <CardContent className='flex flex-col gap-4'>
              <div className='grid gap-4 sm:grid-cols-2'>
                {textField('receipt_heading', 'Receipt heading')}
                <label className='flex flex-col gap-1.5 text-sm'>
                  <span className='font-medium'>Thermal paper width</span>
                  <Select
                    value={settings.receipt_paper_width}
                    onValueChange={value => {
                      if (value === '58mm' || value === '80mm') updateField('receipt_paper_width', value)
                    }}
                  >
                    <SelectTrigger><SelectValue /></SelectTrigger>
                    <SelectContent>
                      <SelectItem value='58mm'>58 mm printer</SelectItem>
                      <SelectItem value='80mm'>80 mm printer</SelectItem>
                    </SelectContent>
                  </Select>
                </label>
                {textField('receipt_tax_notice', 'Receipt notice')}
                {textField('receipt_footer', 'Receipt footer')}
              </div>
              <div className='grid gap-2 sm:grid-cols-2'>
                {receiptToggle('receipt_show_logo', 'Show store logo', 'Print the uploaded logo at the top of the receipt.')}
                {receiptToggle('receipt_show_business_contact', 'Show business details', 'Print address, phone, email, website, and tax ID when configured.')}
                {receiptToggle('receipt_show_customer', 'Show customer', 'Include the customer name on the receipt.')}
                {receiptToggle('receipt_show_cashier', 'Show cashier', 'Include the staff member who completed the sale.')}
                {receiptToggle('receipt_show_tax_breakdown', 'Show item tax breakdown', 'Print tax details under each purchased item.')}
                {receiptToggle('receipt_show_payment_details', 'Show payment details', 'Print the payment method and tendered amount.')}
              </div>
            </CardContent>
          </Card>
        </div>

        <div className='flex flex-col gap-5'>
          <Card>
            <CardHeader>
              <CardTitle>Brand assets</CardTitle>
              <CardDescription>Use your own logo in the sidebar and receipts, and favicon in browser tabs.</CardDescription>
            </CardHeader>
            <CardContent className='grid gap-4 sm:grid-cols-2 xl:grid-cols-1'>
              {assetPanel('logo')}
              {assetPanel('favicon')}
            </CardContent>
          </Card>

          <Card className='overflow-hidden'>
            <CardHeader>
              <div className='flex items-center justify-between gap-3'>
                <div>
                  <CardTitle>Receipt preview</CardTitle>
                  <CardDescription className='mt-1'>A live preview of your configured header.</CardDescription>
                </div>
                <Badge variant='outline'>{settings.receipt_paper_width}</Badge>
              </div>
            </CardHeader>
            <CardContent>
              <div className='mx-auto max-w-64 border bg-white p-4 text-center text-black shadow-sm'>
                {settings.receipt_show_logo && settings.logo_url && (
                  <img src={settings.logo_url} alt='' className='mx-auto mb-2 max-h-12 max-w-full object-contain' />
                )}
                <p className='text-sm font-bold'>{settings.business_name || 'Store name'}</p>
                {settings.receipt_show_business_contact && (
                  <p className='mt-1 whitespace-pre-line text-[10px] leading-4 text-black/70'>
                    {[settings.business_address, settings.business_city, settings.business_phone, settings.business_email]
                      .filter(Boolean)
                      .join('\n')}
                  </p>
                )}
                <p className='mt-2 border-y border-dashed py-1 text-xs'>{settings.receipt_heading}</p>
                <div className='my-3 space-y-2 text-left text-[10px]'>
                  <div className='flex justify-between'><span>Item × 2</span><span>GHS 20.00</span></div>
                  {settings.receipt_show_tax_breakdown && <div className='flex justify-between text-black/60'><span>Tax</span><span>GHS 2.50</span></div>}
                  <div className='flex justify-between border-t pt-1 font-bold'><span>Total</span><span>GHS 22.50</span></div>
                </div>
                {settings.receipt_tax_notice && <p className='text-[9px] text-black/60'>{settings.receipt_tax_notice}</p>}
                {settings.receipt_footer && <p className='mt-2 text-[10px]'>{settings.receipt_footer}</p>}
              </div>
            </CardContent>
          </Card>
        </div>
      </div>

      <div className='flex justify-end'>
        <Button type='submit' disabled={isSaving || uploadingAsset !== null}>
          {isSaving ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Save data-icon='inline-start' />}
          {isSaving ? 'Saving settings…' : 'Save general settings'}
        </Button>
      </div>
    </form>
  )
}

export default GeneralSettingsTab
