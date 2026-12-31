'use client'

// React Imports
import { useMemo, useState } from 'react'

// Third-party Imports
// Type Imports
import type { ProfileProjectDatatableProps, ProjectDatatable } from '@/types/pages/user-profile-types'

// Component Imports
import { Avatar, AvatarFallback, AvatarGroup, AvatarGroupCount, AvatarImage } from '@/components/ui/avatar'
import { Card } from '@/components/ui/card'
import {
  DropdownMenuGroup,
  DropdownMenuItem
} from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Progress } from '@/components/ui/progress'
import { DataTable } from '@/components/shared/data-table-shell'

// Data Imports
import { db } from '@/fake-db/pages/user-profile'

// Util Imports
import { cn } from '@/lib/utils'

const PAGE_SIZE = 5

const PROJECT_PROGRESS_COLORS = [
  '**:data-[slot=progress-indicator]:bg-chart-1',
  '**:data-[slot=progress-indicator]:bg-chart-2',
  '**:data-[slot=progress-indicator]:bg-chart-3',
  '**:data-[slot=progress-indicator]:bg-chart-5'
]

const PROJECT_LOGO_COLORS = [
  'bg-primary/10 text-primary',
  'bg-chart-1/10 text-chart-1',
  'bg-chart-2/10 text-chart-2',
  'bg-chart-3/10 text-chart-3'
]

const getProjectInitials = (name: string): string => {
  return name
    .split(' ')
    .map(word => word[0])
    .join('')
    .slice(0, 2)
    .toUpperCase()
}

const getProjectLogoColor = (id: string): string => {
  const hash = id.split('').reduce((sum, char) => sum + char.charCodeAt(0), 0)

  return PROJECT_LOGO_COLORS[hash % PROJECT_LOGO_COLORS.length]
}

const getProjectProgressColor = (id: string): string => {
  const hash = id.split('').reduce((sum, char) => sum + char.charCodeAt(0), 0)

  return PROJECT_PROGRESS_COLORS[hash % PROJECT_PROGRESS_COLORS.length]
}

function ProjectTeamAvatars({ project }: { project: ProjectDatatable }) {
  const visibleTeam = project.team.slice(0, 3)

  return (
    <AvatarGroup>
      {visibleTeam.map((member, index) => (
        <Avatar key={`${project.id}-team-${index}`} className='ring-background ring-2' size='sm'>
          {member.avatar ? <AvatarImage src={member.avatar} alt={member.initials} /> : null}
          <AvatarFallback className='text-[10px]'>{member.initials}</AvatarFallback>
        </Avatar>
      ))}
      {project.teamExtraCount ? <AvatarGroupCount>+{project.teamExtraCount}</AvatarGroupCount> : null}
    </AvatarGroup>
  )
}

const { projectDatatable } = db

function ProfileProjectDatatable({ className }: ProfileProjectDatatableProps) {
  const [search, setSearch] = useState('')
  const [currentPage, setCurrentPage] = useState(1)
  const [selectedIds, setSelectedIds] = useState<Set<string>>(new Set())

  const filteredProjects = useMemo(() => {
    const query = search.trim().toLowerCase()

    if (!query) {
      return projectDatatable
    }

    return projectDatatable.filter(project => project.name.toLowerCase().includes(query))
  }, [search])

  const totalProjects = filteredProjects.length
  const totalPages = Math.max(1, Math.ceil(totalProjects / PAGE_SIZE))
  const safeCurrentPage = Math.min(currentPage, totalPages)

  const paginatedProjects = useMemo(() => {
    const start = (safeCurrentPage - 1) * PAGE_SIZE

    return filteredProjects.slice(start, start + PAGE_SIZE)
  }, [filteredProjects, safeCurrentPage])

  const handleSearchChange = (value: string) => {
    setSearch(value)
    setCurrentPage(1)
  }

  return (
    <Card className={cn('w-full py-0', className)}>
      <DataTable
        data={paginatedProjects}
        columns={[
          {
            id: 'project',
            header: 'Project',
            cell: ({ row }) => (
              <div className='flex items-center gap-4'>
                <Avatar className='size-8 rounded-md after:border-none'>
                  {row.original.logo ? (
                    <>
                      <AvatarImage src={row.original.logo} alt={row.original.name} className='rounded-md object-cover dark:hidden' />
                      <AvatarImage src={row.original.logoDark} alt={row.original.name} className='hidden rounded-md object-cover dark:block' />
                    </>
                  ) : null}
                  <AvatarFallback className={cn('rounded-md text-xs', getProjectLogoColor(row.original.id))}>
                    {getProjectInitials(row.original.name)}
                  </AvatarFallback>
                </Avatar>
                <div className='flex flex-col gap-1'>
                  <span>{row.original.name}</span>
                  <span className='text-muted-foreground text-xs'>{row.original.type}</span>
                </div>
              </div>
            )
          },
          { accessorKey: 'leader', header: 'Leader', cell: ({ row }) => <span className='text-muted-foreground'>{row.original.leader}</span> },
          { id: 'team', header: 'Team', cell: ({ row }) => <ProjectTeamAvatars project={row.original} /> },
          {
            accessorKey: 'progress',
            header: 'Progress',
            cell: ({ row }) => (
              <div className='flex items-center gap-3'>
                <Progress value={row.original.progress} className={cn('w-40 *:data-[slot=progress-track]:h-1.5', getProjectProgressColor(row.original.id))} />
                <span className='text-muted-foreground'>{row.original.progress}%</span>
              </div>
            )
          }
        ]}
        tableOptions={{
          getRowId: project => project.id,
          manualPagination: true,
          pageCount: totalPages,
          state: {
            pagination: { pageIndex: safeCurrentPage - 1, pageSize: PAGE_SIZE },
            rowSelection: Object.fromEntries([...selectedIds].map(id => [id, true]))
          },
          onRowSelectionChange: updater => setSelectedIds(previous => {
            const current = Object.fromEntries([...previous].map(id => [id, true]))
            const next = typeof updater === 'function' ? updater(current) : updater

            return new Set(Object.entries(next).filter(([, selected]) => selected).map(([id]) => id))
          })
        }}
        toolbarContent={
          <div className='flex min-w-0 flex-wrap items-center gap-3'>
            <span className='text-base font-medium'>Projects List</span>
            <Label htmlFor='search-profile-projects' className='sr-only'>Search projects</Label>
            <Input
              id='search-profile-projects'
              value={search}
              onChange={event => handleSearchChange(event.target.value)}
              placeholder='Search project'
              type='text'
              className='w-56'
            />
          </div>
        }
        pagination={{
          pageIndex: safeCurrentPage - 1,
          pageCount: totalPages,
          pageSize: PAGE_SIZE,
          rowCount: totalProjects,
          onPageChange: pageIndex => setCurrentPage(pageIndex + 1)
        }}
        renderRowActions={() => (
          <DropdownMenuGroup>
            <DropdownMenuItem>Details</DropdownMenuItem>
            <DropdownMenuItem>Archive</DropdownMenuItem>
            <DropdownMenuItem variant='destructive'>Delete</DropdownMenuItem>
          </DropdownMenuGroup>
        )}
        enableRowSelection
        emptyState='No projects found.'
        tableClassName='min-w-[760px]'
      />
    </Card>
  )
}

export default ProfileProjectDatatable
