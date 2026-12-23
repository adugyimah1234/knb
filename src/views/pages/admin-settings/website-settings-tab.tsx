'use client'

import { useCallback, useEffect, useState } from 'react'

import { ArrowRight, Globe2, LoaderCircle, Store } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { getWebsiteSettings, saveWebsiteSettings, type WebsiteSettingsRecord } from '@/lib/admin-settings-api'

type WebsiteSettingsTabProps = {
  onOpenTab: (tab: string) => void
}

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const WebsiteSettingsTab = ({ onOpenTab }: WebsiteSettingsTabProps) => {
  const [settings, setSettings] = useState<WebsiteSettingsRecord | null>(null)
  const [isLoading, setIsLoading] = useState(true)
  const [isSaving, setIsSaving] = useState(false)
  const [loadError, setLoadError] = useState<string | null>(null)

  const loadSettings = useCallback(async () => {
    try {
      setSettings(await getWebsiteSettings())
      setLoadError(null)
    } catch (error) {
      setLoadError(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }, [])

  useEffect(() => {
    // Load asynchronously on mount; state updates follow the settings API response.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadSettings()
  }, [loadSettings])

  const toggleStorefront = async (enabled: boolean) => {
    setIsSaving(true)

    try {
      const saved = await saveWebsiteSettings({ storefront_enabled: enabled })

      setSettings(saved)
      toast.success(enabled ? 'Online storefront enabled.' : 'Online storefront disabled.')
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  if (isLoading) {
    return <Skeleton className='h-80 w-full' />
  }

  if (!settings) {
    return (
      <Alert variant='destructive'>
        <AlertDescription>{loadError ?? 'Website settings could not be loaded.'}</AlertDescription>
      </Alert>
    )
  }

  return (
    <div className='flex flex-col gap-5'>
      {loadError && <Alert variant='destructive'><AlertDescription>{loadError}</AlertDescription></Alert>}

      <Card data-tour='settings-website'>
        <CardHeader>
          <div className='flex items-start justify-between gap-4'>
            <div className='flex items-start gap-3'>
              <span className='flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary'>
                <Store className='size-5' />
              </span>
              <div>
                <CardTitle>RetailPro online storefront</CardTitle>
                <CardDescription className='mt-1 max-w-2xl'>
                  Enable the hosted store’s product, cart, checkout, and marketplace APIs. Disabling it blocks online
                  shopping endpoints, but leaves POS and your external website’s Integration API unchanged.
                </CardDescription>
              </div>
            </div>
            <Badge variant={settings.storefront_enabled ? 'default' : 'outline'}>
              {settings.storefront_enabled ? 'Live' : 'Paused'}
            </Badge>
          </div>
        </CardHeader>
        <CardContent className='flex flex-col gap-4'>
          <div className='flex items-center justify-between gap-4 rounded-lg border p-4'>
            <div>
              <p className='font-medium'>Allow online shopping</p>
              <p className='mt-1 text-sm text-muted-foreground'>
                {settings.storefront_enabled
                  ? 'Customers can browse and place orders through the hosted online storefront.'
                  : 'Customers cannot browse products or submit online orders until you turn the storefront back on.'}
              </p>
            </div>
            <Switch
              checked={settings.storefront_enabled}
              disabled={isSaving}
              onCheckedChange={enabled => void toggleStorefront(enabled)}
              aria-label='Enable RetailPro online storefront'
            />
          </div>
          {isSaving && (
            <p className='flex items-center gap-2 text-sm text-muted-foreground'>
              <LoaderCircle className='size-4 animate-spin' />
              Updating storefront availability…
            </p>
          )}
        </CardContent>
      </Card>

      <div className='grid gap-5 xl:grid-cols-2'>
        <Card>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'><Globe2 className='size-5' />Connect your own website</CardTitle>
            <CardDescription>
              WordPress, WooCommerce, or a custom site can use a separate channel and scoped API client.
            </CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-4'>
            <ol className='flex flex-col gap-3 text-sm'>
              <li className='flex gap-3'><span className='font-mono text-muted-foreground'>01</span><span>Create a storefront channel for the correct stock location and currency.</span></li>
              <li className='flex gap-3'><span className='font-mono text-muted-foreground'>02</span><span>Publish the products that should appear on that channel.</span></li>
              <li className='flex gap-3'><span className='font-mono text-muted-foreground'>03</span><span>Create a key with only the required scopes and restrict it to your website origin.</span></li>
            </ol>
            <Alert>
              <AlertTitle>Keep API secrets on your server</AlertTitle>
              <AlertDescription>
                Never place the API secret in browser JavaScript or a public WordPress page. Call the RetailPro API from
                your website backend and keep the secret there. You can pause or rotate a key at any time.
              </AlertDescription>
            </Alert>
            <Button className='w-fit' variant='outline' onClick={() => onOpenTab('api')}>
              Configure website API
              <ArrowRight data-icon='inline-end' />
            </Button>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>What this website area includes</CardTitle>
            <CardDescription>Choose hosted commerce, bring your own site, or use both.</CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-3 text-sm'>
            <p><strong>Hosted store:</strong> product browsing, cart, checkout, customer accounts, and order APIs.</p>
            <p><strong>Custom website:</strong> channel-scoped product, inventory, order, and webhook APIs.</p>
            <p><strong>Content management:</strong> this release controls the commerce connection and catalog publishing. A page builder for custom pages, banners, and themes is a separate CMS feature and is not included in this switch.</p>
          </CardContent>
        </Card>
      </div>
    </div>
  )
}

export default WebsiteSettingsTab
