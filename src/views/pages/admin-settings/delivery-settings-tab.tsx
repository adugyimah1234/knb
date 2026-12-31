'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import type { ColumnDef } from '@tanstack/react-table'
import { getCoreRowModel, getPaginationRowModel, useReactTable } from '@tanstack/react-table'
import { LoaderCircle, Plus, Truck } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DataTableShell } from '@/components/shared/data-table-shell'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import {
  createDeliveryMethod,
  createDeliveryZone,
  createDeliveryZoneRate,
  getDeliveryMethods,
  getDeliveryZones,
  type DeliveryMethodPayload,
  type DeliveryMethodRecord,
  type DeliveryZonePayload,
  type DeliveryZoneRecord,
  type DeliveryZoneRatePayload,
} from '@/lib/admin-settings-api'

type DialogType = 'method' | 'zone' | 'rate' | null

type MethodDraft = {
  name: string
  code: string
  provider: string
  baseFee: string
  freeDeliveryMinimum: string
  estimatedDaysMin: string
  estimatedDaysMax: string
  isActive: boolean
}

type ZoneDraft = {
  name: string
  code: string
  description: string
  regions: string
  postalCodes: string
  isActive: boolean
}

type RateDraft = {
  zoneId: string
  methodId: string
  minimumWeight: string
  maximumWeight: string
  fee: string
}

type ZoneRateRow = {
  id: number
  zoneName: string
  methodName: string
  fee: string
  minimumWeight: string
  maximumWeight: string | null
}

const blankMethod = (): MethodDraft => ({
  name: '',
  code: '',
  provider: '',
  baseFee: '0.00',
  freeDeliveryMinimum: '',
  estimatedDaysMin: '1',
  estimatedDaysMax: '5',
  isActive: true,
})

const blankZone = (): ZoneDraft => ({
  name: '',
  code: '',
  description: '',
  regions: '',
  postalCodes: '',
  isActive: true,
})

const blankRate = (): RateDraft => ({
  zoneId: '',
  methodId: '',
  minimumWeight: '0',
  maximumWeight: '',
  fee: '0.00',
})

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const parseList = (value: string) =>
  value
    .split(',')
    .map(item => item.trim())
    .filter(Boolean)

