// Third-party Imports
import { DownloadIcon, FileSpreadsheetIcon, FileTextIcon, PlusIcon, SearchIcon, UploadIcon } from 'lucide-react'

// Component Imports
import { Button } from '@/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuSeparator,
  DropdownMenuTrigger
} from '@/components/ui/dropdown-menu'
import { InputGroup, InputGroupAddon, InputGroupInput } from '@/components/ui/input-group'
import { Label } from '@/components/ui/label'

export interface UserTableToolbarProps {
  search: string
  onSearch: (search: string) => void
}

export function UserTableToolbar({ search, onSearch }: UserTableToolbarProps) {
  return (
    <div className='flex gap-4 p-6 max-sm:flex-col sm:items-center sm:justify-between'>
      <div className='w-full max-w-2xs'>
        <Label htmlFor='search-user' className='sr-only'>
          Search User
        </Label>
        <InputGroup>
          <InputGroupAddon>
            <SearchIcon />
          </InputGroupAddon>
          <InputGroupInput
            id='search-user'
            value={search}
            onChange={event => onSearch(event.target.value)}
            placeholder='Search user'
            type='text'
          />
        </InputGroup>
      </div>

      <div className='flex flex-wrap items-center gap-2 sm:justify-between'>
        <DropdownMenu>
          <DropdownMenuTrigger
            render={
              <Button className='bg-primary/10 text-primary hover:bg-primary/20 focus-visible:ring-primary/20 dark:focus-visible:ring-primary/40' />
            }
          >
            <UploadIcon />
            <span className='max-lg:hidden'>Export</span>
          </DropdownMenuTrigger>
          <DropdownMenuContent align='end' className='w-auto'>
            <DropdownMenuItem>
              <FileTextIcon className='size-4' />
              Export as CSV
            </DropdownMenuItem>
            <DropdownMenuItem>
              <FileSpreadsheetIcon className='size-4' />
              Export as Excel
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuItem>
              <FileTextIcon className='size-4' />
              Export as JSON
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>

        <Button variant='outline'>
          <DownloadIcon className='size-4' />
          <span className='max-lg:hidden'>Import</span>
        </Button>

        <Button>
          <PlusIcon />
          <span className='max-lg:hidden'>Add New User</span>
        </Button>
      </div>
    </div>
  )
}
