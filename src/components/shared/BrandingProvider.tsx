'use client'

import { createContext, useContext, useEffect, useState, useSyncExternalStore, type ReactNode } from 'react'

import { getPublicGeneralSettings, type GeneralSettingsRecord } from '@/lib/admin-settings-api'

const defaultSettings: GeneralSettingsRecord = {
  app_name: 'RetailPro',
  business_name: 'RetailPro',
  theme_preset: 'neutral',
  theme_primary: '#344054',
  theme_accent: '#edf1f6',
  theme_heading_font: 'geist',
  theme_font: 'geist',
  theme_radius: 'rounded',
  legal_name: '',
  business_email: '',
  business_phone: '',
  business_website: '',
  business_address: '',
  business_city: '',
  business_region: '',
  business_country: 'Ghana',
  business_tax_id: '',
  receipt_heading: 'Sales receipt',
  receipt_tax_notice: 'GRA E-VAT submission is manual until official integration access is provided.',
  receipt_footer: 'Thank you for shopping with us.',
  receipt_paper_width: '80mm',
  receipt_show_logo: true,
  receipt_show_business_contact: true,
  receipt_show_customer: true,
  receipt_show_cashier: true,
  receipt_show_tax_breakdown: true,
  receipt_show_payment_details: true,
  logo_url: null,
  favicon_url: null,
}

type BrandingContextValue = {
  settings: GeneralSettingsRecord
  setSettings: (settings: GeneralSettingsRecord) => void
}

const BrandingContext = createContext<BrandingContextValue | null>(null)

const subscribeToHydration = () => () => {}
const getHydratedSnapshot = () => true
const getServerHydrationSnapshot = () => false

const fontStacks = {
  geist: 'var(--font-geist-sans), ui-sans-serif, system-ui, sans-serif',
  inter: 'Inter, ui-sans-serif, system-ui, sans-serif',
  serif: 'Georgia, Cambria, "Times New Roman", serif',
  mono: 'ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace',
} as const

const presetColors: Record<string, { primary: string; accent: string }> = {
  neutral: { primary: '#344054', accent: '#edf1f6' },
  blue: { primary: '#315fc7', accent: '#e7edf8' },
  emerald: { primary: '#176b4d', accent: '#e5f2ec' },
  amber: { primary: '#8a5a13', accent: '#f3ede3' },
  rose: { primary: '#9b3b4a', accent: '#f4e9eb' },
  violet: { primary: '#7c3aed', accent: '#f0eaff' },
  orange: { primary: '#c2410c', accent: '#fff1e8' },
  cyan: { primary: '#0e7490', accent: '#e8f7fa' },
}

const applyTheme = (settings: GeneralSettingsRecord) => {
  const preset = presetColors[settings.theme_preset]
  const primary = settings.theme_preset === 'custom'
    ? settings.theme_primary
    : preset?.primary ?? settings.theme_primary
  const accent = settings.theme_preset === 'custom'
    ? settings.theme_accent
    : preset?.accent ?? settings.theme_accent
  const radius = settings.theme_radius === 'sharp' ? '0.25rem' : settings.theme_radius === 'pill' ? '0.75rem' : '0.625rem'
  const root = document.documentElement
  const isDark = root.classList.contains('dark')
  const tint = (color: string, amount = 0.11) => {
    const hex = color.replace('#', '')
    if (!/^[0-9a-f]{6}$/i.test(hex)) return isDark ? '#263444' : '#edf1f6'
    const channels = [0, 2, 4].map(index => parseInt(hex.slice(index, index + 2), 16))
    const base = isDark ? [12, 18, 25] : [255, 255, 255]
    const mixed = channels.map((channel, index) =>
      Math.round(channel * amount + base[index] * (1 - amount))
    )
    return `#${mixed.map(value => value.toString(16).padStart(2, '0')).join('')}`
  }
  const tintColor = tint(accent)

  root.style.setProperty('--primary', primary)
  root.style.setProperty('--ring', primary)
  root.style.setProperty('--sidebar-primary', primary)
  root.style.setProperty('--sidebar-ring', primary)
  root.style.setProperty('--accent', tintColor)
  root.style.setProperty('--accent-foreground', primary)
  root.style.setProperty('--secondary', tintColor)
  root.style.setProperty('--secondary-foreground', primary)
  root.style.setProperty('--sidebar-accent', tintColor)
  root.style.setProperty('--sidebar-accent-foreground', primary)
  root.style.setProperty('--chart-1', primary)
  root.style.setProperty('--radius', radius)
  root.style.setProperty('--font-sans', fontStacks[settings.theme_font])
  root.style.setProperty('--font-heading', fontStacks[settings.theme_heading_font])
}

const BrandingProvider = ({ children }: { children: ReactNode }) => {
  const [settings, setSettings] = useState(defaultSettings)

  const isHydrated = useSyncExternalStore(
    subscribeToHydration,
    getHydratedSnapshot,
    getServerHydrationSnapshot
  )

  useEffect(() => {
    let isCurrent = true

    void getPublicGeneralSettings()
      .then(nextSettings => {
        if (isCurrent) setSettings(nextSettings)
      })
      .catch(error => {
        console.error('Could not load public branding settings.', error)
      })

    return () => {
      isCurrent = false
    }
  }, [])

  useEffect(() => {
    document.title = settings.app_name

    const iconLink = document.querySelector<HTMLLinkElement>("link[rel='icon']") ?? document.createElement('link')

    iconLink.rel = 'icon'
    iconLink.href = settings.favicon_url ? `${settings.favicon_url}${settings.favicon_url.includes('?') ? '&' : '?'}v=${Date.now()}` : '/favicon.ico'
    if (!iconLink.isConnected) document.head.append(iconLink)
  }, [settings.app_name, settings.favicon_url])

  useEffect(() => {
    document.documentElement.dataset.theme = settings.theme_preset
  }, [settings.theme_preset])

  useEffect(() => {
    applyTheme(settings)
  }, [settings.theme_preset, settings.theme_primary, settings.theme_accent, settings.theme_heading_font, settings.theme_font, settings.theme_radius])

  return (
    <BrandingContext.Provider value={{ settings: isHydrated ? settings : defaultSettings, setSettings }}>
      {children}
    </BrandingContext.Provider>
  )
}

export const useBranding = () => {
  const value = useContext(BrandingContext)

  if (!value) throw new Error('useBranding must be used inside BrandingProvider.')

  return value
}

export default BrandingProvider
