'use client'

// Component Imports
import { Card } from '@/components/ui/card'
import { UserTable } from './user-table'
import { UserTableFilters } from './user-table-filters'
import { UserTableToolbar } from './user-table-toolbar'

// Hook Imports
import { useUserApp } from '@/hooks/use-user-app'

const UserListApp = () => {
  const {
    filters,
    paginatedUsers,
    totalPages,
    totalFilteredCount,
    rowsPerPage,
    currentPage,
    sorting,
    handleFilterChange,
    handleSearchChange,
    handleRowsPerPageChange,
    handlePageChange,
    handleSortingChange
  } = useUserApp()

  return (
    <div className='flex flex-col gap-3 lg:gap-6'>
      <Card className='py-0 shadow-none'>
        <div className='w-full'>
          <div className='border-b'>
            <UserTableFilters filters={filters} onFilterChange={handleFilterChange} />
            <UserTable
              paginatedUsers={paginatedUsers}
              totalPages={totalPages}
              totalRows={totalFilteredCount}
              currentPage={currentPage}
              rowsPerPage={rowsPerPage}
              sorting={sorting}
              onSortingChange={handleSortingChange}
              onPageChange={handlePageChange}
              onRowsPerPageChange={handleRowsPerPageChange}
              toolbarContent={
                <UserTableToolbar search={filters.search} onSearch={handleSearchChange} />
              }
            />
          </div>
        </div>
      </Card>
    </div>
  )
}

export default UserListApp
