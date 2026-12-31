'use client'

import { useCallback, useEffect, useMemo, useState, type FormEvent } from 'react'

import type { ColumnDef } from '@tanstack/react-table'
import { getCoreRowModel, getPaginationRowModel, useReactTable } from '@tanstack/react-table'
import { ArrowLeft, ArrowRight, CalendarClock, CalendarDays, Clock3, LoaderCircle, Pencil, Plus, RefreshCw, UserRound, UsersRound } from 'lucide-react'
import Link from 'next/link'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { DropdownMenuItem } from '@/components/ui/dropdown-menu'
import { Field, FieldDescription, FieldGroup, FieldLabel } from '@/components/ui/field'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Switch } from '@/components/ui/switch'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import { Textarea } from '@/components/ui/textarea'
import { ApiError, clearAccessToken, getAuthenticatedUser } from '@/lib/retail-api'
import type { EmployeeRecord } from '@/lib/admin-settings-api'
import {
  assignWorkforceShift,
  clockIn,
  clockOut,
  createWorkforceShift,
  getAttendanceRecords,
  getShiftAssignments,
  getWorkforceEmployees,
  getWorkforceShifts,
  updateShiftAssignment,
  updateWorkforceShift,
  type AttendanceRecord,
  type ShiftAssignmentRecord,
  type WorkforceShift,
} from '@/lib/workforce-api'

type ShiftDraft = {
  name: string
  starts_at: string
  ends_at: string
  break_minutes: string
  is_active: boolean
}

const emptyShift = (): ShiftDraft => ({ name: '', starts_at: '08:00', ends_at: '16:00', break_minutes: '30', is_active: true })

const dateText = (date: Date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')

  return `${year}-${month}-${day}`
}

const plusDays = (date: Date, amount: number) => {
  const result = new Date(date)

  result.setDate(result.getDate() + amount)

  return result
}

const today = () => dateText(new Date())

const currentWeekStart = () => {
  const date = new Date()
  const offset = (date.getDay() + 6) % 7

  return plusDays(date, -offset)
}

const weekRange = (offset: number) => {
  const start = plusDays(currentWeekStart(), offset * 7)
  const end = plusDays(start, 6)

  return { start, end, from: dateText(start), to: dateText(end) }
}

const parseDate = (value: string | null | undefined) => {
  if (!value) return null

  const date = /^\d{4}-\d{2}-\d{2}$/.test(value)
    ? new Date(`${value}T12:00:00`)
    : new Date(value)

  return Number.isNaN(date.getTime()) ? null : date
}

const displayDate = (value: string | null | undefined, options: Intl.DateTimeFormatOptions = { weekday: 'short', month: 'short', day: 'numeric' }) => {
  const date = parseDate(value)

  return date ? new Intl.DateTimeFormat('en-GH', options).format(date) : '—'
}

const displayTime = (value: string | null) => {
  const date = parseDate(value)

  return date ? new Intl.DateTimeFormat('en-GH', { hour: 'numeric', minute: '2-digit' }).format(date) : '—'
}

const duration = (minutes: string | number | null) => {
  if (minutes === null) return '—'
  const total = Number(minutes)
  const hours = Math.floor(total / 60)
  const remainder = Math.round(total % 60)

  return `${hours}h ${remainder}m`
}

const statusVariant = (status: ShiftAssignmentRecord['status'] | AttendanceRecord['status']): 'default' | 'secondary' | 'outline' | 'destructive' => {
  if (status === 'completed') return 'secondary'
  if (status === 'no_show') return 'destructive'
  if (status === 'open' || status === 'scheduled') return 'default'

  return 'outline'
}

const getErrorMessage = (error: unknown) =>
  error instanceof Error ? error.message : 'The request could not be completed.'

