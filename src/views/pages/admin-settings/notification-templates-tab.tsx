'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'

import { BadgeCheck, Bell, CreditCard, LoaderCircle, Mail, MessageSquareText, PackageCheck, Truck } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { Textarea } from '@/components/ui/textarea'
import {
  getAdminNotificationTemplates,
  updateAdminNotificationTemplate,
  type NotificationTemplateRecord,
} from '@/lib/admin-settings-api'

const events = [
  {
    code: 'marketplace_order_created',
    title: 'Order received',
    description: 'Sent after a customer places an order on the storefront.',
    icon: Bell,
  },
  {
    code: 'payment_confirmed',
    title: 'Payment confirmed',
    description: 'Sent when payment for an order is confirmed.',
    icon: CreditCard,
  },
  {
    code: 'delivery_packed',
    title: 'Order packed',
    description: 'Sent when the order is packed and ready for delivery.',
    icon: PackageCheck,
  },
  {
    code: 'delivery_out_for_delivery',
    title: 'Out for delivery',
    description: 'Sent when the order leaves for the customer.',
    icon: Truck,
  },
  {
    code: 'delivery_delivered',
    title: 'Order delivered',
    description: 'Sent after the delivery is marked complete.',
    icon: BadgeCheck,
  },
] as const

const availableVariables = ['sale_number', 'customer_name', 'total', 'currency', 'delivery_status']

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const NotificationTemplatesTab = () => {
  const [templates, setTemplates] = useState<NotificationTemplateRecord[]>([])
  const [savedTemplates, setSavedTemplates] = useState<NotificationTemplateRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [savingId, setSavingId] = useState<number | null>(null)

  const loadData = useCallback(async () => {
    try {
      const records = await getAdminNotificationTemplates()

      setTemplates(records)
      setSavedTemplates(records)
      setLoadError(null)
    } catch (error) {
      setLoadError(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }, [])

  useEffect(() => {
    // Load asynchronously on mount; state updates follow the API response.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadData()
  }, [loadData])

  const missingTemplates = useMemo(
    () =>
      events.flatMap(event =>
        (['sms', 'email'] as const)
          .filter(channel => !templates.some(template => template.code === event.code && template.channel === channel))
          .map(channel => `${event.title} (${channel})`)
      ),
    [templates]
  )

  const updateDraft = (id: number, changes: Partial<NotificationTemplateRecord>) => {
    setTemplates(current => current.map(template => (template.id === id ? { ...template, ...changes } : template)))
  }

  const saveTemplate = async (template: NotificationTemplateRecord) => {
    setSavingId(template.id)

    try {
      const updated = await updateAdminNotificationTemplate(template.id, {
        body: template.body,
        ...(template.channel === 'email' ? { subject: template.subject ?? '' } : {}),
        is_active: template.is_active,
      })

      setTemplates(current => current.map(item => (item.id === updated.id ? updated : item)))
      setSavedTemplates(current => current.map(item => (item.id === updated.id ? updated : item)))
      toast.success(`${template.name} ${template.channel.toUpperCase()} template saved.`)
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setSavingId(null)
    }
  }

  const refresh = async () => {
    setIsLoading(true)
    setLoadError(null)
    await loadData()
  }

  if (isLoading) {
    return (
      <div className='flex flex-col gap-4'>
        <Skeleton className='h-32 w-full' />
        <Skeleton className='h-64 w-full' />
      </div>
    )
  }

  if (loadError) {
    return (
      <Alert variant='destructive'>
        <AlertTitle>Message templates could not load</AlertTitle>
        <AlertDescription className='flex flex-col gap-3'>
          <span>{loadError}</span>
          <Button className='w-fit' onClick={() => void refresh()}>
            Retry
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  return (
    <div className='flex flex-col gap-5'>
      <Card data-tour='settings-templates' className='overflow-hidden border-primary/20'>
        <CardHeader className='bg-muted/40'>
          <div className='flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between'>
            <div className='flex items-start gap-3'>
              <div className='bg-primary/10 text-primary mt-0.5 rounded-lg p-2.5'>
                <MessageSquareText className='size-5' />
              </div>
              <div>
                <CardTitle>Customer message templates</CardTitle>
                <CardDescription className='mt-1 max-w-2xl'>
                  Customize the SMS and email customers receive as their order moves through the store. Changes take
                  effect for new messages; already-sent messages are unchanged.
                </CardDescription>
              </div>
            </div>
            <Badge variant='outline' className='w-fit gap-1.5'>
              <Mail className='size-3.5' />
              5 events · 10 templates
            </Badge>
          </div>
        </CardHeader>
        <CardContent className='pt-5'>
          <p className='text-muted-foreground mb-3 text-xs font-medium tracking-wide uppercase'>Available placeholders</p>
          <div className='flex flex-wrap gap-2'>
            {availableVariables.map(variable => (
              <code key={variable} className='bg-muted rounded-md px-2 py-1 text-xs'>
                {'{' + variable + '}'}
              </code>
            ))}
          </div>
          <p className='text-muted-foreground mt-3 text-xs'>
            Use placeholders exactly as shown. SMS messages can contain up to 1,600 characters.
          </p>
        </CardContent>
      </Card>

      {missingTemplates.length > 0 && (
        <Alert variant='destructive'>
          <AlertTitle>Some templates are missing</AlertTitle>
          <AlertDescription>
            Run the latest Laravel database migrations to install the defaults. Missing: {missingTemplates.join(', ')}.
          </AlertDescription>
        </Alert>
      )}

      {events.map(event => {
        const Icon = event.icon

        return (
          <Card key={event.code}>
            <CardHeader className='pb-4'>
              <div className='flex items-start gap-3'>
                <div className='bg-muted text-muted-foreground rounded-lg p-2'>
                  <Icon className='size-4' />
                </div>
                <div>
                  <CardTitle className='text-base'>{event.title}</CardTitle>
                  <CardDescription className='mt-1'>{event.description}</CardDescription>
                </div>
              </div>
            </CardHeader>
            <CardContent className='grid gap-4 lg:grid-cols-2'>
              {(['sms', 'email'] as const).map(channel => {
                const template = templates.find(item => item.code === event.code && item.channel === channel)
                const saved = template && savedTemplates.find(item => item.id === template.id)

                const isDirty =
                  template &&
                  saved &&
                  (template.body !== saved.body ||
                    template.subject !== saved.subject ||
                    template.is_active !== saved.is_active)

                if (!template) {
                  return (
                    <div key={channel} className='border-border/70 bg-muted/20 rounded-lg border border-dashed p-4'>
                      <p className='text-sm font-medium'>{channel === 'sms' ? 'SMS' : 'Email'}</p>
                      <p className='text-muted-foreground mt-1 text-sm'>This template is not available yet.</p>
                    </div>
                  )
                }

                return (
                  <section key={template.id} className='border-border/70 rounded-lg border p-4'>
                    <div className='mb-4 flex items-center justify-between gap-3'>
                      <div className='flex items-center gap-2'>
                        {channel === 'sms' ? (
                          <MessageSquareText className='text-muted-foreground size-4' />
                        ) : (
                          <Mail className='text-muted-foreground size-4' />
                        )}
                        <h3 className='text-sm font-semibold'>{channel === 'sms' ? 'SMS' : 'Email'}</h3>
                      </div>
                      <div className='flex items-center gap-2'>
                        <span className='text-muted-foreground text-xs'>{template.is_active ? 'Active' : 'Paused'}</span>
                        <Switch
                          aria-label={`${event.title} ${channel} template active`}
                          checked={template.is_active}
                          onCheckedChange={isActive => updateDraft(template.id, { is_active: isActive })}
                        />
                      </div>
                    </div>

                    {channel === 'email' && (
                      <label className='mb-4 block space-y-2'>
                        <span className='text-sm font-medium'>Subject</span>
                        <Input
                          maxLength={255}
                          value={template.subject ?? ''}
                          onChange={event => updateDraft(template.id, { subject: event.target.value })}
                        />
                      </label>
                    )}

                    <label className='block space-y-2'>
                      <span className='text-sm font-medium'>Message</span>
                      <Textarea
                        className='min-h-32 resize-y'
                        maxLength={channel === 'sms' ? 1600 : 100000}
                        value={template.body}
                        onChange={event => updateDraft(template.id, { body: event.target.value })}
                      />
                    </label>

                    <div className='mt-3 flex items-center justify-between gap-3'>
                      <span className='text-muted-foreground text-xs'>
                        {channel === 'sms' ? `${template.body.length} / 1,600 characters` : 'Placeholders are filled when sent'}
                      </span>
                      <Button
                        size='sm'
                        disabled={!isDirty || savingId === template.id || !template.body.trim() ||
                          (channel === 'email' && !template.subject?.trim())}
                        onClick={() => void saveTemplate(template)}
                      >
                        {savingId === template.id && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                        Save {channel}
                      </Button>
                    </div>
                  </section>
                )
              })}
            </CardContent>
          </Card>
        )
      })}
    </div>
  )
}

export default NotificationTemplatesTab
