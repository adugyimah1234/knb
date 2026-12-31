'use client'

import { useCallback, useEffect, useState } from 'react'

import { CheckCircle2, ImagePlus, LoaderCircle, MessageSquareText, Sparkles } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { PasswordInput } from '@/components/shared/password-input'
import { Skeleton } from '@/components/ui/skeleton'
import {
  createProviderIntegration,
  getProviderIntegrations,
  updateProviderIntegration,
  type ProviderIntegrationRecord,
} from '@/lib/admin-settings-api'

const TEXT_MODEL_DEFAULT = 'gemini-3.5-flash-lite'
const IMAGE_MODEL_DEFAULT = 'gemini-nano-banana-3'

const AiToolsTab = () => {
  const [integration, setIntegration] = useState<ProviderIntegrationRecord | null>(null)
  const [apiKey, setApiKey] = useState('')
  const [replacingApiKey, setReplacingApiKey] = useState(false)
  const [textModel, setTextModel] = useState(TEXT_MODEL_DEFAULT)
  const [imageModel, setImageModel] = useState(IMAGE_MODEL_DEFAULT)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)

  const load = useCallback(async () => {
    try {
      const integrations = await getProviderIntegrations()
      const record = integrations.find(item => item.driver === 'gemini') ?? null

      setIntegration(record)
      const configuration = record?.configuration

      setTextModel(typeof configuration?.text_model === 'string' ? configuration.text_model : TEXT_MODEL_DEFAULT)
      setImageModel(typeof configuration?.image_model === 'string' ? configuration.image_model : IMAGE_MODEL_DEFAULT)
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'AI settings could not be loaded.')
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    // Load persisted provider settings after mounting the settings panel.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load()
  }, [load])

  const save = async () => {
    setSaving(true)

    try {
      const payload = {
        ...(integration ? {} : {
          code: 'gemini-primary',
          name: 'Google Gemini',
          driver: 'gemini' as const,
        }),
        ...(apiKey.trim() ? { credentials: { api_key: apiKey.trim() } } : {}),
        configuration: {
          text_model: textModel.trim(),
          image_model: imageModel.trim(),
        },
        is_test_mode: false,
        is_enabled: true,
        is_default: true,
      }

      if (integration) {
        await updateProviderIntegration(integration.id, payload)
      } else {
        await createProviderIntegration(payload)
      }

      setApiKey('')
      setReplacingApiKey(false)
      toast.success('Gemini is configured and enabled.')
      await load()
    } catch (error) {
      toast.error(error instanceof Error ? error.message : 'Gemini settings could not be saved.')
    } finally {
      setSaving(false)
    }
  }

  if (loading) {
    return <div className='grid gap-4 lg:grid-cols-2'><Skeleton className='h-80 rounded-xl' /><Skeleton className='h-80 rounded-xl' /></div>
  }

  return (
    <div className='flex flex-col gap-5'>
      <Alert>
        <Sparkles />
        <AlertTitle>AI stays behind your RetailPro login</AlertTitle>
        <AlertDescription>
          Your API key is encrypted by the backend and never sent to the browser after saving. AI answers use approved read-only sales and inventory reports; no database credentials or raw SQL are exposed.
        </AlertDescription>
      </Alert>

      <Card data-tour='settings-ai'>
        <CardHeader>
          <div className='flex flex-wrap items-start justify-between gap-3'>
            <div>
              <CardTitle className='flex items-center gap-2'><Sparkles className='size-5' /> Google Gemini</CardTitle>
              <CardDescription className='mt-1'>One API key powers product-image drafts and the admin reports assistant.</CardDescription>
            </div>
            {integration?.credentials_configured && (
              <Badge variant={integration.is_enabled ? 'default' : 'secondary'}>
                <CheckCircle2 data-icon='inline-start' />
                {integration.is_enabled ? 'Enabled' : 'Saved, disabled'}
              </Badge>
            )}
          </div>
        </CardHeader>
        <CardContent className='flex flex-col gap-5'>
          <FieldGroup className='grid gap-4 lg:grid-cols-3'>
            <Field>
              <div className='flex items-center justify-between gap-2'>
                <FieldLabel htmlFor='gemini-api-key'>Gemini API key</FieldLabel>
                {integration?.credentials_configured && <Badge variant='secondary'>Configured</Badge>}
              </div>
              {integration?.credentials_configured && !replacingApiKey ? (
                <div className='flex flex-col gap-2'>
                  <Input
                    id='gemini-api-key'
                    type='text'
                    value='••••••••••••'
                    readOnly
                    aria-label='Saved Gemini API key, masked'
                  />
                  <Button type='button' variant='outline' size='sm' className='self-start' onClick={() => setReplacingApiKey(true)}>
                    Replace saved key
                  </Button>
                </div>
              ) : (
                <div className='flex flex-col gap-2'>
                  <PasswordInput
                    id='gemini-api-key'
                    autoComplete='new-password'
                    visibilityLabel='Gemini API key'
                    value={apiKey}
                    onChange={event => setApiKey(event.target.value)}
                    placeholder='Paste API key'
                    required={!integration?.credentials_configured}
                  />
                  {integration?.credentials_configured && replacingApiKey && (
                    <Button type='button' variant='ghost' size='sm' className='self-start' onClick={() => { setApiKey(''); setReplacingApiKey(false) }}>
                      Keep saved key
                    </Button>
                  )}
                </div>
              )}
              <FieldDescription>
                The saved key is masked and never sent back to your browser. Create or replace it in <a className='text-primary underline underline-offset-4' href='https://aistudio.google.com/app/apikey' target='_blank' rel='noreferrer'>Google AI Studio</a>. Google billing and quotas apply.
              </FieldDescription>
            </Field>
            <Field>
              <FieldLabel htmlFor='gemini-text-model'>Text model</FieldLabel>
              <Input id='gemini-text-model' value={textModel} onChange={event => setTextModel(event.target.value)} required />
              <FieldDescription>Used to choose reports and explain their results.</FieldDescription>
            </Field>
            <Field>
              <FieldLabel htmlFor='gemini-image-model'>Image model</FieldLabel>
              <Input id='gemini-image-model' value={imageModel} onChange={event => setImageModel(event.target.value)} required />
              <FieldDescription>Used to draft product images for staff review.</FieldDescription>
            </Field>
          </FieldGroup>
          <div className='flex flex-wrap items-center justify-between gap-3 border-t pt-4'>
            <p className='text-sm text-muted-foreground'>Generated images are previews until a staff member saves them to a product.</p>
            <Button onClick={() => void save()} disabled={saving || !textModel.trim() || !imageModel.trim() || (!integration?.credentials_configured && !apiKey.trim())}>
              {saving ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Sparkles data-icon='inline-start' />}
              {saving ? 'Saving…' : 'Save and enable Gemini'}
            </Button>
          </div>
        </CardContent>
      </Card>

      <div className='grid gap-4 lg:grid-cols-2'>
        <Card>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'><ImagePlus className='size-5' /> Product image drafts</CardTitle>
            <CardDescription>Generate a studio-style image from the product details, review it, then choose whether to save it.</CardDescription>
          </CardHeader>
          <CardContent className='text-sm text-muted-foreground'>
            AI artwork can get real-world packaging, logos, and product details wrong. Check the image before publishing it to your storefront.
          </CardContent>
        </Card>
        <Card>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'><MessageSquareText className='size-5' /> Ask your reports</CardTitle>
            <CardDescription>Ask plain-language questions about sales performance and inventory alerts.</CardDescription>
          </CardHeader>
          <CardContent className='text-sm text-muted-foreground'>
            The assistant can explain report totals and comparisons, but it cannot retrieve customer contact details or change records.
          </CardContent>
        </Card>
      </div>
    </div>
  )
}

export default AiToolsTab
