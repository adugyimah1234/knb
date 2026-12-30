'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import { BadgePlus, LoaderCircle, Pencil, Plus, Search, UserRound, UserRoundCheck } from 'lucide-react'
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
  createAdminStaff,
  createEmployeeProfile,
  getAdminDepartments,
  getAdminEmployees,
  getAdminLocations,
  getAdminRoles,
  getAdminStaff,
  syncAdminStaffRoles,
  updateAdminStaff,
  updateEmployeeProfile,
  type DepartmentRecord,
  type EmployeeProfile,
  type EmploymentType,
  type RoleRecord,
  type StaffRole,
  type StaffUser,
  type StoreLocationRecord,
} from '@/lib/admin-settings-api'
import { getAuthenticatedUser } from '@/lib/retail-api'

const staffRoles: { value: StaffRole; label: string }[] = [
  { value: 'admin', label: 'Administrator' },
  { value: 'manager', label: 'Store manager' },
  { value: 'cashier', label: 'Cashier' },
  { value: 'rider', label: 'Delivery rider' },
]

const employmentTypes: { value: EmploymentType; label: string }[] = [
  { value: 'full_time', label: 'Full time' },
  { value: 'part_time', label: 'Part time' },
  { value: 'contract', label: 'Contract' },
  { value: 'temporary', label: 'Temporary' },
  { value: 'casual', label: 'Casual' },
  { value: 'intern', label: 'Intern' },
]

type StaffDraft = {
  name: string
  email: string
  phone: string
  role: StaffRole
  start_date: string
  password: string
  employee_number: string
  job_title: string
  employment_type: EmploymentType
  hire_date: string
  department_id: string
  store_location_id: string
  manager_id: string
  additionalRoleIds: number[]
}

const emptyDraft = (): StaffDraft => ({
  name: '',
  email: '',
  phone: '',
  role: 'cashier',
  start_date: '',
  password: '',
  employee_number: '',
  job_title: '',
  employment_type: 'full_time',
  hire_date: '',
  department_id: '',
  store_location_id: '',
  manager_id: '',
  additionalRoleIds: [],
})

