'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import type { ColumnDef } from '@tanstack/react-table'
import { getCoreRowModel, getPaginationRowModel, useReactTable } from '@tanstack/react-table'
import { Copy, KeyRound, LoaderCircle, Plus, RefreshCw, RotateCw, Webhook } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { Checkbox } from '@/components/ui/checkbox'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import {
  createChannelClient,
  createChannelWebhook,
  createSalesChannel,
  getChannelProducts,
  getChannelClients,
  getChannelWebhooks,
  getChannelWebhookDeliveries,
  getSalesChannels,
  replayChannelWebhookDelivery,
  revokeChannelClient,
  rotateChannelClient,
  rotateChannelWebhook,
  setChannelProductPublished,
  updateChannelWebhook,
  type ApiClientRecord,
  type ChannelWebhookRecord,
  type GeneratedCredential,
  type SalesChannelRecord,
  type WebhookDeliveryRecord,
} from '@/lib/admin-settings-api'
import { getAdminLocations, type StoreLocationRecord } from '@/lib/admin-settings-api'
import { getAllProducts, type CatalogProduct } from '@/lib/catalog-inventory-api'

const scopes = [
  'catalog:read',
  'catalog:write',
  'availability:read',
  'orders:read',
  'orders:write',
  'customers:write',
  'sync:read',
  'webhooks:manage',
]

const webhookEvents = [
  'product.created',
  'product.updated',
  'product.deleted',
  'price.updated',
  'availability.changed',
  'order.created',
  'order.updated',
  'order.status_changed',
  'shipment.created',
  'customer.created',
  'customer.updated',
  'loyalty.balance_changed',
  'refund.created',
  'coupon.updated',
]

