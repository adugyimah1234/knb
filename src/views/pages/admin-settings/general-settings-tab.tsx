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

const extractLogoPalette = (imageUrl: string): Promise<string[]> =>
  new Promise(resolve => {
    const image = new Image()
    image.crossOrigin = 'anonymous'
    image.onload = () => {
      const canvas = document.createElement('canvas')
      const size = 64
      canvas.width = size
      canvas.height = size
      const context = canvas.getContext('2d', { willReadFrequently: true })
      if (!context) {
        resolve([])
        return
      }
      context.drawImage(image, 0, 0, size, size)
      const pixels = context.getImageData(0, 0, size, size).data
      const buckets = new Map<string, number>()
      for (let index = 0; index < pixels.length; index += 16) {
        const red = pixels[index]
        const green = pixels[index + 1]
        const blue = pixels[index + 2]
        const alpha = pixels[index + 3]
        if (alpha < 180) continue
        const saturation = Math.max(red, green, blue) - Math.min(red, green, blue)
        if (saturation < 18) continue
        const key = `#${[red, green, blue].map(value => Math.round(value / 32) * 32).map(value => Math.min(255, value).toString(16).padStart(2, '0')).join('')}`
        buckets.set(key, (buckets.get(key) ?? 0) + 1)
      }
      resolve([...buckets.entries()].sort((a, b) => b[1] - a[1]).slice(0, 6).map(([color]) => color))
    }
    image.onerror = () => resolve([])
    image.src = imageUrl
  })

type GeneralSettingsTabProps = {
  section?: 'all' | 'identity' | 'brand' | 'receipt' | 'theme'
}

const themeOptions: {
  value: GeneralSettingsRecord['theme_preset']
  label: string
  description: string
  swatch: string
}[] = [
  { value: 'neutral', label: 'Neutral', description: 'Clean graphite accents for a quiet, professional workspace.', swatch: '#344054' },
  { value: 'blue', label: 'Cobalt blue', description: 'A trusted blue accent with restrained contrast.', swatch: '#315fc7' },
  { value: 'emerald', label: 'Emerald', description: 'A calm green accent for modern retail teams.', swatch: '#176b4d' },
  { value: 'amber', label: 'Amber', description: 'A warm, understated accent for established brands.', swatch: '#8a5a13' },
  { value: 'rose', label: 'Rose', description: 'A refined muted rose accent without bright saturation.', swatch: '#9b3b4a' },
  { value: 'violet', label: 'Violet', description: 'A polished violet accent for modern, creative teams.', swatch: '#7c3aed' },
  { value: 'orange', label: 'Orange', description: 'A warm orange accent with clear retail energy.', swatch: '#c2410c' },
  { value: 'cyan', label: 'Cyan', description: 'A fresh cyan accent with a clean professional feel.', swatch: '#0e7490' },
]

