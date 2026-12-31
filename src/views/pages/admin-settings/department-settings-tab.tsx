'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import type { ColumnDef } from '@tanstack/react-table'
import { getCoreRowModel, getPaginationRowModel, useReactTable } from '@tanstack/react-table'
import { Building, LoaderCircle, Plus } from 'lucide-react'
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
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Switch } from '@/components/ui/switch'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import {
  createAdminDepartment,
  getAdminDepartments,
  updateAdminDepartment,
  type DepartmentPayload,
  type DepartmentRecord,
} from '@/lib/admin-settings-api'

type DepartmentDraft = DepartmentPayload & { parent_id: number | null }

const blankDepartment = (): DepartmentDraft => ({
  name: '',
  code: '',
  parent_id: null,
  is_active: true,
})

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const DepartmentSettingsTab = () => {
  const [departments, setDepartments] = useState<DepartmentRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [isDialogOpen, setIsDialogOpen] = useState(false)
  const [editingDepartment, setEditingDepartment] = useState<DepartmentRecord | null>(null)
  const [draft, setDraft] = useState<DepartmentDraft>(blankDepartment)
  const [submitError, setSubmitError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const [updatingId, setUpdatingId] = useState<number | null>(null)

  const loadData = useCallback(async () => {
    try {
      setDepartments(await getAdminDepartments())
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

    void loadData()
  }, [loadData])

  const openNewDepartment = () => {
    setEditingDepartment(null)
    setDraft(blankDepartment())
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const openEditDepartment = (department: DepartmentRecord) => {
    setEditingDepartment(department)
    setDraft({
      name: department.name,
      code: department.code ?? '',
      parent_id: department.parent_id,
      is_active: department.is_active,
    })
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const saveDepartment = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSubmitError(null)
    setIsSaving(true)

    const payload = {
      ...draft,
      name: draft.name.trim(),
      code: (draft.code ?? '').trim() || null,
    }

    try {
      if (editingDepartment) {
        await updateAdminDepartment(editingDepartment.id, payload)
      } else {
        await createAdminDepartment(payload)
      }

      toast.success(editingDepartment ? 'Department updated.' : 'Department created.')
      setIsDialogOpen(false)
      await loadData()
    } catch (error) {
      setSubmitError(getErrorMessage(error))
    } finally {
      setIsSaving(false)
    }
  }

  const toggleDepartmentActive = useCallback(async (department: DepartmentRecord, isActive: boolean) => {
    setUpdatingId(department.id)

    try {
      await updateAdminDepartment(department.id, { is_active: isActive })
      toast.success(`${department.name} ${isActive ? 'activated' : 'deactivated'}.`)
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    } finally {
      setUpdatingId(null)
    }
  }, [loadData])

  const departmentColumns = useMemo<ColumnDef<DepartmentRecord>[]>(
    () => [
      {
        accessorKey: 'name',
        header: 'Department',
        enableSorting: false,
        cell: ({ row }) => (
          <>
            <div className='flex items-center gap-2 font-medium'>
              <Building className='text-muted-foreground size-4' />
              {row.original.name}
            </div>
            <div className='text-muted-foreground text-xs'>{row.original.code || 'No department code'}</div>
          </>
        )
      },
      { accessorKey: 'parent.name', id: 'parent', header: 'Parent', enableSorting: false, cell: ({ row }) => row.original.parent?.name || 'Top level' },
      { accessorKey: 'employees_count', header: 'Employees', enableSorting: false },
      {
        accessorKey: 'is_active',
        header: 'Status',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex items-center gap-2'>
            <Switch
              aria-label={`${row.original.is_active ? 'Deactivate' : 'Activate'} ${row.original.name}`}
              checked={row.original.is_active}
              disabled={updatingId === row.original.id}
              onCheckedChange={checked => void toggleDepartmentActive(row.original, Boolean(checked))}
            />
            <Badge variant={row.original.is_active ? 'default' : 'outline'}>{row.original.is_active ? 'Active' : 'Inactive'}</Badge>
          </div>
        )
      }
    ],
    [toggleDepartmentActive, updatingId]
  )

  // eslint-disable-next-line react-hooks/incompatible-library
  const departmentTable = useReactTable({
    data: departments,
    columns: departmentColumns,
    getCoreRowModel: getCoreRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    getRowId: department => String(department.id)
  })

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
        <AlertTitle>Departments could not load</AlertTitle>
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
      <Card data-tour='settings-departments'>
        <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
          <div>
            <CardTitle>Departments</CardTitle>
            <CardDescription className='mt-1'>
              Organize employee profiles into teams and optionally create a parent/child structure.
            </CardDescription>
          </div>
          <Button onClick={openNewDepartment}>
            <Plus data-icon='inline-start' />
            Add department
          </Button>
        </CardHeader>
        <CardContent>
          <DataTableShell
            table={departmentTable}
            rowCount={departments.length}
            emptyState={(
              <div className='flex flex-col items-center gap-2'>
                <Building className='text-muted-foreground size-5' />
                <span className='font-medium'>No departments configured</span>
                <Button variant='link' onClick={openNewDepartment}>Create a department</Button>
              </div>
            )}
            renderRowActions={row => <DropdownMenuItem onClick={() => openEditDepartment(row.original)}>Edit department</DropdownMenuItem>}
          />
          </CardContent>
      </Card>

      <Dialog
        open={isDialogOpen}
        onOpenChange={open => {
          if (!isSaving) setIsDialogOpen(open)
        }}
      >
        <DialogContent className='sm:max-w-xl'>
          <DialogHeader>
            <DialogTitle>{editingDepartment ? 'Edit department' : 'Create department'}</DialogTitle>
            <DialogDescription>Only active departments can be assigned to new employee profiles.</DialogDescription>
          </DialogHeader>
          <form onSubmit={saveDepartment}>
            <FieldGroup className='gap-4'>
              {submitError && (
                <Alert variant='destructive'>
                  <AlertTitle>Department was not saved</AlertTitle>
                  <AlertDescription>{submitError}</AlertDescription>
                </Alert>
              )}
              <Field className='gap-2'>
                <FieldLabel htmlFor='department-name'>Department name</FieldLabel>
                <Input
                  id='department-name'
                  value={draft.name}
                  onChange={event => setDraft({ ...draft, name: event.target.value })}
                  required
                />
              </Field>
              <Field className='gap-2'>
                <FieldLabel htmlFor='department-code'>Department code</FieldLabel>
                <Input
                  id='department-code'
                  value={draft.code ?? ''}
                  onChange={event => setDraft({ ...draft, code: event.target.value.toLowerCase() })}
                />
                <FieldDescription>Optional. Use letters, numbers, hyphens, or underscores.</FieldDescription>
              </Field>
              <Field className='gap-2'>
                <FieldLabel htmlFor='department-parent'>Parent department</FieldLabel>
                <Select
                  value={draft.parent_id ? String(draft.parent_id) : 'none'}
                  items={[
                    { value: 'none', label: 'Top level' },
                    ...departments
                      .filter(department => department.is_active && department.id !== editingDepartment?.id)
                      .map(department => ({ value: String(department.id), label: department.name })),
                  ]}
                  onValueChange={value =>
                    value &&
                    setDraft({
                      ...draft,
                      parent_id: value === 'none' ? null : Number(value),
                    })
                  }
                >
                  <SelectTrigger id='department-parent' className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      <SelectItem value='none'>Top level</SelectItem>
                      {departments
                        .filter(department => department.is_active && department.id !== editingDepartment?.id)
                        .map(department => (
                          <SelectItem key={department.id} value={String(department.id)}>
                            {department.name}
                          </SelectItem>
                        ))}
                    </SelectGroup>
                  </SelectContent>
                </Select>
              </Field>
              <div className='flex items-center justify-between rounded-lg border p-4'>
                <div>
                  <div className='font-medium'>Department active</div>
                  <p className='text-muted-foreground text-sm'>Inactive departments cannot be assigned to new employees.</p>
                </div>
                <Switch
                  aria-label='Department active'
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
                {isSaving ? 'Saving...' : editingDepartment ? 'Save department' : 'Create department'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  )
}

export default DepartmentSettingsTab
