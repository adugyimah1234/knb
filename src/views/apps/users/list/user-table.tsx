'use client'

// Third-party Imports
import type { PaginationState, SortingState, Updater } from '@tanstack/react-table'
import { getCoreRowModel, useReactTable } from '@tanstack/react-table'

// Type Imports
import type { AppUser, UserSorting } from '@/types/apps/user-types'

// Component Imports
import { DataTableShell, type DataTableShellProps } from '@/components/shared/data-table-shell'
import { userTableColumns } from './user-table-columns'

export interface UserTableProps {
  paginatedUsers: AppUser[]
  totalPages: number
  totalRows: number
  currentPage: number
  rowsPerPage: number
  sorting: UserSorting | null
  onSortingChange: (sorting: UserSorting | null) => void
  onPageChange: (page: number) => void
  onRowsPerPageChange: (rowsPerPage: number) => void
  toolbarContent?: DataTableShellProps<AppUser>['toolbarContent']
}

export function UserTable({
  paginatedUsers,
  totalPages,
  totalRows,
  currentPage,
  rowsPerPage,
  sorting,
  onSortingChange,
  onPageChange,
  onRowsPerPageChange,
  toolbarContent
}: UserTableProps) {
  const sortingState: SortingState = sorting ? [sorting] : []
  const paginationState: PaginationState = { pageIndex: currentPage - 1, pageSize: rowsPerPage }

  const handleSortingChange = (updater: Updater<SortingState>) => {
    const nextSorting = typeof updater === 'function' ? updater(sortingState) : updater

    if (nextSorting.length === 0) {
      onSortingChange(null)

      return
    }

    onSortingChange({
      id: nextSorting[0].id as UserSorting['id'],
      desc: nextSorting[0].desc
    })
  }

  const handlePaginationChange = (updater: Updater<PaginationState>) => {
    const nextPagination = typeof updater === 'function' ? updater(paginationState) : updater

    if (nextPagination.pageSize !== rowsPerPage) onRowsPerPageChange(nextPagination.pageSize)
    if (nextPagination.pageIndex !== currentPage - 1) onPageChange(nextPagination.pageIndex + 1)
  }

  // eslint-disable-next-line react-hooks/incompatible-library
  const table = useReactTable({
    data: paginatedUsers,
    columns: userTableColumns,
    manualPagination: true,
    manualFiltering: true,
    manualSorting: true,
    pageCount: totalPages,
    onPaginationChange: handlePaginationChange,
    getCoreRowModel: getCoreRowModel(),
    getRowId: row => row.id,
    enableRowSelection: false,
    enableSortingRemoval: false,
    state: {
      sorting: sortingState,
      pagination: paginationState
    },
    onSortingChange: handleSortingChange
  })

  return (
    <DataTableShell
      table={table}
      enableRowSelection={false}
      toolbarContent={toolbarContent}
      rowCount={totalRows}
      pagination={{
        pageIndex: currentPage - 1,
        pageCount: totalPages,
        pageSize: rowsPerPage,
        rowCount: totalRows,
        onPageChange: pageIndex => onPageChange(pageIndex + 1),
        onPageSizeChange: onRowsPerPageChange
      }}
      pageSizeOptions={[10, 25, 50, 100]}
    />
  )
}