const GeneralSettingsTab = ({ section = 'all' }: GeneralSettingsTabProps) => {
  const { setSettings: setBranding } = useBranding()
  const [settings, setSettings] = useState<GeneralSettingsRecord | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [uploadingAsset, setUploadingAsset] = useState<'logo' | 'favicon' | null>(null)
  const [logoPalette, setLogoPalette] = useState<string[]>([])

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

  useEffect(() => {
    if (!settings?.logo_url) {
      setLogoPalette([])
      return
    }
    void extractLogoPalette(settings.logo_url).then(setLogoPalette)
  }, [settings?.logo_url])

  const updateField = <K extends keyof GeneralSettingsRecord>(key: K, value: GeneralSettingsRecord[K]) => {
    if (!settings) return
    const next = { ...settings, [key]: value }
    setSettings(next)
    if (key === 'theme_preset' || key === 'theme_primary' || key === 'theme_accent' ||
        key === 'theme_heading_font' || key === 'theme_font' || key === 'theme_radius') {
      setBranding(next)
    }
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
        theme_preset: settings.theme_preset,
        theme_primary: settings.theme_primary,
        theme_accent: settings.theme_accent,
        theme_heading_font: settings.theme_heading_font,
        theme_font: settings.theme_font,
        theme_radius: settings.theme_radius,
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

  const showIdentity = section === 'all' || section === 'identity'
  const showBrand = section === 'all' || section === 'brand'
  const showReceipt = section === 'all' || section === 'receipt'
  const showTheme = section === 'all' || section === 'theme'
  const showTwoColumn = showIdentity && (showBrand || showReceipt)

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
      {showTheme && (
        <Card data-tour='settings-theme'>
          <CardHeader>
            <CardTitle>Theme</CardTitle>
            <CardDescription>
              Choose a professional shadcn-style palette, then customize colors, fonts, borders, and radius.
            </CardDescription>
          </CardHeader>
          <CardContent className='space-y-6'>
            <div>
              <p className='mb-3 text-sm font-medium'>Color palette</p>
              <div className='grid gap-3 sm:grid-cols-2 xl:grid-cols-4'>
                {themeOptions.map(option => {
                  const isSelected = settings.theme_preset === option.value
                  return (
                    <button
                      key={option.value}
                      type='button'
                      className={`rounded-lg border p-3 text-left transition-colors ${
                        isSelected ? 'border-primary bg-primary/5' : 'hover:border-primary/40 hover:bg-muted/40'
                      }`}
                      onClick={() => {
                        updateField('theme_preset', option.value)
                      }}
                      aria-pressed={isSelected}
                    >
                      <span className='flex items-center gap-3'>
                        <span className='size-7 shrink-0 rounded-md border border-black/10' style={{ backgroundColor: option.swatch }} />
                        <span className='font-medium'>{option.label}</span>
                      </span>
                    </button>
                  )
                })}
                <button
                  type='button'
                  className={`rounded-lg border p-3 text-left transition-colors ${
                    settings.theme_preset === 'custom' ? 'border-primary bg-primary/5' : 'hover:border-primary/40 hover:bg-muted/40'
                  }`}
                  onClick={() => updateField('theme_preset', 'custom')}
                  aria-pressed={settings.theme_preset === 'custom'}
                >
                  <span className='flex items-center gap-3'>
                    <span className='size-7 shrink-0 rounded-md border border-black/10 bg-[conic-gradient(red,yellow,lime,aqua,blue,magenta,red)]' />
                    <span className='font-medium'>Custom</span>
                  </span>
                </button>
              </div>
            </div>

            <div className='grid gap-4 lg:grid-cols-2'>
              <label className='flex items-center justify-between gap-4 rounded-lg border p-3'>
                <span>
                  <span className='block text-sm font-medium'>Primary color</span>
                  <span className='text-xs text-muted-foreground'>Buttons, links, focus rings, and sidebar accents</span>
                </span>
                <input
                  type='color'
                  value={settings.theme_primary}
                  onChange={event => {
                    updateField('theme_preset', 'custom')
                    updateField('theme_primary', event.target.value)
                  }}
                  className='size-11 cursor-pointer rounded-md border-0 bg-transparent p-0'
                  aria-label='Primary theme color'
                />
              </label>
              <label className='flex items-center justify-between gap-4 rounded-lg border p-3'>
                <span>
                  <span className='block text-sm font-medium'>Accent color</span>
                  <span className='text-xs text-muted-foreground'>Hover, selected, and subtle background states</span>
                </span>
                <input
                  type='color'
                  value={settings.theme_accent}
                  onChange={event => {
                    updateField('theme_preset', 'custom')
                    updateField('theme_accent', event.target.value)
                  }}
                  className='size-11 cursor-pointer rounded-md border-0 bg-transparent p-0'
                  aria-label='Accent theme color'
                />
              </label>
            </div>

            {logoPalette.length > 0 && (
              <div className='rounded-lg border p-4'>
                <p className='text-sm font-medium'>Colors suggested from your logo</p>
                <p className='mt-1 text-xs text-muted-foreground'>Choose a dominant color for a palette based on your brand.</p>
                <div className='mt-3 flex flex-wrap gap-2'>
                  {logoPalette.map(color => (
                    <button
                      key={color}
                      type='button'
                      className='size-9 rounded-full border-2 border-background ring-1 ring-border'
                      style={{ backgroundColor: color }}
                      onClick={() => {
                        updateField('theme_preset', 'custom')
                        updateField('theme_primary', color)
                      }}
                      aria-label={`Use ${color} as the primary color`}
                    />
                  ))}
                </div>
              </div>
            )}

            <div className='grid gap-4 md:grid-cols-3'>
              <label className='flex flex-col gap-1.5 text-sm'>
                <span className='font-medium'>Heading font</span>
                <select
                  className='h-9 rounded-md border bg-background px-3'
                  value={settings.theme_heading_font}
                  onChange={event => updateField('theme_heading_font', event.target.value as GeneralSettingsRecord['theme_heading_font'])}
                >
                  <option value='geist'>Geist</option>
                  <option value='inter'>Inter</option>
                  <option value='serif'>Serif</option>
                  <option value='mono'>Monospace</option>
                </select>
              </label>
              <label className='flex flex-col gap-1.5 text-sm'>
                <span className='font-medium'>Interface font</span>
                <select
                  className='h-9 rounded-md border bg-background px-3'
                  value={settings.theme_font}
                  onChange={event => updateField('theme_font', event.target.value as GeneralSettingsRecord['theme_font'])}
                >
                  <option value='geist'>Geist</option>
                  <option value='inter'>Inter</option>
                  <option value='serif'>Serif</option>
                  <option value='mono'>Monospace</option>
                </select>
              </label>
              <label className='flex flex-col gap-1.5 text-sm'>
                <span className='font-medium'>Corner radius</span>
                <select
                  className='h-9 rounded-md border bg-background px-3'
                  value={settings.theme_radius}
                  onChange={event => updateField('theme_radius', event.target.value as GeneralSettingsRecord['theme_radius'])}
                >
                  <option value='sharp'>Sharp</option>
                  <option value='rounded'>Rounded</option>
                  <option value='pill'>Soft pill</option>
                </select>
              </label>
            </div>
          </CardContent>
        </Card>
      )}

      {(showIdentity || showBrand || showReceipt) && (
        <div
        className={`grid gap-5 ${
          showTwoColumn
            ? 'xl:grid-cols-[minmax(0,1.4fr)_minmax(18rem,0.8fr)]'
            : ''
        }`}
      >
        <div className='flex flex-col gap-5'>
          {showIdentity && <Card data-tour='settings-general'>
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
          </Card>}

          {showReceipt && <Card data-tour='settings-receipt'>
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
          </Card>}
        </div>

        {(showBrand || showReceipt) && <div className='flex flex-col gap-5'>
          {showBrand && <Card data-tour='settings-brand'>
            <CardHeader>
              <CardTitle>Brand assets</CardTitle>
              <CardDescription>Use your own logo in the sidebar and receipts, and favicon in browser tabs.</CardDescription>
            </CardHeader>
            <CardContent className='grid gap-4 sm:grid-cols-2 xl:grid-cols-1'>
              {assetPanel('logo')}
              {assetPanel('favicon')}
            </CardContent>
          </Card>}

          {showReceipt && <Card className='overflow-hidden'>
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
          </Card>}
        </div>}
        </div>
      )}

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