const DeliverySettingsTab = () => {
  const [methods, setMethods] = useState<DeliveryMethodRecord[]>([])
  const [zones, setZones] = useState<DeliveryZoneRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [dialog, setDialog] = useState<DialogType>(null)
  const [methodDraft, setMethodDraft] = useState<MethodDraft>(blankMethod)
  const [zoneDraft, setZoneDraft] = useState<ZoneDraft>(blankZone)
  const [rateDraft, setRateDraft] = useState<RateDraft>(blankRate)
  const [submitError, setSubmitError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [isSettingUp, setIsSettingUp] = useState(false)

  const zoneRates = useMemo<ZoneRateRow[]>(
    () => zones.flatMap(zone => (zone.rates ?? []).map(rate => ({
      id: rate.id,
      zoneName: zone.name,
      methodName: rate.method?.name ?? methods.find(method => method.id === rate.delivery_method_id)?.name ?? 'Method',
      fee: rate.fee,
      minimumWeight: rate.minimum_weight,
      maximumWeight: rate.maximum_weight
    }))),
    [methods, zones]
  )

  const methodColumns = useMemo<ColumnDef<DeliveryMethodRecord>[]>(
    () => [
      { accessorKey: 'name', header: 'Method', enableSorting: false, cell: ({ row }) => <div><p className='font-medium'>{row.original.name}</p><p className='text-xs text-muted-foreground'>{row.original.code}</p></div> },
      { accessorKey: 'base_fee', header: 'Base fee', enableSorting: false, cell: ({ row }) => `GHS ${row.original.base_fee}` },
      { id: 'estimated_time', header: 'Estimated time', enableSorting: false, cell: ({ row }) => `${row.original.estimated_days_min}-${row.original.estimated_days_max} days` },
      { accessorKey: 'is_active', header: 'Status', enableSorting: false, cell: ({ row }) => <Badge variant={row.original.is_active ? 'default' : 'outline'}>{row.original.is_active ? 'Active' : 'Inactive'}</Badge> }
    ],
    []
  )

  const zoneColumns = useMemo<ColumnDef<DeliveryZoneRecord>[]>(
    () => [
      { accessorKey: 'name', header: 'Zone', enableSorting: false, cell: ({ row }) => <div><p className='font-medium'>{row.original.name}</p><p className='text-xs text-muted-foreground'>{row.original.code ?? 'No code'}</p></div> },
      { id: 'coverage', header: 'Coverage', enableSorting: false, cell: ({ row }) => row.original.regions.length || row.original.postal_codes.length ? [...row.original.regions, ...row.original.postal_codes].join(', ') : 'All addresses' },
      { id: 'rates', header: 'Rates', enableSorting: false, cell: ({ row }) => row.original.rates?.length ?? 0 },
      { accessorKey: 'is_active', header: 'Status', enableSorting: false, cell: ({ row }) => <Badge variant={row.original.is_active ? 'default' : 'outline'}>{row.original.is_active ? 'Active' : 'Inactive'}</Badge> }
    ],
    []
  )

  const rateColumns = useMemo<ColumnDef<ZoneRateRow>[]>(
    () => [
      { accessorKey: 'zoneName', header: 'Zone', enableSorting: false },
      { accessorKey: 'methodName', header: 'Method', enableSorting: false },
      { accessorKey: 'fee', header: 'Fee', enableSorting: false, cell: ({ row }) => `GHS ${row.original.fee}` },
      { id: 'weight', header: 'Weight range', enableSorting: false, cell: ({ row }) => `${row.original.minimumWeight}-${row.original.maximumWeight ?? 'unlimited'} kg` }
    ],
    []
  )

  // eslint-disable-next-line react-hooks/incompatible-library
  const methodTable = useReactTable({ data: methods, columns: methodColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: row => String(row.id) })

  const zoneTable = useReactTable({ data: zones, columns: zoneColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: row => String(row.id) })

  const rateTable = useReactTable({ data: zoneRates, columns: rateColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: row => String(row.id) })

  const loadData = useCallback(async () => {
    try {
      const [methodResponse, zoneResponse] = await Promise.all([getDeliveryMethods(), getDeliveryZones()])

      setMethods(methodResponse)
      setZones(zoneResponse)
      setLoadError(null)
    } catch (error) {
      setLoadError(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }, [])

  useEffect(() => {
    // Load delivery configuration after mount; API responses update the settings tables.

    void loadData()
  }, [loadData])

  const openDialog = (type: Exclude<DialogType, null>) => {
    setSubmitError(null)

    if (type === 'method') setMethodDraft(blankMethod())
    if (type === 'zone') setZoneDraft(blankZone())
    if (type === 'rate') setRateDraft(blankRate())

    setDialog(type)
  }

  const saveMethod = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSubmitError(null)
    setIsSaving(true)

    const payload: DeliveryMethodPayload = {
      name: methodDraft.name.trim(),
      code: methodDraft.code.trim().toLowerCase(),
      provider: methodDraft.provider.trim() || undefined,
      base_fee: methodDraft.baseFee,
      free_delivery_minimum: methodDraft.freeDeliveryMinimum || null,
      estimated_days_min: Number(methodDraft.estimatedDaysMin),
      estimated_days_max: Number(methodDraft.estimatedDaysMax),
      is_active: methodDraft.isActive,
    }

    try {
      await createDeliveryMethod(payload)
      toast.success('Delivery method created.')
      setDialog(null)
      await loadData()
    } catch (error) {
      setSubmitError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const saveZone = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSubmitError(null)
    setIsSaving(true)

    const payload: DeliveryZonePayload = {
      name: zoneDraft.name.trim(),
      code: zoneDraft.code.trim().toLowerCase() || null,
      description: zoneDraft.description.trim() || null,
      regions: parseList(zoneDraft.regions),
      postal_codes: parseList(zoneDraft.postalCodes),
      is_active: zoneDraft.isActive,
    }

    try {
      await createDeliveryZone(payload)
      toast.success('Delivery zone created.')
      setDialog(null)
      await loadData()
    } catch (error) {
      setSubmitError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const saveRate = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSubmitError(null)
    setIsSaving(true)

    const payload: DeliveryZoneRatePayload = {
      delivery_method_id: Number(rateDraft.methodId),
      minimum_weight: rateDraft.minimumWeight,
      maximum_weight: rateDraft.maximumWeight || null,
      fee: rateDraft.fee,
    }

    try {
      await createDeliveryZoneRate(Number(rateDraft.zoneId), payload)
      toast.success('Delivery zone rate created.')
      setDialog(null)
      await loadData()
    } catch (error) {
      setSubmitError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const createStandardDelivery = async () => {
    setIsSettingUp(true)

    try {
      let method = methods.find(item => item.code === 'standard')

      if (!method) {
        method = await createDeliveryMethod({
          name: 'Standard delivery',
          code: 'standard',
          provider: undefined,
          base_fee: '0.00',
          free_delivery_minimum: null,
          estimated_days_min: 1,
          estimated_days_max: 5,
          is_active: true,
        })
      }

      let zone = zones.find(item => item.code === 'ghana')

      if (!zone) {
        zone = await createDeliveryZone({
          name: 'Ghana',
          code: 'ghana',
          description: 'Standard delivery across Ghana',
          regions: [],
          postal_codes: [],
          is_active: true,
        })
      }

      const hasRate = (zone.rates ?? []).some(rate => rate.delivery_method_id === method?.id)

      if (!hasRate) {
        await createDeliveryZoneRate(zone.id, {
          delivery_method_id: method.id,
          minimum_weight: '0',
          maximum_weight: null,
          fee: '0.00',
        })
      }

      toast.success('Standard delivery is ready.')
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setIsSettingUp(false)
    }
  }

  if (isLoading) {
    return (
      <div className='flex flex-col gap-4'>
        <Skeleton className='h-40 w-full' />
        <Skeleton className='h-64 w-full' />
      </div>
    )
  }

  if (loadError) {
    return (
      <Alert variant='destructive'>
        <AlertTitle>Delivery settings could not load</AlertTitle>
        <AlertDescription>{loadError}</AlertDescription>
      </Alert>
    )
  }

  return (
    <>
      <div className='flex flex-col gap-5'>
        <Card data-tour='settings-delivery'>
          <CardHeader>
            <CardTitle className='flex items-center gap-2'><Truck className='size-5' /> Storefront delivery</CardTitle>
            <CardDescription className='mt-1'>
              Configure delivery methods and address zones so checkout can show available shipping options.
            </CardDescription>
          </CardHeader>
          <CardContent className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <p className='font-medium'>Quick setup</p>
              <p className='mt-1 text-sm text-muted-foreground'>
                Create a free standard delivery method for all Ghana addresses.
              </p>
            </div>
            <Button onClick={() => void createStandardDelivery()} disabled={isSettingUp}>
              {isSettingUp ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Truck data-icon='inline-start' />}
              Create standard delivery
            </Button>
          </CardContent>
        </Card>

        <Card>
          <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <CardTitle>Delivery methods</CardTitle>
              <CardDescription className='mt-1'>Define the delivery services customers can choose.</CardDescription>
            </div>
            <Button onClick={() => openDialog('method')}><Plus data-icon='inline-start' /> Add method</Button>
          </CardHeader>
          <CardContent>
            <DataTableShell
              table={methodTable}
              rowCount={methods.length}
              emptyState='No delivery methods have been configured.'
            />
          </CardContent>
        </Card>

        <Card>
          <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <CardTitle>Delivery zones</CardTitle>
              <CardDescription className='mt-1'>Define which addresses can use the configured methods.</CardDescription>
            </div>
            <Button onClick={() => openDialog('zone')}><Plus data-icon='inline-start' /> Add zone</Button>
          </CardHeader>
          <CardContent>
            <DataTableShell
              table={zoneTable}
              rowCount={zones.length}
              emptyState='No delivery zones have been configured.'
            />
          </CardContent>
        </Card>

        <Card>
          <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <CardTitle>Zone rates</CardTitle>
              <CardDescription className='mt-1'>Link a delivery method to a zone and set its fee and weight range.</CardDescription>
            </div>
            <Button variant='outline' disabled={!methods.length || !zones.length} onClick={() => openDialog('rate')}>
              <Plus data-icon='inline-start' /> Add zone rate
            </Button>
          </CardHeader>
          <CardContent>
            <DataTableShell
              table={rateTable}
              rowCount={zoneRates.length}
              emptyState='No zone rates have been configured.'
            />
          </CardContent>
        </Card>
      </div>

      <Dialog open={dialog === 'method'} onOpenChange={open => !open && setDialog(null)}>
        <DialogContent>
          <form onSubmit={saveMethod}>
            <DialogHeader>
              <DialogTitle>Add delivery method</DialogTitle>
              <DialogDescription>Create a service customers can select at checkout.</DialogDescription>
            </DialogHeader>
            <FieldGroup className='my-5'>
              <Field><FieldLabel>Name</FieldLabel><Input required value={methodDraft.name} onChange={event => setMethodDraft({ ...methodDraft, name: event.target.value })} /></Field>
              <Field><FieldLabel>Code</FieldLabel><Input required value={methodDraft.code} onChange={event => setMethodDraft({ ...methodDraft, code: event.target.value })} placeholder='standard' /></Field>
              <Field><FieldLabel>Provider</FieldLabel><Input value={methodDraft.provider} onChange={event => setMethodDraft({ ...methodDraft, provider: event.target.value })} placeholder='Optional' /></Field>
              <Field><FieldLabel>Base fee</FieldLabel><Input required type='number' min='0' step='0.01' value={methodDraft.baseFee} onChange={event => setMethodDraft({ ...methodDraft, baseFee: event.target.value })} /></Field>
              <Field><FieldLabel>Free delivery minimum</FieldLabel><Input type='number' min='0' step='0.01' value={methodDraft.freeDeliveryMinimum} onChange={event => setMethodDraft({ ...methodDraft, freeDeliveryMinimum: event.target.value })} placeholder='Optional' /></Field>
              <div className='grid gap-3 sm:grid-cols-2'>
                <Field><FieldLabel>Min days</FieldLabel><Input required type='number' min='0' value={methodDraft.estimatedDaysMin} onChange={event => setMethodDraft({ ...methodDraft, estimatedDaysMin: event.target.value })} /></Field>
                <Field><FieldLabel>Max days</FieldLabel><Input required type='number' min='0' value={methodDraft.estimatedDaysMax} onChange={event => setMethodDraft({ ...methodDraft, estimatedDaysMax: event.target.value })} /></Field>
              </div>
              <div className='flex items-center justify-between rounded-lg border p-3'>
                <FieldLabel>Active</FieldLabel>
                <Switch checked={methodDraft.isActive} onCheckedChange={checked => setMethodDraft({ ...methodDraft, isActive: checked })} />
              </div>
            </FieldGroup>
            {submitError && <Alert variant='destructive'><AlertDescription>{submitError}</AlertDescription></Alert>}
            <DialogFooter><Button type='button' variant='outline' onClick={() => setDialog(null)}>Cancel</Button><Button type='submit' disabled={isSaving}>{isSaving ? <LoaderCircle className='animate-spin' /> : 'Create method'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={dialog === 'zone'} onOpenChange={open => !open && setDialog(null)}>
        <DialogContent>
          <form onSubmit={saveZone}>
            <DialogHeader>
              <DialogTitle>Add delivery zone</DialogTitle>
              <DialogDescription>Define where this zone applies. Leave regions and postcodes blank to match all addresses.</DialogDescription>
            </DialogHeader>
            <FieldGroup className='my-5'>
              <Field><FieldLabel>Name</FieldLabel><Input required value={zoneDraft.name} onChange={event => setZoneDraft({ ...zoneDraft, name: event.target.value })} /></Field>
              <Field><FieldLabel>Code</FieldLabel><Input value={zoneDraft.code} onChange={event => setZoneDraft({ ...zoneDraft, code: event.target.value })} placeholder='ghana' /></Field>
              <Field><FieldLabel>Description</FieldLabel><Input value={zoneDraft.description} onChange={event => setZoneDraft({ ...zoneDraft, description: event.target.value })} /></Field>
              <Field><FieldLabel>Regions</FieldLabel><Input value={zoneDraft.regions} onChange={event => setZoneDraft({ ...zoneDraft, regions: event.target.value })} placeholder='Greater Accra, Ashanti' /><FieldDescription>Comma-separated region names.</FieldDescription></Field>
              <Field><FieldLabel>Postal codes</FieldLabel><Input value={zoneDraft.postalCodes} onChange={event => setZoneDraft({ ...zoneDraft, postalCodes: event.target.value })} placeholder='GA-123, AS-456' /><FieldDescription>Comma-separated postal codes.</FieldDescription></Field>
              <div className='flex items-center justify-between rounded-lg border p-3'>
                <FieldLabel>Active</FieldLabel>
                <Switch checked={zoneDraft.isActive} onCheckedChange={checked => setZoneDraft({ ...zoneDraft, isActive: checked })} />
              </div>
            </FieldGroup>
            {submitError && <Alert variant='destructive'><AlertDescription>{submitError}</AlertDescription></Alert>}
            <DialogFooter><Button type='button' variant='outline' onClick={() => setDialog(null)}>Cancel</Button><Button type='submit' disabled={isSaving}>{isSaving ? <LoaderCircle className='animate-spin' /> : 'Create zone'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={dialog === 'rate'} onOpenChange={open => !open && setDialog(null)}>
        <DialogContent>
          <form onSubmit={saveRate}>
            <DialogHeader>
              <DialogTitle>Add zone rate</DialogTitle>
              <DialogDescription>Link a method to a zone and set the rate for that coverage area.</DialogDescription>
            </DialogHeader>
            <FieldGroup className='my-5'>
              <Field>
                <FieldLabel>Zone</FieldLabel>
                <Select value={rateDraft.zoneId} onValueChange={value => setRateDraft({ ...rateDraft, zoneId: value ?? '' })}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>{zones.map(zone => <SelectItem key={zone.id} value={String(zone.id)}>{zone.name}</SelectItem>)}</SelectContent>
                </Select>
              </Field>
              <Field>
                <FieldLabel>Method</FieldLabel>
                <Select value={rateDraft.methodId} onValueChange={value => setRateDraft({ ...rateDraft, methodId: value ?? '' })}>
                  <SelectTrigger><SelectValue /></SelectTrigger>
                  <SelectContent>{methods.map(method => <SelectItem key={method.id} value={String(method.id)}>{method.name}</SelectItem>)}</SelectContent>
                </Select>
              </Field>
              <Field><FieldLabel>Fee</FieldLabel><Input required type='number' min='0' step='0.01' value={rateDraft.fee} onChange={event => setRateDraft({ ...rateDraft, fee: event.target.value })} /></Field>
              <div className='grid gap-3 sm:grid-cols-2'>
                <Field><FieldLabel>Minimum weight (kg)</FieldLabel><Input required type='number' min='0' step='0.001' value={rateDraft.minimumWeight} onChange={event => setRateDraft({ ...rateDraft, minimumWeight: event.target.value })} /></Field>
                <Field><FieldLabel>Maximum weight (kg)</FieldLabel><Input type='number' min='0' step='0.001' value={rateDraft.maximumWeight} onChange={event => setRateDraft({ ...rateDraft, maximumWeight: event.target.value })} placeholder='Unlimited' /></Field>
              </div>
            </FieldGroup>
            {submitError && <Alert variant='destructive'><AlertDescription>{submitError}</AlertDescription></Alert>}
            <DialogFooter><Button type='button' variant='outline' onClick={() => setDialog(null)}>Cancel</Button><Button type='submit' disabled={isSaving || !rateDraft.zoneId || !rateDraft.methodId}>{isSaving ? <LoaderCircle className='animate-spin' /> : 'Create zone rate'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  )
}

export default DeliverySettingsTab
