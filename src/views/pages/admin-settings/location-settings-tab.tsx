'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'

import { Building2, LoaderCircle, Pencil, Plus, Store } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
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
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import {
  Table,
  TableBody,
  TableCell,
  TableHead,
  TableHeader,
  TableRow,
} from '@/components/ui/table'
import {
  createAdminLocation,
  getAdminCurrencies,
  getAdminLocations,
  updateAdminLocation,
  type CurrencyRecord,
  type LocationPayload,
  type StoreLocationRecord,
} from '@/lib/admin-settings-api'

type LocationDraft = LocationPayload

const blankLocation = (): LocationDraft => ({
  code: '',
  name: '',
  location_type: 'store',
  phone: '',
  email: '',
  address: '',
  city: '',
  region: '',
  country: 'GH',
  timezone: 'Africa/Accra',
  currency: 'GHS',
  is_primary: false,
  is_active: true,
})

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const LocationSettingsTab = () => {
  const [locations, setLocations] = useState<StoreLocationRecord[]>([])
  const [currencies, setCurrencies] = useState<CurrencyRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isDialogOpen, setIsDialogOpen] = useState(false)
  const [editingLocation, setEditingLocation] = useState<StoreLocationRecord | null>(null)
  const [draft, setDraft] = useState<LocationDraft>(blankLocation)
  const [submitError, setSubmitError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [updatingId, setUpdatingId] = useState<number | null>(null)

  const loadData = useCallback(async () => {
    try {
      const [locationResponse, currencyResponse] = await Promise.all([getAdminLocations(), getAdminCurrencies()])

      setLocations(locationResponse)
      setCurrencies(currencyResponse)
      setLoadError(null)
    } catch (error) {
      setLoadError(getErrorMessage(error))
    } finally {
      setIsLoading(false)
    }
  }, [])

  const refreshData = useCallback(async () => {
    setIsLoading(true)
    setLoadError(null)
    await loadData()
  }, [loadData])

  useEffect(() => {
    // Load asynchronously on mount; state updates follow the API responses.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void loadData()
  }, [loadData])

  const openNewLocation = () => {
    setEditingLocation(null)
    setDraft(blankLocation())
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const openEditLocation = (location: StoreLocationRecord) => {
    setEditingLocation(location)
    setDraft({
      code: location.code,
      name: location.name,
      location_type: location.location_type,
      phone: location.phone ?? '',
      email: location.email ?? '',
      address: location.address ?? '',
      city: location.city ?? '',
      region: location.region ?? '',
      country: location.country,
      timezone: location.timezone,
      currency: location.currency,
      is_primary: location.is_primary,
      is_active: location.is_active,
    })
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const saveLocation = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSubmitError(null)
    setIsSaving(true)

    const payload: LocationPayload = {
      ...draft,
      code: draft.code.trim().toUpperCase(),
      name: draft.name.trim(),
      phone: (draft.phone ?? '').trim() || null,
      email: (draft.email ?? '').trim() || null,
      address: (draft.address ?? '').trim() || null,
      city: (draft.city ?? '').trim() || null,
      region: (draft.region ?? '').trim() || null,
      country: draft.country.trim().toUpperCase(),
      timezone: draft.timezone.trim(),
      currency: draft.currency.trim().toUpperCase(),
    }

    try {
      if (editingLocation) {
        await updateAdminLocation(editingLocation.id, payload)
      } else {
        await createAdminLocation(payload)
      }

      toast.success(editingLocation ? 'Location updated.' : 'Location created.')
      setIsDialogOpen(false)
      await loadData()
    } catch (error) {
      setSubmitError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const toggleLocationActive = async (location: StoreLocationRecord, isActive: boolean) => {
    setUpdatingId(location.id)

    try {
      await updateAdminLocation(location.id, { is_active: isActive })
      toast.success(`${location.name} ${isActive ? 'activated' : 'deactivated'}.`)
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setUpdatingId(null)
    }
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
        <AlertTitle>Locations could not load</AlertTitle>
        <AlertDescription className='flex flex-col gap-3'>
          <span>{loadError}</span>
          <Button className='w-fit' onClick={() => void refreshData()}>
            Retry
          </Button>
        </AlertDescription>
      </Alert>
    )
  }

  return (
    <>
      <Card data-tour='settings-locations'>
        <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
          <div>
            <CardTitle>Stores & warehouses</CardTitle>
            <CardDescription className='mt-1'>
              Set the active trading location, stock destination, local time zone, and receipt contact details.
            </CardDescription>
          </div>
          <Button onClick={openNewLocation}>
            <Plus data-icon='inline-start' />
            Add location
          </Button>
        </CardHeader>
        <CardContent>
          <Alert className='mb-4'>
            <Store />
            <AlertTitle>One active primary location is required</AlertTitle>
            <AlertDescription>
              The primary store supplies the default POS and inventory location. Promote another active location before
              deactivating the current primary.
            </AlertDescription>
          </Alert>
          <Table>
            <TableHeader>
              <TableRow>
                <TableHead>Location</TableHead>
                <TableHead>Contact & address</TableHead>
                <TableHead>Register defaults</TableHead>
                <TableHead>Status</TableHead>
                <TableHead className='text-right'>Actions</TableHead>
              </TableRow>
            </TableHeader>
            <TableBody>
              {locations.map(location => (
                <TableRow key={location.id}>
                  <TableCell>
                    <div className='flex items-center gap-2 font-medium'>
                      {location.location_type === 'warehouse' ? (
                        <Building2 className='text-muted-foreground size-4' />
                      ) : (
                        <Store className='text-muted-foreground size-4' />
                      )}
                      {location.name}
                    </div>
                    <div className='text-muted-foreground text-xs'>
                      {location.code} - {location.location_type}
                    </div>
                  </TableCell>
                  <TableCell>
                    <div>{location.phone || location.email || 'No contact details'}</div>
                    <div className='text-muted-foreground max-w-64 truncate text-xs'>
                      {[location.address, location.city, location.region].filter(Boolean).join(', ') || 'No address'}
                    </div>
                  </TableCell>
                  <TableCell>
                    <div>{location.currency} - {location.timezone}</div>
                    {location.is_primary && <Badge className='mt-1' variant='secondary'>Primary</Badge>}
                  </TableCell>
                  <TableCell>
                    <div className='flex items-center gap-2'>
                      <Switch
                        aria-label={`${location.is_active ? 'Deactivate' : 'Activate'} ${location.name}`}
                        checked={location.is_active}
                        disabled={updatingId === location.id}
                        onCheckedChange={checked => void toggleLocationActive(location, Boolean(checked))}
                      />
                      <Badge variant={location.is_active ? 'default' : 'outline'}>
                        {location.is_active ? 'Active' : 'Inactive'}
                      </Badge>
                    </div>
                  </TableCell>
                  <TableCell className='text-right'>
                    <Button variant='outline' size='sm' onClick={() => openEditLocation(location)}>
                      <Pencil data-icon='inline-start' />
                      Edit
                    </Button>
                  </TableCell>
                </TableRow>
              ))}
              {!locations.length && (
                <TableRow>
                  <TableCell colSpan={5} className='py-10 text-center'>
                    <div className='flex flex-col items-center gap-2'>
                      <Store className='text-muted-foreground size-5' />
                      <span className='font-medium'>No store locations configured</span>
                      <Button variant='link' onClick={openNewLocation}>
                        Add the primary store
                      </Button>
                    </div>
                  </TableCell>
                </TableRow>
              )}
            </TableBody>
          </Table>
        </CardContent>
      </Card>

      <Dialog
        open={isDialogOpen}
        onOpenChange={open => {
          if (!isSaving) setIsDialogOpen(open)
        }}
      >
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>{editingLocation ? 'Edit location' : 'Add store or warehouse'}</DialogTitle>
            <DialogDescription>Location settings are used by POS, inventory, staff profiles, and receipts.</DialogDescription>
          </DialogHeader>
          <form onSubmit={saveLocation}>
            <FieldGroup className='gap-4'>
              {submitError && (
                <Alert variant='destructive'>
                  <AlertTitle>Location was not saved</AlertTitle>
                  <AlertDescription>{submitError}</AlertDescription>
                </Alert>
              )}
              <div className='grid gap-4 sm:grid-cols-2'>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-code'>Location code</FieldLabel>
                  <Input
                    id='location-code'
                    value={draft.code}
                    onChange={event => setDraft({ ...draft, code: event.target.value })}
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-name'>Location name</FieldLabel>
                  <Input
                    id='location-name'
                    value={draft.name}
                    onChange={event => setDraft({ ...draft, name: event.target.value })}
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-type'>Location type</FieldLabel>
                  <Select
                    value={draft.location_type}
                    items={[
                      { value: 'store', label: 'Store' },
                      { value: 'warehouse', label: 'Warehouse' },
                    ]}
                    onValueChange={value =>
                      value && setDraft({ ...draft, location_type: value as LocationDraft['location_type'] })
                    }
                  >
                    <SelectTrigger id='location-type' className='w-full'>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectGroup>
                        <SelectItem value='store'>Store</SelectItem>
                        <SelectItem value='warehouse'>Warehouse</SelectItem>
                      </SelectGroup>
                    </SelectContent>
                  </Select>
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-phone'>Phone</FieldLabel>
                  <Input
                    id='location-phone'
                    value={draft.phone ?? ''}
                    onChange={event => setDraft({ ...draft, phone: event.target.value })}
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-email'>Email</FieldLabel>
                  <Input
                    id='location-email'
                    type='email'
                    value={draft.email ?? ''}
                    onChange={event => setDraft({ ...draft, email: event.target.value })}
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-currency'>Default currency</FieldLabel>
                  <Select
                    value={draft.currency}
                    items={[
                      ...(draft.currency &&
                      !currencies.some(currency => currency.code === draft.currency && currency.is_active)
                        ? [{ value: draft.currency, label: `${draft.currency} (inactive or not configured)` }]
                        : []),
                      ...currencies
                        .filter(currency => currency.is_active)
                        .map(currency => ({ value: currency.code, label: `${currency.code} - ${currency.name}` })),
                    ]}
                    onValueChange={value => value && setDraft({ ...draft, currency: value })}
                  >
                    <SelectTrigger id='location-currency' className='w-full'>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectGroup>
                        {draft.currency &&
                          !currencies.some(currency => currency.code === draft.currency && currency.is_active) && (
                            <SelectItem value={draft.currency}>{draft.currency} (inactive or not configured)</SelectItem>
                        )}
                        {currencies
                          .filter(currency => currency.is_active)
                          .map(currency => (
                            <SelectItem key={currency.id} value={currency.code}>
                              {currency.code} - {currency.name}
                            </SelectItem>
                          ))}
                      </SelectGroup>
                    </SelectContent>
                  </Select>
                  <FieldDescription>Choose an active currency configured in Tax & currency.</FieldDescription>
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-country'>Country code</FieldLabel>
                  <Input
                    id='location-country'
                    value={draft.country}
                    maxLength={2}
                    onChange={event => setDraft({ ...draft, country: event.target.value.toUpperCase() })}
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-timezone'>Time zone</FieldLabel>
                  <Input
                    id='location-timezone'
                    value={draft.timezone}
                    onChange={event => setDraft({ ...draft, timezone: event.target.value })}
                    required
                  />
                  <FieldDescription>For Ghana, use Africa/Accra.</FieldDescription>
                </Field>
                <Field className='gap-2 sm:col-span-2'>
                  <FieldLabel htmlFor='location-address'>Street address</FieldLabel>
                  <Input
                    id='location-address'
                    value={draft.address ?? ''}
                    onChange={event => setDraft({ ...draft, address: event.target.value })}
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-city'>City</FieldLabel>
                  <Input id='location-city' value={draft.city ?? ''} onChange={event => setDraft({ ...draft, city: event.target.value })} />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='location-region'>Region</FieldLabel>
                  <Input
                    id='location-region'
                    value={draft.region ?? ''}
                    onChange={event => setDraft({ ...draft, region: event.target.value })}
                  />
                </Field>
              </div>
              <div className='flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between'>
                <div>
                  <div className='font-medium'>Primary POS location</div>
                  <p className='text-muted-foreground text-sm'>Default location for POS and inventory actions.</p>
                </div>
                <Switch
                  aria-label='Set as primary location'
                  checked={draft.is_primary}
                  onCheckedChange={checked => setDraft({ ...draft, is_primary: Boolean(checked) })}
                />
              </div>
              <div className='flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between'>
                <div>
                  <div className='font-medium'>Location active</div>
                  <p className='text-muted-foreground text-sm'>Inactive locations cannot be selected for new operations.</p>
                </div>
                <Switch
                  aria-label='Location active'
                  checked={draft.is_active}
                  onCheckedChange={checked => setDraft({ ...draft, is_active: Boolean(checked) })}
                />
              </div>
            </FieldGroup>
            <DialogFooter className='mt-6'>
              <Button type='button' variant='outline' onClick={() => setIsDialogOpen(false)} disabled={isSaving}>
                Cancel
              </Button>
              <Button type='submit' disabled={isSaving}>
                {isSaving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                {isSaving ? 'Saving...' : editingLocation ? 'Save location' : 'Create location'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  )
}

export default LocationSettingsTab