const WorkforcePage = () => {
  const router = useRouter()
  const user = getAuthenticatedUser()
  const permissions = new Set(user?.permissions ?? [])
  const canViewTeam = user?.role === 'admin' || permissions.has('hr.employees.view')

  const canManageShifts = user?.role === 'admin' || (
    permissions.has('hr.shifts.create') && permissions.has('hr.shifts.update')
  )

  const canManageStaff = user?.role === 'admin' || permissions.has('administration.users.view')

  const canClockIn = user?.role === 'admin' || permissions.has('hr.attendance.create')
  const canClockOut = user?.role === 'admin' || permissions.has('hr.attendance.update')

  const [tab, setTab] = useState('schedule')
  const [employees, setEmployees] = useState<EmployeeRecord[]>([])
  const [shifts, setShifts] = useState<WorkforceShift[]>([])
  const [assignments, setAssignments] = useState<ShiftAssignmentRecord[]>([])
  const [todaySchedule, setTodaySchedule] = useState<ShiftAssignmentRecord[]>([])
  const [attendance, setAttendance] = useState<AttendanceRecord[]>([])
  const [openAttendance, setOpenAttendance] = useState<AttendanceRecord | null>(null)
  const [weekOffset, setWeekOffset] = useState(0)
  const [loading, setLoading] = useState(true)
  const [teamError, setTeamError] = useState<string | null>(null)
  const [shiftError, setShiftError] = useState<string | null>(null)
  const [scheduleError, setScheduleError] = useState<string | null>(null)
  const [attendanceError, setAttendanceError] = useState<string | null>(null)
  const [refresh, setRefresh] = useState(0)

  const [shiftDialogOpen, setShiftDialogOpen] = useState(false)
  const [editingShift, setEditingShift] = useState<WorkforceShift | null>(null)
  const [shiftDraft, setShiftDraft] = useState<ShiftDraft>(emptyShift())
  const [assignmentDialogOpen, setAssignmentDialogOpen] = useState(false)
  const [assignmentDraft, setAssignmentDraft] = useState({ user_id: '', shift_id: '', date: today(), note: '' })
  const [selectedClockInShift, setSelectedClockInShift] = useState('')
  const [breakMinutes, setBreakMinutes] = useState('')
  const [busy, setBusy] = useState(false)

  const range = useMemo(() => weekRange(weekOffset), [weekOffset])

  const visibleAssignments = useMemo(
    () => assignments.filter(assignment => assignment.date.slice(0, 10) >= range.from && assignment.date.slice(0, 10) <= range.to),
    [assignments, range.from, range.to]
  )

  const activeEmployees = useMemo(
    () => employees.filter(employee => employee.is_active && !employee.employee_profile.termination_date),
    [employees]
  )

  const todayAssignments = useMemo(
    () => todaySchedule.filter(assignment => assignment.status === 'scheduled'),
    [todaySchedule]
  )

  const canClockOutNow = Boolean(openAttendance && canClockOut)

  const handleError = useCallback((cause: unknown) => {
    if (cause instanceof ApiError && cause.status === 401) {
      clearAccessToken()
      router.replace('/pages/auth/login')

      return
    }

    toast.error(getErrorMessage(cause))
  }, [router])

  const loadData = useCallback(async () => {
    setLoading(true)
    setTeamError(null)
    setShiftError(null)
    setScheduleError(null)
    setAttendanceError(null)

    const [teamResult, shiftResult, scheduleResult, todayScheduleResult, attendanceResult, openResult] = await Promise.allSettled([
      canViewTeam ? getWorkforceEmployees() : Promise.resolve(null),
      getWorkforceShifts(),
      getShiftAssignments(range.from, range.to),
      getShiftAssignments(today(), today()),
      getAttendanceRecords({ from: dateText(plusDays(new Date(), -13)), to: today() }),
      getAttendanceRecords({ status: 'open' }),
    ])

    if (teamResult.status === 'fulfilled') {
      if (teamResult.value) setEmployees(teamResult.value)
    } else {
      setTeamError(getErrorMessage(teamResult.reason))
    }

    if (shiftResult.status === 'fulfilled') setShifts(shiftResult.value)
    else setShiftError(getErrorMessage(shiftResult.reason))

    if (scheduleResult.status === 'fulfilled') setAssignments(scheduleResult.value)
    else setScheduleError(getErrorMessage(scheduleResult.reason))

    if (todayScheduleResult.status === 'fulfilled') setTodaySchedule(todayScheduleResult.value)
    else setScheduleError(getErrorMessage(todayScheduleResult.reason))

    if (attendanceResult.status === 'fulfilled') setAttendance(attendanceResult.value.data)
    else setAttendanceError(getErrorMessage(attendanceResult.reason))

    if (openResult.status === 'fulfilled') {
      setOpenAttendance(openResult.value.data.find(record => record.user_id === user?.id) ?? null)
    }
    else setAttendanceError(getErrorMessage(openResult.reason))

    const failures = [teamResult, shiftResult, scheduleResult, todayScheduleResult, attendanceResult, openResult]
      .filter((result): result is PromiseRejectedResult => result.status === 'rejected')

    if (failures.some(result => result.reason instanceof ApiError && result.reason.status === 401)) {
      clearAccessToken()
      router.replace('/pages/auth/login')
    }

    setLoading(false)
  }, [canViewTeam, range.from, range.to, router, user?.id])

  useEffect(() => {
    let active = true

    const timer = window.setTimeout(() => {
      if (active) void loadData()
    }, 0)

    return () => {
      active = false
      window.clearTimeout(timer)
    }
  }, [loadData, refresh])

  const openNewShift = () => {
    setEditingShift(null)
    setShiftDraft(emptyShift())
    setShiftDialogOpen(true)
  }

  const openEditShift = (shift: WorkforceShift) => {
    setEditingShift(shift)
    setShiftDraft({
      name: shift.name,
      starts_at: shift.starts_at.slice(0, 5),
      ends_at: shift.ends_at.slice(0, 5),
      break_minutes: String(shift.break_minutes),
      is_active: shift.is_active,
    })
    setShiftDialogOpen(true)
  }

  const saveShift = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setBusy(true)

    try {
      const payload = {
        name: shiftDraft.name.trim(),
        starts_at: shiftDraft.starts_at,
        ends_at: shiftDraft.ends_at,
        break_minutes: Number(shiftDraft.break_minutes) || 0,
      }

      if (editingShift) {
        await updateWorkforceShift(editingShift.id, { ...payload, is_active: shiftDraft.is_active })
      } else {
        await createWorkforceShift(payload)
      }

      setShiftDialogOpen(false)
      setRefresh(value => value + 1)
      toast.success(editingShift ? 'Shift updated.' : 'Shift created.')
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const openAssignment = () => {
    setAssignmentDraft({
      user_id: '',
      shift_id: String(shifts.find(shift => shift.is_active)?.id ?? ''),
      date: today(),
      note: '',
    })
    setAssignmentDialogOpen(true)
  }

  const saveAssignment = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setBusy(true)

    try {
      await assignWorkforceShift({
        user_id: Number(assignmentDraft.user_id),
        shift_id: Number(assignmentDraft.shift_id),
        date: assignmentDraft.date,
        ...(assignmentDraft.note.trim() ? { note: assignmentDraft.note.trim() } : {}),
      })
      setAssignmentDialogOpen(false)
      setRefresh(value => value + 1)
      toast.success('Shift assigned.')
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const changeAssignmentStatus = async (assignment: ShiftAssignmentRecord, status: 'cancelled' | 'no_show') => {
    try {
      await updateShiftAssignment(assignment.id, { status })
      setRefresh(value => value + 1)
      toast.success(status === 'cancelled' ? 'Shift assignment cancelled.' : 'Assignment marked as no-show.')
    } catch (cause) {
      handleError(cause)
    }
  }

  const submitClockIn = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setBusy(true)

    try {
      await clockIn(selectedClockInShift ? { shift_assignment_id: Number(selectedClockInShift) } : {})
      setSelectedClockInShift('')
      setRefresh(value => value + 1)
      toast.success('You are clocked in.')
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const submitClockOut = async () => {
    setBusy(true)

    try {
      await clockOut(breakMinutes === '' ? undefined : Number(breakMinutes))
      setBreakMinutes('')
      setRefresh(value => value + 1)
      toast.success('You are clocked out.')
    } catch (cause) {
      handleError(cause)
    } finally {
      setBusy(false)
    }
  }

  const employeeColumns = useMemo<ColumnDef<EmployeeRecord>[]>(
    () => [
      { accessorKey: 'name', header: 'Employee', enableSorting: false, cell: ({ row }) => <div><div className='font-medium'>{row.original.name}</div><div className='text-xs text-muted-foreground'>{row.original.email}{row.original.phone ? ` · ${row.original.phone}` : ''}</div></div> },
      { accessorKey: 'employee_profile.job_title', id: 'position', header: 'Position', enableSorting: false, cell: ({ row }) => <div><div>{row.original.employee_profile.job_title || '—'}</div><div className='text-xs text-muted-foreground'>{row.original.employee_profile.employee_number || 'No employee number'}</div></div> },
      { accessorKey: 'employee_profile.department.name', id: 'department', header: 'Department', enableSorting: false, cell: ({ row }) => row.original.employee_profile.department?.name ?? '—' },
      { accessorKey: 'employee_profile.store_location.name', id: 'location', header: 'Location', enableSorting: false, cell: ({ row }) => row.original.employee_profile.store_location?.name ?? '—' },
      { accessorKey: 'employee_profile.employment_type', id: 'employment', header: 'Employment', enableSorting: false, cell: ({ row }) => <span className='capitalize'>{row.original.employee_profile.employment_type.replace('_', ' ')}</span> },
      { accessorKey: 'is_active', header: 'Status', enableSorting: false, cell: ({ row }) => <Badge variant={row.original.is_active && !row.original.employee_profile.termination_date ? 'secondary' : 'outline'}>{row.original.is_active && !row.original.employee_profile.termination_date ? 'Active' : 'Inactive'}</Badge> }
    ],
    []
  )

  const assignmentColumns = useMemo<ColumnDef<ShiftAssignmentRecord>[]>(() => {
    const columns: ColumnDef<ShiftAssignmentRecord>[] = [
      { accessorKey: 'date', header: 'Date', enableSorting: false, cell: ({ row }) => displayDate(row.original.date) }
    ]

    if (canManageShifts) {
      columns.push({
        id: 'employee',
        header: 'Employee',
        enableSorting: false,
        cell: ({ row }) => <div><div className='font-medium'>{row.original.user?.name ?? 'Staff member'}</div><div className='text-xs text-muted-foreground'>{row.original.user?.role ?? ''}</div></div>
      })
    }

    columns.push(
      { id: 'shift', header: 'Shift', enableSorting: false, cell: ({ row }) => <div><div className='font-medium'>{row.original.shift.name}</div>{row.original.note && <div className='max-w-48 truncate text-xs text-muted-foreground'>{row.original.note}</div>}</div> },
      { id: 'hours', header: 'Hours', enableSorting: false, cell: ({ row }) => `${row.original.shift.starts_at.slice(0, 5)}–${row.original.shift.ends_at.slice(0, 5)}${row.original.shift.crosses_midnight ? ' (+1 day)' : ''}` },
      { id: 'location', header: 'Location', enableSorting: false, cell: ({ row }) => row.original.store_location?.name ?? '—' },
      { accessorKey: 'status', header: 'Status', enableSorting: false, cell: ({ row }) => <Badge variant={statusVariant(row.original.status)}>{row.original.status.replace('_', ' ')}</Badge> }
    )

    return columns
  }, [canManageShifts])

  const attendanceColumns = useMemo<ColumnDef<AttendanceRecord>[]>(() => {
    const columns: ColumnDef<AttendanceRecord>[] = []

    if (canViewTeam) {
      columns.push({
        id: 'employee',
        header: 'Employee',
        enableSorting: false,
        cell: ({ row }) => <div><div className='font-medium'>{row.original.user?.name ?? 'Staff member'}</div><div className='text-xs text-muted-foreground'>{row.original.user?.email ?? ''}</div></div>
      })
    }

    columns.push(
      { accessorKey: 'clock_in_at', header: 'Date', enableSorting: false, cell: ({ row }) => displayDate(row.original.clock_in_at, { year: 'numeric', month: 'short', day: 'numeric' }) },
      { accessorKey: 'clock_in_at', id: 'clock_in', header: 'Clock in', enableSorting: false, cell: ({ row }) => displayTime(row.original.clock_in_at) },
      { accessorKey: 'clock_out_at', header: 'Clock out', enableSorting: false, cell: ({ row }) => displayTime(row.original.clock_out_at) },
      { id: 'shift', header: 'Shift', enableSorting: false, cell: ({ row }) => row.original.shift_assignment?.shift?.name ?? 'Unassigned' },
      { accessorKey: 'worked_minutes', header: 'Worked', enableSorting: false, cell: ({ row }) => duration(row.original.worked_minutes) },
      { accessorKey: 'status', header: 'Status', enableSorting: false, cell: ({ row }) => <Badge variant={statusVariant(row.original.status)}>{row.original.status}</Badge> }
    )

    return columns
  }, [canViewTeam])

  // eslint-disable-next-line react-hooks/incompatible-library
  const employeeTable = useReactTable({ data: employees, columns: employeeColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: employee => String(employee.id) })

  const assignmentTable = useReactTable({ data: visibleAssignments, columns: assignmentColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: assignment => String(assignment.id) })

  const attendanceTable = useReactTable({ data: attendance, columns: attendanceColumns, getCoreRowModel: getCoreRowModel(), getPaginationRowModel: getPaginationRowModel(), getRowId: record => String(record.id) })

  const visibleTabs = [
    ...(canViewTeam ? [{ value: 'team', label: 'Team', icon: UsersRound }] : []),
    { value: 'schedule', label: canManageShifts ? 'Schedule' : 'My schedule', icon: CalendarDays },
    { value: 'attendance', label: canViewTeam ? 'Attendance' : 'My attendance', icon: Clock3 },
  ]

  return (
    <div className='flex flex-col gap-6 pb-8'>
      <header className='flex flex-wrap items-end justify-between gap-4'>
        <div>
          <div className='mb-2 flex items-center gap-2 text-xs text-muted-foreground'>
            <span className='size-2 rounded-full bg-primary' />
            Store <span aria-hidden='true'>/</span> People operations
          </div>
          <h1 className='font-heading text-3xl font-semibold tracking-tight'>Workforce</h1>
          <p className='mt-1 text-sm text-muted-foreground'>Staff records, shift coverage and attendance in one place.</p>
        </div>
        <Button variant='outline' onClick={() => setRefresh(value => value + 1)} disabled={loading}>
          {loading ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <RefreshCw data-icon='inline-start' />}
          Refresh
        </Button>
      </header>

      <Tabs value={tab} onValueChange={setTab}>
        <TabsList data-tour='workforce-tabs'>
          {visibleTabs.map(({ value, label, icon: Icon }) => (
            <TabsTrigger key={value} value={value} data-tour={value === 'schedule' ? 'workforce-schedule-tab' : value === 'attendance' ? 'workforce-attendance-tab' : undefined}><Icon data-icon='inline-start' />{label}</TabsTrigger>
          ))}
        </TabsList>

        {canViewTeam && (
          <TabsContent value='team'>
            {teamError && <Alert variant='destructive'><AlertTitle>Employee directory unavailable</AlertTitle><AlertDescription>{teamError}</AlertDescription></Alert>}
            <Card data-tour='workforce-team'>
              <CardHeader className='gap-4 sm:flex-row sm:items-center sm:justify-between'>
                <div><CardTitle>Employee directory</CardTitle><CardDescription>Employee records are linked to staff login and access profiles.</CardDescription></div>
                {canManageStaff && <Button variant='outline' render={<Link href='/settings' />} nativeButton={false}><UserRound data-icon='inline-start' />Manage staff profiles</Button>}
              </CardHeader>
              <CardContent>
                <DataTableShell
                  table={employeeTable}
                  loading={loading}
                  rowCount={employees.length}
                  emptyState='No employee profiles found. Create staff accounts and employee profiles in Settings.'
                />
              </CardContent>
            </Card>
          </TabsContent>
        )}

        <TabsContent value='schedule'>
          <div className='flex flex-col gap-4'>
            {scheduleError && <Alert variant='destructive'><AlertTitle>Schedule unavailable</AlertTitle><AlertDescription>{scheduleError}</AlertDescription></Alert>}
            {shiftError && <Alert variant='destructive'><AlertTitle>Shift definitions unavailable</AlertTitle><AlertDescription>{shiftError}</AlertDescription></Alert>}
            <Card data-tour='workforce-schedule'>
              <CardHeader className='flex-row flex-wrap items-center justify-between gap-4'>
                <div><CardTitle>{canManageShifts ? 'Shift schedule' : 'Your schedule'}</CardTitle><CardDescription>{displayDate(range.from)} – {displayDate(range.to)}</CardDescription></div>
                <div className='flex flex-wrap gap-2'>
                  <Button size='icon' variant='outline' aria-label='Previous week' onClick={() => setWeekOffset(value => value - 1)}><ArrowLeft /></Button>
                  <Button size='sm' variant='outline' onClick={() => setWeekOffset(0)}>This week</Button>
                  <Button size='icon' variant='outline' aria-label='Next week' onClick={() => setWeekOffset(value => value + 1)}><ArrowRight /></Button>
                  {canManageShifts && <Button variant='outline' onClick={openNewShift}><Plus data-icon='inline-start' />Create shift</Button>}
                  {canManageShifts && <Button onClick={openAssignment} disabled={!activeEmployees.length || !shifts.some(shift => shift.is_active)}><CalendarClock data-icon='inline-start' />Assign staff</Button>}
                </div>
              </CardHeader>
              <CardContent>
                <DataTableShell
                  table={assignmentTable}
                  loading={loading}
                  rowCount={visibleAssignments.length}
                  emptyState='No shifts are scheduled for this week.'
                  renderRowActions={canManageShifts ? row => (
                    <>
                      {row.original.status === 'scheduled' && row.original.date > today() && <DropdownMenuItem onClick={() => void changeAssignmentStatus(row.original, 'cancelled')}>Cancel shift</DropdownMenuItem>}
                      {row.original.status === 'scheduled' && row.original.date <= today() && <DropdownMenuItem onClick={() => void changeAssignmentStatus(row.original, 'no_show')}>Mark as no-show</DropdownMenuItem>}
                    </>
                  ) : undefined}
                />
              </CardContent>
            </Card>

            {canManageShifts && (
              <Card>
                <CardHeader><CardTitle>Shift templates</CardTitle><CardDescription>Define the working hours managers can assign to staff.</CardDescription></CardHeader>
                <CardContent>
                  <div className='grid gap-3 md:grid-cols-2 xl:grid-cols-3'>
                    {shifts.map(shift => (
                      <div key={shift.id} className='flex items-center justify-between gap-3 rounded-lg border p-4'>
                        <div className='min-w-0'>
                          <div className='flex items-center gap-2'><p className='truncate font-medium'>{shift.name}</p><Badge variant={shift.is_active ? 'secondary' : 'outline'}>{shift.is_active ? 'Active' : 'Inactive'}</Badge></div>
                          <p className='mt-1 text-sm text-muted-foreground'>{shift.starts_at.slice(0, 5)}–{shift.ends_at.slice(0, 5)}{shift.crosses_midnight ? ' overnight' : ''} · {shift.break_minutes} min break</p>
                        </div>
                        <Button size='icon' variant='ghost' aria-label={`Edit ${shift.name}`} onClick={() => openEditShift(shift)}><Pencil /></Button>
                      </div>
                    ))}
                    {!loading && !shifts.length && <p className='text-sm text-muted-foreground'>Create your first shift template to start scheduling staff.</p>}
                  </div>
                </CardContent>
              </Card>
            )}
          </div>
        </TabsContent>

        <TabsContent value='attendance'>
          <div className='grid gap-4 xl:grid-cols-[minmax(280px,0.7fr)_minmax(0,1.3fr)]'>
            <Card className='h-fit' data-tour='workforce-attendance'>
              <CardHeader><CardTitle className='flex items-center gap-2'><Clock3 />{canViewTeam ? 'Your time clock' : 'Time clock'}</CardTitle><CardDescription>Record your attendance for the current workday.</CardDescription></CardHeader>
              <CardContent className='flex flex-col gap-4'>
                {openAttendance ? (
                  <>
                    <div className='rounded-lg bg-muted/50 p-4'>
                      <div className='flex items-center justify-between gap-3'><p className='font-medium'>Currently clocked in</p><Badge variant='secondary'>Active</Badge></div>
                      <p className='mt-1 text-sm text-muted-foreground'>Since {displayTime(openAttendance.clock_in_at)}{openAttendance.shift_assignment?.shift?.name ? ` · ${openAttendance.shift_assignment.shift.name}` : ''}</p>
                    </div>
                    {canClockOut && <Field><FieldLabel htmlFor='break-minutes'>Break taken (minutes)</FieldLabel><Input id='break-minutes' type='number' min='0' max='1440' value={breakMinutes || String(openAttendance.break_minutes)} onChange={event => setBreakMinutes(event.target.value)} /><FieldDescription>Break time is deducted from hours worked.</FieldDescription></Field>}
                    <Button disabled={busy || !canClockOutNow} onClick={() => void submitClockOut()}>{busy && <LoaderCircle className='animate-spin' data-icon='inline-start' />}Clock out</Button>
                  </>
                ) : canClockIn ? (
                  <form onSubmit={event => void submitClockIn(event)} className='flex flex-col gap-4'>
                    {todayAssignments.length > 0 && (
                      <Field>
                        <FieldLabel htmlFor='attendance-shift'>Today&apos;s assigned shift</FieldLabel>
                        <Select value={selectedClockInShift || 'unassigned'} onValueChange={value => setSelectedClockInShift(value === 'unassigned' || !value ? '' : value)}>
                          <SelectTrigger id='attendance-shift'><SelectValue /></SelectTrigger>
                          <SelectContent><SelectGroup>
                            <SelectItem value='unassigned'>Clock in without linking a shift</SelectItem>
                            {todayAssignments.map(assignment => <SelectItem key={assignment.id} value={String(assignment.id)}>{assignment.shift.name} · {assignment.shift.starts_at.slice(0, 5)}–{assignment.shift.ends_at.slice(0, 5)}</SelectItem>)}
                          </SelectGroup></SelectContent>
                        </Select>
                        <FieldDescription>Linking your assigned shift helps managers review attendance.</FieldDescription>
                      </Field>
                    )}
                    <Button type='submit' disabled={busy}>{busy && <LoaderCircle className='animate-spin' data-icon='inline-start' />}Clock in</Button>
                  </form>
                ) : <p className='text-sm text-muted-foreground'>Your account does not have permission to clock in or out.</p>}
                {!canViewTeam && <p className='text-xs text-muted-foreground'>You can only view your own attendance records.</p>}
              </CardContent>
            </Card>

            <Card>
              <CardHeader><CardTitle>{canViewTeam ? 'Attendance register' : 'My attendance history'}</CardTitle><CardDescription>Clock-in/out records for the last 14 days.</CardDescription></CardHeader>
              <CardContent>
                {attendanceError && <Alert variant='destructive' className='mb-4'><AlertTitle>Attendance records unavailable</AlertTitle><AlertDescription>{attendanceError}</AlertDescription></Alert>}
                <DataTableShell
                  table={attendanceTable}
                  loading={loading}
                  rowCount={attendance.length}
                  emptyState='No attendance has been recorded in the last two weeks.'
                />
              </CardContent>
            </Card>
          </div>
        </TabsContent>
      </Tabs>

      <Dialog open={shiftDialogOpen} onOpenChange={setShiftDialogOpen}>
        <DialogContent>
          <DialogHeader><DialogTitle>{editingShift ? 'Edit shift template' : 'Create shift template'}</DialogTitle><DialogDescription>Define start/end time and break duration. Overnight shifts are supported.</DialogDescription></DialogHeader>
          <form onSubmit={event => void saveShift(event)}>
            <FieldGroup>
              <Field><FieldLabel htmlFor='shift-name'>Shift name</FieldLabel><Input id='shift-name' required maxLength={255} value={shiftDraft.name} onChange={event => setShiftDraft(current => ({ ...current, name: event.target.value }))} /></Field>
              <div className='grid grid-cols-2 gap-3'>
                <Field><FieldLabel htmlFor='shift-start'>Starts at</FieldLabel><Input id='shift-start' type='time' required value={shiftDraft.starts_at} onChange={event => setShiftDraft(current => ({ ...current, starts_at: event.target.value }))} /></Field>
                <Field><FieldLabel htmlFor='shift-end'>Ends at</FieldLabel><Input id='shift-end' type='time' required value={shiftDraft.ends_at} onChange={event => setShiftDraft(current => ({ ...current, ends_at: event.target.value }))} /></Field>
              </div>
              <Field><FieldLabel htmlFor='shift-break'>Break (minutes)</FieldLabel><Input id='shift-break' type='number' min='0' max='1440' value={shiftDraft.break_minutes} onChange={event => setShiftDraft(current => ({ ...current, break_minutes: event.target.value }))} /></Field>
              {editingShift && <Field><div className='flex items-center justify-between gap-3'><FieldLabel htmlFor='shift-active'>Active for new assignments</FieldLabel><Switch id='shift-active' checked={shiftDraft.is_active} onCheckedChange={checked => setShiftDraft(current => ({ ...current, is_active: checked }))} /></div></Field>}
            </FieldGroup>
            <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setShiftDialogOpen(false)}>Cancel</Button><Button type='submit' disabled={busy}>{busy && <LoaderCircle className='animate-spin' data-icon='inline-start' />}{editingShift ? 'Save changes' : 'Create shift'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <Dialog open={assignmentDialogOpen} onOpenChange={setAssignmentDialogOpen}>
        <DialogContent>
          <DialogHeader><DialogTitle>Assign a shift</DialogTitle><DialogDescription>Choose an active employee, shift template and date. The API prevents overlapping shifts.</DialogDescription></DialogHeader>
          <form onSubmit={event => void saveAssignment(event)}>
            <FieldGroup>
              <Field><FieldLabel htmlFor='assignment-employee'>Employee</FieldLabel><Select required value={assignmentDraft.user_id} onValueChange={value => setAssignmentDraft(current => ({ ...current, user_id: value ?? '' }))}><SelectTrigger id='assignment-employee'><SelectValue placeholder='Choose an employee' /></SelectTrigger><SelectContent><SelectGroup>{activeEmployees.map(employee => <SelectItem key={employee.id} value={String(employee.id)}>{employee.name} · {employee.employee_profile.job_title ?? employee.role}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>
              <Field><FieldLabel htmlFor='assignment-shift'>Shift</FieldLabel><Select required value={assignmentDraft.shift_id} onValueChange={value => setAssignmentDraft(current => ({ ...current, shift_id: value ?? '' }))}><SelectTrigger id='assignment-shift'><SelectValue placeholder='Choose a shift' /></SelectTrigger><SelectContent><SelectGroup>{shifts.filter(shift => shift.is_active).map(shift => <SelectItem key={shift.id} value={String(shift.id)}>{shift.name} · {shift.starts_at.slice(0, 5)}–{shift.ends_at.slice(0, 5)}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>
              <Field><FieldLabel htmlFor='assignment-date'>Date</FieldLabel><Input id='assignment-date' type='date' min={today()} required value={assignmentDraft.date} onChange={event => setAssignmentDraft(current => ({ ...current, date: event.target.value }))} /></Field>
              <Field><FieldLabel htmlFor='assignment-note'>Note (optional)</FieldLabel><Textarea id='assignment-note' maxLength={2000} value={assignmentDraft.note} onChange={event => setAssignmentDraft(current => ({ ...current, note: event.target.value }))} /></Field>
            </FieldGroup>
            <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setAssignmentDialogOpen(false)}>Cancel</Button><Button type='submit' disabled={busy || !activeEmployees.length || !shifts.some(shift => shift.is_active)}>{busy && <LoaderCircle className='animate-spin' data-icon='inline-start' />}Assign shift</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>
    </div>
  )
}

export default WorkforcePage
