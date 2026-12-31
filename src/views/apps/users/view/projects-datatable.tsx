'use client'

// React Imports
import { useState } from 'react'

// Third-party Imports
// Type Imports
import type { UserProject } from '@/types/apps/user-types'

// Component Imports
import { Avatar, AvatarFallback, AvatarGroup, AvatarGroupCount, AvatarImage } from '@/components/ui/avatar'
import {
  DropdownMenuGroup,
  DropdownMenuItem
} from '@/components/ui/dropdown-menu'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Progress } from '@/components/ui/progress'
import { DataTable } from '@/components/shared/data-table-shell'

// Util Imports
import { cn } from '@/lib/utils'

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

function ProjectTeamAvatars({ project }: { project: UserProject }) {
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

export interface ProjectsDatatableProps {
  search: string
  projects: UserProject[]
  totalProjects: number
  showingFrom: number
  showingTo: number
  currentPage: number
  totalPages: number
  pages: number[]
  showLeftEllipsis: boolean
  showRightEllipsis: boolean
  onSearchChange: (value: string) => void
  onPageChange: (page: number) => void
}

export function ProjectsDatatable({
  search,
  projects,
  totalProjects,
  currentPage,
  totalPages,
  onSearchChange,
  onPageChange
}: ProjectsDatatableProps) {
  const [selectedIds, setSelectedIds] = useState<Set<string>>(new Set())

  const handleSearchChange = (value: string) => {
    setSelectedIds(new Set())
    onSearchChange(value)
  }

  const handlePageChange = (page: number) => {
    setSelectedIds(new Set())
    onPageChange(page)
  }

  return (
    <div className='w-full'>
      <DataTable
        data={projects}
        columns={[
          {
            id: 'project',
            header: 'Project',
            cell: ({ row }) => (
              <div className='flex items-center gap-4'>
                <Avatar className='size-8 rounded-md after:border-none'>
                  {row.original.logo ? <AvatarImage src={row.original.logo} alt={row.original.name} className='rounded-md object-cover' /> : null}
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
          state: { pagination: { pageIndex: currentPage - 1, pageSize: 5 }, rowSelection: Object.fromEntries([...selectedIds].map(id => [id, true])) },
          onRowSelectionChange: updater => setSelectedIds(previous => {
            const current = Object.fromEntries([...previous].map(id => [id, true]))
            const next = typeof updater === 'function' ? updater(current) : updater

            return new Set(Object.entries(next).filter(([, selected]) => selected).map(([id]) => id))
          })
        }}
        toolbarContent={
          <div className='flex min-w-0 flex-wrap items-center gap-3'>
            <span className='text-base font-medium'>Projects List</span>
            <Label htmlFor='search-projects' className='sr-only'>Search projects</Label>
            <Input
              id='search-projects'
              value={search}
              onChange={event => handleSearchChange(event.target.value)}
              placeholder='Search project'
              type='text'
              className='w-56'
            />
          </div>
        }
        pagination={{
          pageIndex: currentPage - 1,
          pageCount: totalPages,
          pageSize: 5,
          rowCount: totalProjects,
          onPageChange: pageIndex => handlePageChange(pageIndex + 1)
        }}
        renderRowActions={() => (
          <DropdownMenuGroup>
            <DropdownMenuItem>View</DropdownMenuItem>
            <DropdownMenuItem>Edit</DropdownMenuItem>
          </DropdownMenuGroup>
        )}
        enableRowSelection
        emptyState='No projects found.'
        tableClassName='min-w-[760px]'
      />
    </div>
  )
}
