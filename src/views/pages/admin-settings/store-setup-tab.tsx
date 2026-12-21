'use client'

import { ArrowRight, CircleHelp } from 'lucide-react'
import { useRouter } from 'next/navigation'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardAction, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Separator } from '@/components/ui/separator'

type SetupStep = {
  number: string
  title: string
  description: string
  action: string
  destination: { type: 'tab'; value: string } | { type: 'route'; value: string }
}

const setupSteps: SetupStep[] = [
  {
    number: '01',
    title: 'Store location',
    description: 'Set the primary shop location where stock and sales are recorded.',
    action: 'Locations',
    destination: { type: 'tab', value: 'locations' },
  },
  {
    number: '02',
    title: 'Currency and tax',
    description: 'Confirm your base currency and the tax rates that apply to your products.',
    action: 'Tax & currency',
    destination: { type: 'tab', value: 'finance' },
  },
  {
    number: '03',
    title: 'Staff and access',
    description: 'Create staff accounts, then assign roles and permissions for each job.',
    action: 'Staff',
    destination: { type: 'tab', value: 'staff' },
  },
  {
    number: '04',
    title: 'Payments and messaging',
    description: 'Configure a payment provider, email, and SMS before sending test messages.',
    action: 'Integrations',
    destination: { type: 'tab', value: 'integrations' },
  },
  {
    number: '05',
    title: 'Products and opening stock',
    description: 'Add products with their selling prices, units, barcodes, tax, and stock.',
    action: 'Product catalog',
    destination: { type: 'route', value: '/catalog' },
  },
  {
    number: '06',
    title: 'Test a sale',
    description: 'Complete a test POS sale, then verify an online order from checkout to delivery.',
    action: 'Open POS',
    destination: { type: 'route', value: '/pos' },
  },
]

type StoreSetupTabProps = {
  onOpenTab: (tab: string) => void
}

const StoreSetupTab = ({ onOpenTab }: StoreSetupTabProps) => {
  const router = useRouter()

  const openStep = (step: SetupStep) => {
    if (step.destination.type === 'tab') {
      onOpenTab(step.destination.value)

      return
    }

    router.push(step.destination.value)
  }

  return (
    <div className='flex flex-col gap-5'>
      <header className='flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between'>
        <div>
          <Badge variant='outline' className='mb-3'>
            Administrator setup
          </Badge>
          <h2 className='text-2xl font-semibold tracking-tight'>Set up your store</h2>
          <p className='text-muted-foreground mt-1 max-w-2xl text-sm'>
            Follow this sequence to prepare your team, products, POS, and online checkout.
          </p>
        </div>
        <span className='text-muted-foreground text-sm'>Recommended order · 6 steps</span>
      </header>

      <Card>
        <CardHeader>
          <CardTitle>Setup sequence</CardTitle>
          <CardDescription>Open each section to configure it. You can return here at any time.</CardDescription>
          <CardAction>
            <Badge variant='secondary'>Start with 01</Badge>
          </CardAction>
        </CardHeader>
        <CardContent>
          <ol className='flex flex-col'>
            {setupSteps.map((step, index) => (
              <li key={step.number}>
                <div
                  className={`flex flex-col gap-3 rounded-lg px-3 py-4 sm:flex-row sm:items-center sm:justify-between ${
                    index === 0 ? 'bg-muted/60' : ''
                  }`}
                >
                  <div className='flex min-w-0 items-start gap-4'>
                    <span
                      className={`flex size-8 shrink-0 items-center justify-center rounded-full border text-xs font-semibold ${
                        index === 0
                          ? 'border-primary bg-primary text-primary-foreground'
                          : 'border-border bg-background text-muted-foreground'
                      }`}
                    >
                      {step.number}
                    </span>
                    <div className='min-w-0'>
                      <h3 className='text-sm font-medium'>{step.title}</h3>
                      <p className='text-muted-foreground mt-1 text-sm'>{step.description}</p>
                    </div>
                  </div>
                  <Button
                    variant={index === 0 ? 'default' : 'outline'}
                    size='sm'
                    className='w-fit shrink-0 sm:ml-4'
                    onClick={() => openStep(step)}
                  >
                    {step.action}
                    <ArrowRight data-icon='inline-end' />
                  </Button>
                </div>
                {index < setupSteps.length - 1 && <Separator />}
              </li>
            ))}
          </ol>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Before opening online checkout</CardTitle>
          <CardDescription>These operational requirements are separate from adding products.</CardDescription>
        </CardHeader>
        <CardContent className='flex flex-col gap-4'>
          <Alert>
            <CircleHelp />
            <AlertTitle>Delivery zones and rates need backend setup</AlertTitle>
            <AlertDescription>
              The dashboard does not yet have a screen to manage delivery areas or fees. Ask your system administrator
              to configure them through the backend before customers place online orders.
            </AlertDescription>
          </Alert>
          <p className='text-muted-foreground text-sm leading-6'>
            Start with provider test credentials. Before going live, verify payment returns and webhooks, configure the
            customer email/SMS queue worker, and confirm the storefront can reach the Laravel API.
          </p>
        </CardContent>
      </Card>
    </div>
  )
}

export default StoreSetupTab