const dateValue = (value: string | null | undefined) => (value ? value.slice(0, 10) : '')

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const StaffSettingsTab = () => {
  const [staff, setStaff] = useState<StaffUser[]>([])
  const [employees, setEmployees] = useState<EmployeeProfile[]>([])
  const [departments, setDepartments] = useState<DepartmentRecord[]>([])
  const [locations, setLocations] = useState<StoreLocationRecord[]>([])
  const [roles, setRoles] = useState<RoleRecord[]>([])
  const [isLoading, setIsLoading] = useState(true)
  const [loadError, setLoadError] = useState<string | null>(null)
  const [search, setSearch] = useState('')
  const [isDialogOpen, setIsDialogOpen] = useState(false)
  const [editingStaff, setEditingStaff] = useState<StaffUser | null>(null)
  const [draft, setDraft] = useState<StaffDraft>(emptyDraft)
  const [submitError, setSubmitError] = useState<string | null>(null)
  const [isSaving, setIsSaving] = useState(false)
  const currentUserId = getAuthenticatedUser()?.id

  const employeeByUserId = useMemo(
    () => new Map(employees.map(employee => [employee.user_id, employee])),
    [employees]
  )

  const loadData = useCallback(async () => {
    try {
      const [staffResponse, employeeResponse, departmentResponse, locationResponse, roleResponse] = await Promise.all([
        getAdminStaff(),
        getAdminEmployees(),
        getAdminDepartments(),
        getAdminLocations(),
        getAdminRoles(),
      ])

      setStaff(staffResponse)
      setEmployees(employeeResponse.map(({ employee_profile }) => employee_profile))
      setDepartments(departmentResponse)
      setLocations(locationResponse)
      setRoles(roleResponse)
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

  const visibleStaff = useMemo(() => {
    const query = search.trim().toLowerCase()

    if (!query) return staff

    return staff.filter(user => {
      const employee = employeeByUserId.get(user.id)

      return [user.name, user.email, user.phone, employee?.employee_number, employee?.job_title]
        .filter(Boolean)
        .some(value => value?.toLowerCase().includes(query))
    })
  }, [employeeByUserId, search, staff])

  const openNewStaff = () => {
    setEditingStaff(null)
    setDraft(emptyDraft())
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const openEditStaff = (user: StaffUser) => {
    const employee = employeeByUserId.get(user.id)

    const roleIds = user.roles
      .filter(role => role.slug !== user.role && (user.role === 'admin' || role.slug !== 'admin'))
      .map(role => role.id)

    setEditingStaff(user)
    setDraft({
      name: user.name,
      email: user.email,
      phone: user.phone ?? '',
      role: user.role,
      start_date: dateValue(user.start_date),
      password: '',
      employee_number: employee?.employee_number ?? '',
      job_title: employee?.job_title ?? '',
      employment_type: employee?.employment_type ?? 'full_time',
      hire_date: dateValue(employee?.hire_date),
      department_id: employee?.department_id ? String(employee.department_id) : '',
      store_location_id: employee?.store_location_id ? String(employee.store_location_id) : '',
      manager_id: employee?.manager_id ? String(employee.manager_id) : '',
      additionalRoleIds: roleIds,
    })
    setSubmitError(null)
    setIsDialogOpen(true)
  }

  const toggleAdditionalRole = (roleId: number, checked: boolean) => {
    setDraft(previous => ({
      ...previous,
      additionalRoleIds: checked
        ? [...new Set([...previous.additionalRoleIds, roleId])]
        : previous.additionalRoleIds.filter(id => id !== roleId),
    }))
  }

  const saveStaff = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSubmitError(null)
    setIsSaving(true)

    let savedUser = editingStaff

    try {
      const staffPayload = {
        name: draft.name.trim(),
        email: draft.email.trim(),
        phone: draft.phone.trim() || null,
        role: draft.role,
        start_date: draft.start_date || null,
        ...(draft.password ? { password: draft.password } : {}),
      }

      savedUser = editingStaff
        ? await updateAdminStaff(editingStaff.id, staffPayload)
        : await createAdminStaff({ ...staffPayload, password: draft.password })
      setEditingStaff(savedUser)

      const defaultRole = roles.find(role => role.slug === draft.role)

      if (!defaultRole) throw new Error(`The default ${draft.role} role is missing. Run the backend RBAC seeder first.`)

      const extraRoleIds = draft.additionalRoleIds.filter(id => {
        const role = roles.find(item => item.id === id)

        return role && role.id !== defaultRole.id && (draft.role === 'admin' || role.slug !== 'admin')
      })

      await syncAdminStaffRoles(savedUser.id, [...new Set([defaultRole.id, ...extraRoleIds])])

      const existingProfile = employeeByUserId.get(savedUser.id)

      const employeePayload = {
        employee_number: draft.employee_number.trim() || null,
        job_title: draft.job_title.trim() || null,
        employment_type: draft.employment_type,
        hire_date: draft.hire_date || null,
        department_id: draft.department_id ? Number(draft.department_id) : null,
        store_location_id: draft.store_location_id ? Number(draft.store_location_id) : null,
        manager_id: draft.manager_id ? Number(draft.manager_id) : null,
      }

      if (existingProfile) {
        await updateEmployeeProfile(savedUser.id, employeePayload)
      } else {
        await createEmployeeProfile({ ...employeePayload, user_id: savedUser.id })
      }

      toast.success(editingStaff ? 'Staff profile saved.' : 'Staff account created.')
      setIsDialogOpen(false)
      setEditingStaff(null)
      await loadData()
    } catch (error) {
      const message = getErrorMessage(error)

      setSubmitError(
        savedUser
          ? `The account exists, but one of its setup steps failed: ${message} Save again to retry the remaining setup.`
          : message
      )
      if (savedUser) await loadData()
    } finally {
      setIsSaving(false)
    }
  }

  const toggleStaffActive = async (user: StaffUser, isActive: boolean) => {
    try {
      await updateAdminStaff(user.id, { is_active: isActive })
      toast.success(isActive ? `${user.name} account activated.` : `${user.name} account deactivated.`)
      await loadData()
    } catch (error) {
      toast.error(getErrorMessage(error))
    }
  }

  if (isLoading) {
    return (
      <div className='flex flex-col gap-4'>
        <Skeleton className='h-28 w-full' />
        <Skeleton className='h-72 w-full' />
      </div>
    )
  }

  if (loadError) {
    return (
      <Alert variant='destructive'>
        <AlertTitle>Staff settings could not load</AlertTitle>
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
        <Card data-tour='settings-staff'>
          <CardHeader className='flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between'>
            <div>
              <CardTitle>Staff accounts</CardTitle>
              <CardDescription className='mt-1'>
                Create a login, add employee details, assign access roles, and disable accounts when staff leave.
              </CardDescription>
            </div>
            <Button onClick={openNewStaff}>
              <Plus data-icon='inline-start' />
              Add staff member
            </Button>
          </CardHeader>
          <CardContent className='flex flex-col gap-4'>
            <Alert>
              <UserRoundCheck />
              <AlertTitle>New accounts need a secure password</AlertTitle>
              <AlertDescription>
                Set an initial password of at least 12 characters and share it with the employee securely. Deactivating
                an account revokes its active API tokens.
              </AlertDescription>
            </Alert>
            <Field className='max-w-sm gap-2'>
              <FieldLabel htmlFor='staff-search'>Find staff</FieldLabel>
              <div className='relative'>
                <Search className='text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2' />
                <Input
                  id='staff-search'
                  className='pl-9'
                  value={search}
                  onChange={event => setSearch(event.target.value)}
                  placeholder='Name, email, employee number'
                />
              </div>
            </Field>
            <Table>
              <TableHeader>
                <TableRow>
                  <TableHead>Staff member</TableHead>
                  <TableHead>Employee details</TableHead>
                  <TableHead>Access</TableHead>
                  <TableHead>Status</TableHead>
                  <TableHead className='text-right'>Actions</TableHead>
                </TableRow>
              </TableHeader>
              <TableBody>
                {visibleStaff.map(user => {
                  const employee = employeeByUserId.get(user.id)

                  return (
                    <TableRow key={user.id}>
                      <TableCell>
                        <div className='font-medium'>{user.name}</div>
                        <div className='text-muted-foreground text-xs'>{user.email}</div>
                        {user.phone && <div className='text-muted-foreground text-xs'>{user.phone}</div>}
                      </TableCell>
                      <TableCell>
                        <div>{employee?.job_title || 'Employee profile'}</div>
                        <div className='text-muted-foreground text-xs'>
                          {employee?.employee_number || 'No employee number'}
                          {employee?.department?.name ? ` - ${employee.department.name}` : ''}
                        </div>
                      </TableCell>
                      <TableCell>
                        <div className='flex max-w-64 flex-wrap gap-1'>
                          {user.roles.length
                            ? user.roles.map(role => (
                                <Badge key={role.id} variant='secondary'>
                                  {role.name}
                                </Badge>
                              ))
                            : <Badge variant='outline'>{user.role}</Badge>}
                        </div>
                      </TableCell>
                      <TableCell>
                        <Badge variant={user.is_active ? 'default' : 'outline'}>
                          {user.is_active ? 'Active' : 'Inactive'}
                        </Badge>
                      </TableCell>
                      <TableCell>
                        <div className='flex items-center justify-end gap-3'>
                          <Switch
                            aria-label={`${user.is_active ? 'Deactivate' : 'Activate'} ${user.name}`}
                            checked={user.is_active}
                            disabled={user.id === currentUserId}
                            onCheckedChange={checked => void toggleStaffActive(user, Boolean(checked))}
                          />
                          <Button variant='outline' size='sm' onClick={() => openEditStaff(user)}>
                            <Pencil data-icon='inline-start' />
                            Edit
                          </Button>
                        </div>
                      </TableCell>
                    </TableRow>
                  )
                })}
                {!visibleStaff.length && (
                  <TableRow>
                    <TableCell colSpan={5} className='py-10 text-center'>
                      <div className='flex flex-col items-center gap-2'>
                        <UserRound className='text-muted-foreground size-5' />
                        <span className='font-medium'>{search ? 'No matching staff' : 'No staff accounts yet'}</span>
                        {!search && (
                          <Button variant='link' onClick={openNewStaff}>
                            <BadgePlus data-icon='inline-start' />
                            Add your first staff member
                          </Button>
                        )}
                      </div>
                    </TableCell>
                  </TableRow>
                )}
              </TableBody>
            </Table>
            <p className='text-muted-foreground text-xs'>
              Showing {visibleStaff.length} of {staff.length} staff accounts.
            </p>
          </CardContent>
        </Card>
      </div>

      <Dialog
        open={isDialogOpen}
        onOpenChange={open => {
          if (!isSaving) setIsDialogOpen(open)
        }}
      >
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-3xl'>
          <DialogHeader>
            <DialogTitle>{editingStaff ? `Edit ${editingStaff.name}` : 'Add staff member'}</DialogTitle>
            <DialogDescription>
              Staff accounts include login access and an employee profile. Grant only the roles needed for the job.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={saveStaff}>
            <FieldGroup className='gap-5'>
              {submitError && (
                <Alert variant='destructive'>
                  <AlertTitle>Setup needs attention</AlertTitle>
                  <AlertDescription>{submitError}</AlertDescription>
                </Alert>
              )}
              <div className='grid gap-4 sm:grid-cols-2'>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='staff-name'>Full name</FieldLabel>
                  <Input
                    id='staff-name'
                    value={draft.name}
                    onChange={event => setDraft({ ...draft, name: event.target.value })}
                    autoComplete='name'
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='staff-email'>Email address</FieldLabel>
                  <Input
                    id='staff-email'
                    type='email'
                    value={draft.email}
                    onChange={event => setDraft({ ...draft, email: event.target.value })}
                    autoComplete='email'
                    required
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='staff-phone'>Phone</FieldLabel>
                  <Input
                    id='staff-phone'
                    value={draft.phone}
                    onChange={event => setDraft({ ...draft, phone: event.target.value })}
                    autoComplete='tel'
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='staff-role'>Primary access role</FieldLabel>
                  <Select
                    value={draft.role}
                    items={staffRoles}
                    onValueChange={value => value && setDraft({ ...draft, role: value as StaffRole })}
                  >
                    <SelectTrigger id='staff-role' className='w-full'>
                      <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                      <SelectGroup>
                        {staffRoles.map(role => (
                          <SelectItem key={role.value} value={role.value}>
                            {role.label}
                          </SelectItem>
                        ))}
                      </SelectGroup>
                    </SelectContent>
                  </Select>
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='staff-start-date'>Account start date</FieldLabel>
                  <Input
                    id='staff-start-date'
                    type='date'
                    value={draft.start_date}
                    onChange={event => setDraft({ ...draft, start_date: event.target.value })}
                  />
                </Field>
                <Field className='gap-2'>
                  <FieldLabel htmlFor='staff-password'>
                    {editingStaff ? 'Set a new password (optional)' : 'Initial password'}
                  </FieldLabel>
                  <Input
                    id='staff-password'
                    type='password'
                    autoComplete='new-password'
                    minLength={12}
                    required={!editingStaff}
                    value={draft.password}
                    onChange={event => setDraft({ ...draft, password: event.target.value })}
                  />
                  <FieldDescription>
                    At least 12 characters. Existing passwords are never shown; enter a new password only when resetting it.
                  </FieldDescription>
                </Field>
              </div>

              <FieldSet className='gap-3 rounded-lg border p-4'>
                <FieldLegend variant='label'>Additional role grants</FieldLegend>
                <FieldDescription>
                  These grants add permissions on top of the primary role. The Administrator grant is only available to
                  an account whose primary role is Administrator.
                </FieldDescription>
                <div className='grid gap-2 sm:grid-cols-2'>
                  {roles
                    .filter(role => role.slug !== draft.role && (draft.role === 'admin' || role.slug !== 'admin'))
                    .map(role => (
                      <Field key={role.id} orientation='horizontal' className='items-center gap-3'>
                        <Checkbox
                          id={`staff-extra-role-${role.id}`}
                          checked={draft.additionalRoleIds.includes(role.id)}
                          onCheckedChange={checked => toggleAdditionalRole(role.id, Boolean(checked))}
                        />
                        <FieldLabel htmlFor={`staff-extra-role-${role.id}`} className='font-normal'>
                          <span>{role.name}</span>
                          {role.description && <span className='text-muted-foreground text-xs'>{role.description}</span>}
                        </FieldLabel>
                      </Field>
                    ))}
                </div>
              </FieldSet>

              <div className='border-t pt-5'>
                <div className='mb-4'>
                  <h3 className='font-medium'>Employee profile</h3>
                  <p className='text-muted-foreground text-sm'>Organizational details used for staff management.</p>
                </div>
                <div className='grid gap-4 sm:grid-cols-2'>
                  <Field className='gap-2'>
                    <FieldLabel htmlFor='employee-number'>Employee number</FieldLabel>
                    <Input
                      id='employee-number'
                      value={draft.employee_number}
                      onChange={event => setDraft({ ...draft, employee_number: event.target.value })}
                    />
                  </Field>
                  <Field className='gap-2'>
                    <FieldLabel htmlFor='employee-job-title'>Job title</FieldLabel>
                    <Input
                      id='employee-job-title'
                      value={draft.job_title}
                      onChange={event => setDraft({ ...draft, job_title: event.target.value })}
                    />
                  </Field>
                  <Field className='gap-2'>
                    <FieldLabel htmlFor='employee-type'>Employment type</FieldLabel>
                    <Select
                      value={draft.employment_type}
                      items={employmentTypes}
                      onValueChange={value =>
                        value && setDraft({ ...draft, employment_type: value as EmploymentType })
                      }
                    >
                      <SelectTrigger id='employee-type' className='w-full'>
                        <SelectValue />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectGroup>
                          {employmentTypes.map(type => (
                            <SelectItem key={type.value} value={type.value}>
                              {type.label}
                            </SelectItem>
                          ))}
                        </SelectGroup>
                      </SelectContent>
                    </Select>
                  </Field>
                  <Field className='gap-2'>
                    <FieldLabel htmlFor='employee-hire-date'>Hire date</FieldLabel>
                    <Input
                      id='employee-hire-date'
                      type='date'
                      value={draft.hire_date}
                      onChange={event => setDraft({ ...draft, hire_date: event.target.value })}
                    />
                  </Field>
                  <Field className='gap-2'>
                    <FieldLabel htmlFor='employee-department'>Department</FieldLabel>
                    <Select
                      value={draft.department_id || 'none'}
                      items={[
                        { value: 'none', label: 'No department' },
                        ...departments
                          .filter(department => department.is_active)
                          .map(department => ({ value: String(department.id), label: department.name })),
                      ]}
                      onValueChange={value =>
                        value && setDraft({ ...draft, department_id: value === 'none' ? '' : value })
                      }
                    >
                      <SelectTrigger id='employee-department' className='w-full'>
                        <SelectValue placeholder='No department' />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectGroup>
                          <SelectItem value='none'>No department</SelectItem>
                          {departments
                            .filter(department => department.is_active)
                            .map(department => (
                              <SelectItem key={department.id} value={String(department.id)}>
                                {department.name}
                              </SelectItem>
                            ))}
                        </SelectGroup>
                      </SelectContent>
                    </Select>
                  </Field>
                  <Field className='gap-2'>
                    <FieldLabel htmlFor='employee-location'>Primary location</FieldLabel>
                    <Select
                      value={draft.store_location_id || 'none'}
                      items={[
                        { value: 'none', label: 'No assigned location' },
                        ...locations
                          .filter(location => location.is_active)
                          .map(location => ({ value: String(location.id), label: location.name })),
                      ]}
                      onValueChange={value =>
                        value && setDraft({ ...draft, store_location_id: value === 'none' ? '' : value })
                      }
                    >
                      <SelectTrigger id='employee-location' className='w-full'>
                        <SelectValue placeholder='No assigned location' />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectGroup>
                          <SelectItem value='none'>No assigned location</SelectItem>
                          {locations
                            .filter(location => location.is_active)
                            .map(location => (
                              <SelectItem key={location.id} value={String(location.id)}>
                                {location.name}
                              </SelectItem>
                            ))}
                        </SelectGroup>
                      </SelectContent>
                    </Select>
                  </Field>
                  <Field className='gap-2'>
                    <FieldLabel htmlFor='employee-manager'>Reports to</FieldLabel>
                    <Select
                      value={draft.manager_id || 'none'}
                      items={[
                        { value: 'none', label: 'No manager' },
                        ...staff
                          .filter(user => user.is_active && user.id !== editingStaff?.id)
                          .map(user => ({ value: String(user.id), label: user.name })),
                      ]}
                      onValueChange={value =>
                        value && setDraft({ ...draft, manager_id: value === 'none' ? '' : value })
                      }
                    >
                      <SelectTrigger id='employee-manager' className='w-full'>
                        <SelectValue placeholder='No manager' />
                      </SelectTrigger>
                      <SelectContent>
                        <SelectGroup>
                          <SelectItem value='none'>No manager</SelectItem>
                          {staff
                            .filter(user => user.is_active && user.id !== editingStaff?.id)
                            .map(user => (
                              <SelectItem key={user.id} value={String(user.id)}>
                                {user.name}
                              </SelectItem>
                            ))}
                        </SelectGroup>
                      </SelectContent>
                    </Select>
                  </Field>
                </div>
              </div>
            </FieldGroup>
            <DialogFooter className='mt-6'>
              <Button type='button' variant='outline' onClick={() => setIsDialogOpen(false)} disabled={isSaving}>
                Cancel
              </Button>
              <Button type='submit' disabled={isSaving}>
                {isSaving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                {isSaving ? 'Saving setup...' : editingStaff ? 'Save staff' : 'Create staff account'}
              </Button>
            </DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </>
  )
}

export default StaffSettingsTab
