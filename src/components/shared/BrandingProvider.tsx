'use client'

import { createContext, useContext, useEffect, useState, type ReactNode } from 'react'

import { getPublicGeneralSettings, type GeneralSettingsRecord } from '@/lib/admin-settings-api'

const defaultSettings: GeneralSettingsRecord = {
  app_name: 'RetailPro',
  business_name: 'KNB Marketplace',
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

const BrandingProvider = ({ children }: { children: ReactNode }) => {
  const [settings, setSettings] = useState(defaultSettings)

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
    iconLink.href = settings.favicon_url ?? '/favicon.ico'
    if (!iconLink.isConnected) document.head.append(iconLink)
  }, [settings.app_name, settings.favicon_url])

  return (
    <BrandingContext.Provider value={{ settings, setSettings }}>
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
