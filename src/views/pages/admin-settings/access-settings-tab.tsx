'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import { LoaderCircle, Pencil, Plus, ShieldCheck } from 'lucide-react'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel, FieldSet, FieldLegend } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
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
import { Textarea } from '@/components/ui/textarea'
import {
  createAdminRole,
  getAdminModules,
  getAdminRoles,
  syncAdminRolePermissions,
  updateAdminModule,
  updateAdminRole,
  type ApplicationModuleRecord,
  type RoleRecord,
} from '@/lib/admin-settings-api'

type RoleDraft = {
  name: string
  slug: string
  description: string
  permissionIds: number[]
}

const slugify = (value: string) =>
  value
    .trim()
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, '-')
    .replace(/^-|-$/g, '')

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const AccessSettingsTab = () => {
  const [roles, setRoles] = useState<RoleRecord[]>([])
  const [modules, setModules] = useState<ApplicationModuleRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isDialogOpen, setIsDialogOpen] = useState(false)
  const [editingRole, setEditingRole] = useState<RoleRecord | null>(null)
  const [slugTouched, setSlugTouched] = useState(false)
  const [draft, setDraft] = useState<RoleDraft>({ name: '', slug: '', description: '', permissionIds: [] })
  const [submitError, setSubmitError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [updatingModuleId, setUpdatingModuleId] = useState<number | null>(null)

  const loadData = useCallback(async () => {
    try {
      const [roleResponse, moduleResponse] = await Promise.all([getAdminRoles(), getAdminModules()])

      setRoles(roleResponse)
      setModules(moduleResponse)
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

  const permissionCountByRole = useMemo(
    () => new Map(roles.map(role => [role.id, role.permissions.length])),
    [roles]
  )

  const openNewRole = () => {
    setEditingRole(null)
    setSlugTouched(false)
    setDraft({ name: '', slug: '', description: '', permissionIds: [] })
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const openEditRole = (role: RoleRecord) => {
    setEditingRole(role)
    setSlugTouched(true)
    setDraft({
      name: role.name,
      slug: role.slug,
      description: role.description ?? '',
      permissionIds: role.permissions.map(permission => permission.id),
    })
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const setPermissionSelected = (permissionId: number, checked: boolean) => {
    setDraft(previous => ({
      ...previous,
      permissionIds: checked
        ? [...new Set([...previous.permissionIds, permissionId])]
        : previous.permissionIds.filter(id => id !== permissionId),
    }))
  }

  const toggleModulePermissions = (module: ApplicationModuleRecord, checked: boolean) => {
    const modulePermissionIds = module.permissions.map(permission => permission.id)

    setDraft(previous => ({
      ...previous,
      permissionIds: checked
        ? [...new Set([...previous.permissionIds, ...modulePermissionIds])]
        : previous.permissionIds.filter(id => !modulePermissionIds.includes(id)),
    }))
  }

  const saveRole = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSubmitError(null)
    setIsSaving(true)

    try {
      const metadata = {
        name: draft.name.trim(),
        slug: draft.slug.trim(),
        description: draft.description.trim() || null,
      }

      const savedRole = editingRole
        ? await updateAdminRole(editingRole.id, metadata)
        : await createAdminRole(metadata)

      await syncAdminRolePermissions(savedRole.id, draft.permissionIds)
      toast.success(editingRole ? 'Role updated.' : 'Role created.')
      setIsDialogOpen(false)
      await loadData()
    } catch (error) {
      setSubmitError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const toggleModule = async (module: ApplicationModuleRecord, isEnabled: boolean) => {
    setUpdatingModuleId(module.id)

    try {
      await updateAdminModule(module.id, { is_enabled: isEnabled })
      toast.success(`${module.name} ${isEnabled ? 'enabled' : 'disabled'}.`)
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setUpdatingModuleId(null)
    }
  }

  if (isLoading) {
    return (
      <div className='flex flex-col gap-4'>
        <Skeleton className='h-72 w-full' />
        <Skeleton className='h-56 w-full' />
      </div>
    )
  }

  if (loadError) {
    return (
      <Alert variant='destructive'>
        <AlertTitle>Access settings could not load</AlertTitle>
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
      <div className='flex flex-col gap-5'>
        <Card data-tour='settings-roles'>
          <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <CardTitle>Roles & permissions</CardTitle>
              <CardDescription className='mt-1'>
                Build job-specific access bundles and assign them to staff accounts.
              </CardDescription>
            </div>
            <Button onClick={openNewRole}>
              <Plus data-icon='inline-start' />
              Create role
            </Button>
          </CardHeader>
          <CardContent>
            <Alert className='mb-4'>
              <ShieldCheck />
              <AlertTitle>Access changes take effect immediately</AlertTitle>
              <AlertDescription>
                A staff account can have its primary role plus additional grants. The built-in Administrator role has
                broad access; grant it only to trusted administrators.
              </AlertDescription>
            </Alert>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Role</TableHead>
                  <TableHead>Type</TableHead>
                  <TableHead>Permissions</TableHead>
                  <TableHead>Description</TableHead>
                  <TableHead className='text-right'>Action</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {roles.map(role => (
                  <TableRow key={role.id}>
                    <TableCell>
                      <div className='font-medium'>{role.name}</div>
                      <div className='text-muted-foreground text-xs'>{role.slug}</div>
                    </TableCell>
                    <TableCell>
                      <Badge variant={role.is_system ? 'secondary' : 'outline'}>
                        {role.is_system ? 'Built in' : 'Custom'}
                      </Badge>
                    </TableCell>
                    <TableCell>{permissionCountByRole.get(role.id) ?? 0}</TableCell>
                    <TableCell className='max-w-72 truncate text-muted-foreground'>
                      {role.description || 'No description'}
                    </TableCell>
                    <TableCell className='text-right'>
                      <Button variant='outline' size='sm' onClick={() => openEditRole(role)}>
                        <Pencil data-icon='inline-start' />
                        Configure
                      </Button>
                    </TableCell>
                  </TableRow>
                ))}
                {!roles.length && (
                  <TableRow>
                    <TableCell colSpan={5} className='py-8 text-center text-muted-foreground'>
                      No roles are available. Run the backend RBAC seeder to create the built-in roles.
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
          </CardContent>
        </Card>

        <Card>
          <CardHeader>
            <CardTitle>Application modules</CardTitle>
            <CardDescription>
              Disable a module to block its permissions system-wide, including for administrators. Administration
              cannot be disabled.
            </CardDescription>
          </CardHeader>
          <CardContent className='grid gap-3 sm:grid-cols-2'>
            {modules.map(module => (
              <div key={module.id} className='flex items-center justify-between gap-4 rounded-lg border p-4'>
                <div>
                  <div className='font-medium'>{module.name}</div>
                  <p className='text-muted-foreground text-xs'>
                    {module.description || module.key} - {module.permissions.length} permissions
                  </p>
                </div>
                <Switch
                  aria-label={`${module.is_enabled ? 'Disable' : 'Enable'} ${module.name} module`}
                  checked={module.is_enabled}
                  disabled={module.key === 'administration' || updatingModuleId === module.id}
                  onCheckedChange={checked => void toggleModule(module, Boolean(checked))}
                />
              </div>
            ))}
          </CardContent>
        </Card>
      </div>

      <Dialog
        open={isDialogOpen}
        onOpenChange={open => {
          if (!isSaving) setIsDialogOpen(open)
        }}
      >
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-4xl'>
          <DialogHeader>
            <DialogTitle>{editingRole ? `Configure ${editingRole.name}` : 'Create access role'}</DialogTitle>
            <DialogDescription>
              Choose the exact actions this role may perform. Staff members receive these permissions when assigned.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={saveRole}>
            <FieldGroup className='gap-5'>
              {submitError && (
                <Alert variant='destructive'>
                  <AlertTitle>Role was not fully saved</AlertTitle>
                  <AlertDescription>{submitError}</AlertDescription>
                </Alert>
              )}
              <div className='grid gap-4 sm:grid-cols-2'>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='role-name'>Role name</FieldLabel>
                  <Input
                    id='role-name'
                    value={draft.name}
                    onChange={event => {
                      const name = event.target.value

                      setDraft(previous => ({
                        ...previous,
                        name,
                        slug: slugTouched ? previous.slug : slugify(name),
                      }))
                    }}
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='role-slug'>Role key</FieldLabel>
                  <Input
                    id='role-slug'
                    value={draft.slug}
                    disabled={Boolean(editingRole?.is_system)}
                    onChange={event => {
                      setSlugTouched(true)
                      setDraft({ ...draft, slug: slugify(event.target.value) })
                    }}
                    required
                  />
                  <FieldDescription>Lowercase letters, numbers, and hyphens.</FieldDescription>
                </Field>
                <Field className='gap-2 sm:col-span-2'>
                  <FieldLabel htmlFor='role-description'>Description</FieldLabel>
                  <Textarea
                    id='role-description'
                    value={draft.description}
                    onChange={event => setDraft({ ...draft, description: event.target.value })}
                    rows={2}
                  />
                </Field>
              </div>

              <FieldSet className='gap-3'>
                <FieldLegend>Permission matrix</FieldLegend>
                <FieldDescription>Tick only the actions this role needs in each application area.</FieldDescription>
                <div className='grid gap-3 lg:grid-cols-2'>
                  {modules.map(module => {
                    const selectedCount = module.permissions.filter(permission =>
                      draft.permissionIds.includes(permission.id)
                    ).length

                    const allSelected = module.permissions.length > 0 && selectedCount === module.permissions.length

                    return (
                      <div key={module.id} className='rounded-lg border p-4'>
                        <Field orientation='horizontal' className='mb-3 items-center gap-3'>
                          <Checkbox
                            id={`role-module-${module.id}`}
                            checked={allSelected}
                            onCheckedChange={checked => toggleModulePermissions(module, Boolean(checked))}
                          />
                          <FieldLabel htmlFor={`role-module-${module.id}`} className='font-medium'>
                            <span>{module.name}</span>
                            <span className='text-muted-foreground text-xs'>
                              {selectedCount} of {module.permissions.length} selected
                            </span>
                          </FieldLabel>
                        </Field>
                        <div className='grid gap-2 border-t pt-3 sm:grid-cols-2'>
                          {module.permissions.map(permission => (
                            <Field key={permission.id} orientation='horizontal' className='items-center gap-2'>
                              <Checkbox
                                id={`role-permission-${permission.id}`}
                                checked={draft.permissionIds.includes(permission.id)}
                                onCheckedChange={checked => setPermissionSelected(permission.id, Boolean(checked))}
                              />
                              <FieldLabel
                                htmlFor={`role-permission-${permission.id}`}
                                className='text-muted-foreground font-normal'
                              >
                                {permission.name}
                              </FieldLabel>
                            </Field>
                          ))}
                        </div>
                      </div>
                    )
                  })}
                </div>
              </FieldSet>
            </FieldGroup>
            <DialogFooter className='mt-6'>
              <Button type='button' variant='outline' onClick={() => setIsDialogOpen(false)} disabled={isSaving}>
                Cancel
              </Button>
              <Button type='submit' disabled={isSaving}>
                {isSaving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                {isSaving ? 'Saving role...' : editingRole ? 'Save role and permissions' : 'Create role'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  )
}

export default AccessSettingsTab