const ApiWebhooksTab = () => {
  const [channels, setChannels] = useState<SalesChannelRecord[]>([])
  const [locations, setLocations] = useState<StoreLocationRecord[]>([])
  const [channelId, setChannelId] = useState('')
  const [clients, setClients] = useState<ApiClientRecord[]>([])
  const [webhooks, setWebhooks] = useState<ChannelWebhookRecord[]>([])
  const [deliveries, setDeliveries] = useState<WebhookDeliveryRecord[]>([])
  const [products, setProducts] = useState<CatalogProduct[]>([])
  const [publishedProductIds, setPublishedProductIds] = useState<number[]>([])
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [credential, setCredential] = useState<GeneratedCredential | null>(null)
  const [channelDraft, setChannelDraft] = useState({ code: '', name: '', location: '', type: 'storefront' as SalesChannelRecord['channel_type'], currency: 'GHS' })
  const [clientName, setClientName] = useState('')
  const [clientWebsiteOrigin, setClientWebsiteOrigin] = useState('')
  const [clientScopes, setClientScopes] = useState<string[]>(['catalog:read', 'availability:read'])
  const [webhookUrl, setWebhookUrl] = useState('')
  const [selectedEvents, setSelectedEvents] = useState<string[]>(['product.updated', 'availability.changed', 'order.created', 'order.updated'])

  const loadChannels = useCallback(async () => {
    try {
      const [channelResult, locationResult] = await Promise.all([getSalesChannels(), getAdminLocations()])

      setChannels(channelResult)
      setLocations(locationResult)
      setChannelId(current => current || (channelResult[0] ? String(channelResult[0].id) : ''))
      const primary = locationResult.find(item => item.is_primary) ?? locationResult[0]

      if (primary) {
        setChannelDraft(current => ({ ...current, location: current.location || String(primary.id), currency: primary.currency || current.currency }))
      }
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not load API settings.')
    } finally {
      setLoading(false)
    }
  }, [])

  const loadChannelDetails = useCallback(async (id: number) => {
    try {
      const [clientResult, webhookResult, deliveryResult, channelProducts, productList] = await Promise.all([
        getChannelClients(id),
        getChannelWebhooks(id),
        getChannelWebhookDeliveries(id),
        getChannelProducts(id),
        getAllProducts(),
      ])

      setClients(clientResult)
      setWebhooks(webhookResult)
      setDeliveries(deliveryResult.data)
      setProducts(productList)
      setPublishedProductIds(channelProducts.filter(product => product.pivot?.is_published).map(product => product.id))
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not load channel API and webhook details.')
    }
  }, [])

  // Load channels and locations from the backend when this settings tab mounts.

  useEffect(() => { void loadChannels() }, [loadChannels])
  useEffect(() => {
    // Load the selected channel's data after its identifier changes.

    if (channelId) void loadChannelDetails(Number(channelId))
  }, [channelId, loadChannelDetails])

  const selectedChannel = channels.find(channel => String(channel.id) === channelId)

  const submitChannel = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSaving(true)

    try {
      const result = await createSalesChannel({
        code: channelDraft.code.trim(),
        name: channelDraft.name.trim(),
        channel_type: channelDraft.type,
        store_location_id: Number(channelDraft.location),
        currency: channelDraft.currency.trim().toUpperCase(),
        is_sandbox: false,
      })

      await loadChannels()
      setChannelId(String(result.id))
      toast.success('Sales channel created.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not create sales channel.')
    } finally {
      setSaving(false)
    }
  }

  const submitClient = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!channelId || !clientScopes.length) return
    setSaving(true)

    try {
      const websiteOrigin = clientWebsiteOrigin.trim()
      let allowedOrigins: string[] | undefined

      if (websiteOrigin) {
        const parsedOrigin = new URL(websiteOrigin)

        if (!['http:', 'https:'].includes(parsedOrigin.protocol) || parsedOrigin.pathname !== '/' || parsedOrigin.search || parsedOrigin.hash) {
          throw new Error('Enter only the website origin, such as https://shop.example.com.')
        }

        allowedOrigins = [parsedOrigin.origin]
      }

      const result = await createChannelClient(Number(channelId), {
        name: clientName.trim(),
        scopes: clientScopes,
        ...(allowedOrigins ? { allowed_origins: allowedOrigins } : {}),
      })

      setCredential(result)
      setClientName('')
      setClientWebsiteOrigin('')
      await loadChannelDetails(Number(channelId))
      toast.success('API client created. Copy its secret now.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not create API client.')
    } finally {
      setSaving(false)
    }
  }

  const submitWebhook = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!channelId || !selectedEvents.length) return
    setSaving(true)

    try {
      const result = await createChannelWebhook(Number(channelId), { url: webhookUrl.trim(), event_types: selectedEvents })

      setCredential(result)
      setWebhookUrl('')
      await loadChannelDetails(Number(channelId))
      toast.success('Webhook endpoint created. Copy its signing secret now.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not create webhook endpoint.')
    } finally {
      setSaving(false)
    }
  }

  const rotateClient = async (client: ApiClientRecord) => {
    if (!channelId || !window.confirm(`Rotate the secret for ${client.name}? The existing secret will stop working.`)) return

    try {
      setCredential(await rotateChannelClient(Number(channelId), client.id))
      await loadChannelDetails(Number(channelId))
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not rotate API client secret.')
    }
  }

  const toggleClient = async (client: ApiClientRecord) => {
    if (!channelId || !window.confirm(`Revoke access for ${client.name}?`)) return

    try {
      await revokeChannelClient(Number(channelId), client.id)
      await loadChannelDetails(Number(channelId))
      toast.success('API client revoked.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not revoke API client.')
    }
  }

  const toggleWebhook = async (webhook: ChannelWebhookRecord) => {
    if (!channelId) return

    try {
      await updateChannelWebhook(Number(channelId), webhook.id, { is_active: !webhook.is_active })
      await loadChannelDetails(Number(channelId))
      toast.success(webhook.is_active ? 'Webhook paused.' : 'Webhook enabled.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update webhook.')
    }
  }

  const rotateWebhook = async (webhook: ChannelWebhookRecord) => {
    if (!channelId || !window.confirm('Rotate this signing secret? Existing signature validation will fail until the receiver is updated.')) return

    try {
      setCredential(await rotateChannelWebhook(Number(channelId), webhook.id))
      await loadChannelDetails(Number(channelId))
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not rotate webhook secret.')
    }
  }

  const replayDelivery = async (delivery: WebhookDeliveryRecord) => {
    if (!channelId) return

    try {
      await replayChannelWebhookDelivery(Number(channelId), delivery.id)
      await loadChannelDetails(Number(channelId))
      toast.success('Webhook delivery queued for retry.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not retry webhook delivery.')
    }
  }

  const deliveryColumns = useMemo<ColumnDef<WebhookDeliveryRecord>[]>(
    () => [
      {
        accessorKey: 'event',
        header: 'Event',
        enableSorting: false,
        cell: ({ row }) => <div><div className='font-medium'>{row.original.event}</div><div className='text-xs text-muted-foreground'>{row.original.event_id}</div></div>
      },
      { accessorKey: 'subscription.url', id: 'endpoint', header: 'Endpoint', enableSorting: false, cell: ({ row }) => <span className='block max-w-64 truncate'>{row.original.subscription?.url ?? '—'}</span> },
      {
        accessorKey: 'status',
        header: 'Status',
        enableSorting: false,
        cell: ({ row }) => <Badge variant={row.original.status === 'delivered' ? 'default' : row.original.status === 'dead_letter' ? 'destructive' : 'secondary'}>{row.original.status}</Badge>
      },
      { accessorKey: 'attempt_count', header: 'Attempts', enableSorting: false },
      { accessorKey: 'response_status', header: 'Response', enableSorting: false, cell: ({ row }) => row.original.response_status ?? '—' }
    ],
    []
  )

  // eslint-disable-next-line react-hooks/incompatible-library
  const deliveryTable = useReactTable({
    data: deliveries,
    columns: deliveryColumns,
    getCoreRowModel: getCoreRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    getRowId: delivery => String(delivery.id)
  })

  const toggleProductPublished = async (product: CatalogProduct, published: boolean) => {
    if (!channelId) return

    try {
      await setChannelProductPublished(Number(channelId), product.id, published)
      setPublishedProductIds(current => published
        ? [...new Set([...current, product.id])]
        : current.filter(id => id !== product.id))
      toast.success(published ? `${product.name} published to ${selectedChannel?.name}.` : `${product.name} removed from the channel.`)
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update channel product visibility.')
    }
  }

  const copySecret = async () => {
    if (!credential?.secret) return

    try {
      await navigator.clipboard.writeText(credential.secret)
      toast.success('Secret copied.')
    } catch {
      toast.error('Clipboard access is unavailable. Select and copy the secret manually.')
    }
  }

  if (loading) return <div className='flex flex-col gap-3'><Skeleton className='h-16 w-full' /><Skeleton className='h-48 w-full' /></div>

  return (
    <div className='flex flex-col gap-5'>
      {credential && (
        <Alert>
          <KeyRound />
          <AlertTitle>Copy this secret now</AlertTitle>
          <AlertDescription className='flex flex-col gap-3'>
            <p>{credential.secret_notice}</p>
            <div className='flex flex-wrap items-center gap-2'>
              <code className='max-w-full break-all rounded bg-muted px-2 py-1'>{credential.client?.key_id ? `${credential.client.key_id} · ` : ''}{credential.secret}</code>
              <Button size='sm' variant='outline' onClick={() => void copySecret()}><Copy data-icon='inline-start' />Copy</Button>
              <Button size='sm' variant='ghost' onClick={() => setCredential(null)}>Dismiss</Button>
            </div>
          </AlertDescription>
        </Alert>
      )}

      <Card data-tour='settings-api'>
        <CardHeader>
          <CardTitle>Sales channels</CardTitle>
          <CardDescription>Create a channel for a storefront or external system. API keys are scoped to one channel and never shown again after creation.</CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-4'>
          {channels.length > 0 && (
            <Field className='max-w-md'>
              <FieldLabel>Manage channel</FieldLabel>
              <Select value={channelId} items={channels.map(channel => ({ value: String(channel.id), label: `${channel.name} · ${channel.code}` }))} onValueChange={value => setChannelId(value ?? '')}>
                <SelectTrigger><SelectValue placeholder='Choose a sales channel' /></SelectTrigger>
                <SelectContent><SelectGroup>{channels.map(channel => <SelectItem key={channel.id} value={String(channel.id)}>{channel.name} · {channel.code}</SelectItem>)}</SelectGroup></SelectContent>
              </Select>
            </Field>
          )}
          <form onSubmit={event => void submitChannel(event)}>
            <FieldGroup className='grid gap-3 sm:grid-cols-2 lg:grid-cols-3'>
              <Field><FieldLabel htmlFor='channel-name'>New channel name</FieldLabel><Input id='channel-name' required value={channelDraft.name} onChange={event => setChannelDraft({ ...channelDraft, name: event.target.value })} placeholder='Online storefront' /></Field>
              <Field><FieldLabel htmlFor='channel-code'>Channel code</FieldLabel><Input id='channel-code' required pattern='[A-Za-z0-9_-]+' value={channelDraft.code} onChange={event => setChannelDraft({ ...channelDraft, code: event.target.value })} placeholder='online-store' /></Field>
              <Field><FieldLabel>Channel type</FieldLabel><Select value={channelDraft.type} items={[{ value: 'storefront', label: 'Storefront' }, { value: 'marketplace', label: 'Marketplace' }, { value: 'shop_pos', label: 'POS' }]} onValueChange={value => setChannelDraft({ ...channelDraft, type: (value ?? 'storefront') as SalesChannelRecord['channel_type'] })}><SelectTrigger><SelectValue /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='storefront'>Storefront</SelectItem><SelectItem value='marketplace'>Marketplace</SelectItem><SelectItem value='shop_pos'>POS</SelectItem></SelectGroup></SelectContent></Select></Field>
              <Field><FieldLabel>Stock location</FieldLabel><Select value={channelDraft.location} items={locations.filter(location => location.is_active).map(location => ({ value: String(location.id), label: location.name }))} onValueChange={value => setChannelDraft({ ...channelDraft, location: value ?? '' })}><SelectTrigger><SelectValue placeholder='Choose a location' /></SelectTrigger><SelectContent><SelectGroup>{locations.filter(location => location.is_active).map(location => <SelectItem key={location.id} value={String(location.id)}>{location.name}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>
              <Field><FieldLabel htmlFor='channel-currency'>Currency</FieldLabel><Input id='channel-currency' required maxLength={3} value={channelDraft.currency} onChange={event => setChannelDraft({ ...channelDraft, currency: event.target.value })} /></Field>
            </FieldGroup>
            <div className='mt-3'><Button type='submit' disabled={saving || !channelDraft.location}><Plus data-icon='inline-start' />Create channel</Button></div>
          </form>
        </CardContent>
      </Card>

      {selectedChannel && (
        <>
          <Card>
            <CardHeader><CardTitle>Storefront catalog</CardTitle><CardDescription>Choose which active products are published to {selectedChannel.name}. Changes are reflected in the channel product API.</CardDescription></CardHeader>
            <CardContent>
              <div className='max-h-80 overflow-y-auto rounded-md border'>
                {products.map(product => <label key={product.id} className='flex items-center justify-between gap-3 border-b p-3 last:border-0'>
                  <div><p className='font-medium'>{product.name}</p><p className='text-xs text-muted-foreground'>{product.sku} · {product.price}</p></div>
                  <Checkbox checked={publishedProductIds.includes(product.id)} onCheckedChange={checked => void toggleProductPublished(product, checked === true)} aria-label={`Publish ${product.name} to ${selectedChannel.name}`} />
                </label>)}
                {!products.length && <p className='p-4 text-sm text-muted-foreground'>Add active products to the catalog before publishing.</p>}
              </div>
            </CardContent>
          </Card>

          <div className='grid gap-5 xl:grid-cols-2'>
            <Card>
              <CardHeader><CardTitle>REST API clients</CardTitle><CardDescription>Connect WooCommerce, WordPress or a custom storefront using the versioned Integration API.</CardDescription></CardHeader>
              <CardContent className='flex flex-col gap-4'>
                <form onSubmit={event => void submitClient(event)} className='flex flex-col gap-3'>
                  <Field><FieldLabel htmlFor='client-name'>Client name</FieldLabel><Input id='client-name' required value={clientName} onChange={event => setClientName(event.target.value)} placeholder='WooCommerce production' /></Field>
                  <Field><FieldLabel htmlFor='client-origin'>Website origin (optional)</FieldLabel><Input id='client-origin' type='url' value={clientWebsiteOrigin} onChange={event => setClientWebsiteOrigin(event.target.value)} placeholder='https://shop.example.com' /><FieldDescription>Origin only — no page path. API secrets must stay on your website server, not in browser code.</FieldDescription></Field>
                  <Field><FieldLabel>Permissions (scopes)</FieldLabel><FieldGroup className='grid gap-2 sm:grid-cols-2'>{scopes.map(scope => <label key={scope} className='flex items-center gap-2 rounded-md border p-2 text-sm'><Checkbox checked={clientScopes.includes(scope)} onCheckedChange={checked => setClientScopes(current => checked === true ? [...current, scope] : current.filter(item => item !== scope))} /><span>{scope}</span></label>)}</FieldGroup></Field>
                  <Button type='submit' disabled={saving || !clientScopes.length}><Plus data-icon='inline-start' />Create API client</Button>
                </form>
                <div className='flex flex-col divide-y rounded-md border'>
                  {clients.map(client => <div key={client.id} className='flex flex-wrap items-center justify-between gap-3 p-3'>
                    <div><p className='font-medium'>{client.name} <Badge variant={client.is_active ? 'default' : 'outline'}>{client.is_active ? 'Active' : 'Revoked'}</Badge></p><p className='text-xs text-muted-foreground'>Key ID: {client.key_id} · {client.scopes.join(', ')}</p>{client.allowed_origins?.length ? <p className='mt-1 text-xs text-muted-foreground'>Website origin: {client.allowed_origins.join(', ')}</p> : null}</div>
                    <div className='flex gap-2'><Button size='sm' variant='outline' disabled={!client.is_active} onClick={() => void rotateClient(client)}><RotateCw data-icon='inline-start' />Rotate</Button>{client.is_active && <Button size='sm' variant='ghost' onClick={() => void toggleClient(client)}>Revoke</Button>}</div>
                  </div>)}
                  {!clients.length && <p className='p-4 text-sm text-muted-foreground'>No API clients have been issued for this channel.</p>}
                </div>
                <p className='text-xs text-muted-foreground'>API base: <code>/api/integration/v1</code> · Send the key ID and secret in <code>X-API-Key-Id</code> and <code>X-API-Key-Secret</code>.</p>
              </CardContent>
            </Card>

            <Card>
              <CardHeader><CardTitle>Outgoing webhooks</CardTitle><CardDescription>Send signed events to your website when products, availability or orders change. HTTPS endpoints only.</CardDescription></CardHeader>
              <CardContent className='flex flex-col gap-4'>
                <form onSubmit={event => void submitWebhook(event)} className='flex flex-col gap-3'>
                  <Field><FieldLabel htmlFor='webhook-url'>Receiver URL</FieldLabel><Input id='webhook-url' type='url' required value={webhookUrl} onChange={event => setWebhookUrl(event.target.value)} placeholder='https://store.example.com/hooks/retailpro' /><FieldDescription>Must use HTTPS and resolve to a public host.</FieldDescription></Field>
                  <Field><FieldLabel>Events</FieldLabel><FieldGroup className='grid gap-2 sm:grid-cols-2'>{webhookEvents.map(eventName => <label key={eventName} className='flex items-center gap-2 rounded-md border p-2 text-sm'><Checkbox checked={selectedEvents.includes(eventName)} onCheckedChange={checked => setSelectedEvents(current => checked === true ? [...current, eventName] : current.filter(item => item !== eventName))} /><span>{eventName}</span></label>)}</FieldGroup></Field>
                  <Button type='submit' disabled={saving || !selectedEvents.length}><Webhook data-icon='inline-start' />Add webhook</Button>
                </form>
                <div className='flex flex-col divide-y rounded-md border'>
                  {webhooks.map(webhook => <div key={webhook.id} className='flex flex-wrap items-center justify-between gap-3 p-3'>
                    <div className='min-w-0'><p className='break-all font-medium'>{webhook.url}</p><p className='text-xs text-muted-foreground'>{webhook.event_types.join(', ')} · {webhook.deliveries_count} deliveries</p></div>
                    <div className='flex gap-2'><Button size='sm' variant='outline' onClick={() => void rotateWebhook(webhook)}><RotateCw data-icon='inline-start' />Rotate secret</Button><Button size='sm' variant='ghost' onClick={() => void toggleWebhook(webhook)}>{webhook.is_active ? 'Pause' : 'Enable'}</Button></div>
                  </div>)}
                  {!webhooks.length && <p className='p-4 text-sm text-muted-foreground'>No webhook endpoints configured.</p>}
                </div>
              </CardContent>
            </Card>
          </div>

          <Card>
            <CardHeader className='flex-row items-center justify-between'><div><CardTitle>Webhook delivery log</CardTitle><CardDescription>Review recent delivery attempts and retry events that landed in the dead-letter queue.</CardDescription></div><Button variant='outline' size='icon' aria-label='Refresh delivery log' onClick={() => void loadChannelDetails(Number(channelId))}><RefreshCw /></Button></CardHeader>
            <CardContent>
              <DataTableShell
                table={deliveryTable}
                loading={loading}
                rowCount={deliveries.length}
                emptyState='No webhook deliveries have been recorded.'
                renderRowActions={row => (row.original.status === 'dead_letter' || row.original.status === 'pending')
                  ? <DropdownMenuItem onClick={() => void replayDelivery(row.original)}>Retry delivery</DropdownMenuItem>
                  : null}
              />
            </CardContent>
          </Card>
        </>
      )}
      {!channels.length && <p className='text-sm text-muted-foreground'>Create your first sales channel above to generate API credentials and manage webhooks.</p>}
      {saving && <p className='sr-only'><LoaderCircle className='animate-spin' />Saving API settings</p>}
    </div>
  )
}

export default ApiWebhooksTab
