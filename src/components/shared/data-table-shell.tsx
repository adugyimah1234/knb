'use client'

import { useMemo, useState, type ReactNode } from 'react'

import {
  closestCenter,
  DndContext,
  KeyboardSensor,
  PointerSensor,
  useSensor,
  useSensors,
  type DragEndEvent
} from '@dnd-kit/core'
import { arrayMove, SortableContext, sortableKeyboardCoordinates, useSortable, verticalListSortingStrategy } from '@dnd-kit/sortable'
import { CSS } from '@dnd-kit/utilities'
import {
  flexRender,
  getCoreRowModel,
  getPaginationRowModel,
  getSortedRowModel,
  useReactTable,
  type Cell,
  type ColumnDef,
  type Header,
  type Row,
  type Table as TanstackTable,
  type TableOptions
} from '@tanstack/react-table'
import {
  ArrowDown,
  ArrowUp,
  ArrowUpDown,
  Check,
  ChevronsLeft,
  ChevronsRight,
  GripVertical,
  LoaderCircle,
  MoreHorizontal
} from 'lucide-react'

import { Button } from '@/components/ui/button'
import { Badge } from '@/components/ui/badge'
import { Checkbox } from '@/components/ui/checkbox'
import {
  DropdownMenu,
  DropdownMenuCheckboxItem,
  DropdownMenuContent,
  DropdownMenuTrigger
} from '@/components/ui/dropdown-menu'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { cn } from '@/lib/utils'

export type DataTableView = {
  id: string
  label: string
  count?: number
}

export type DataTableAction = {
  label: string
  onClick: () => void
  icon?: ReactNode
  disabled?: boolean
}

export type DataTablePagination = {
  pageIndex: number
  pageCount: number
  pageSize: number
  rowCount: number
  onPageChange: (pageIndex: number) => void
  onPageSizeChange?: (pageSize: number) => void
}

export type DataTableShellProps<TData> = {
  table: TanstackTable<TData>
  views?: DataTableView[]
  activeView?: string
  onViewChange?: (viewId: string) => void
  toolbarContent?: ReactNode
  toolbarActions?: ReactNode
  primaryAction?: DataTableAction
  loading?: boolean
  emptyState?: ReactNode
  rowCount?: number
  pagination?: DataTablePagination
  enableRowSelection?: boolean
  renderRowActions?: (row: Row<TData>) => ReactNode
  rowReorder?: {
    getLabel: (row: TData) => string
    onReorder: (rows: TData[]) => void
  }
  renderHeaderActions?: (header: Header<TData, unknown>) => ReactNode
  getHeaderCellProps?: (header: Header<TData, unknown>) => React.ComponentProps<'th'>
  getBodyCellProps?: (cell: Cell<TData, unknown>) => React.ComponentProps<'td'>
  pageSizeOptions?: number[]
  className?: string
  tableClassName?: string
}

export type DataTableProps<TData> = Omit<DataTableShellProps<TData>, 'table'> & {
  data: TData[]
  columns: ColumnDef<TData, unknown>[]
  tableOptions?: Partial<Omit<TableOptions<TData>, 'data' | 'columns' | 'getCoreRowModel'>>
}

export function DataTable<TData>({ data, columns, tableOptions, ...shellProps }: DataTableProps<TData>) {
  const table = useReactTable({
    getCoreRowModel: getCoreRowModel(),
    getSortedRowModel: getSortedRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    ...tableOptions,
    data,
    columns
  })

  return <DataTableShell table={table} {...shellProps} />
}

function SortableRow<TData>({
  row,
  rowLabel,
  enableRowSelection,
  renderRowActions,
  getBodyCellProps
}: {
  row: Row<TData>
  rowLabel: string
  enableRowSelection: boolean
  renderRowActions?: (row: Row<TData>) => ReactNode
  getBodyCellProps?: (cell: Cell<TData, unknown>) => React.ComponentProps<'td'>
}) {
  const { attributes, listeners, setNodeRef, transform, transition, isDragging } = useSortable({ id: row.id })

  return (
    <TableRow
      ref={setNodeRef}
      style={{
        transform: CSS.Transform.toString(transform),
        transition,
        opacity: isDragging ? 0.6 : undefined
      }}
      data-state={row.getIsSelected() ? 'selected' : undefined}
      className='h-14'
    >
      <TableCell className='w-10 px-2'>
        <Button
          type='button'
          variant='ghost'
          size='icon-xs'
          className='cursor-grab text-muted-foreground active:cursor-grabbing'
          aria-label={`Reorder ${rowLabel}`}
          {...attributes}
          {...listeners}
        >
          <GripVertical aria-hidden='true' />
        </Button>
      </TableCell>
      {enableRowSelection && (
        <TableCell className='w-10 px-2'>
          {row.getCanSelect() && (
            <Checkbox
              checked={row.getIsSelected()}
              onCheckedChange={value => row.toggleSelected(value === true)}
              aria-label={`Select row ${row.index + 1}`}
            />
          )}
        </TableCell>
      )}
      {row.getVisibleCells().map(cell => {
        const customProps = getBodyCellProps?.(cell)

        return (
          <TableCell key={cell.id} {...customProps} className={cn('px-3 py-3', customProps?.className)}>
            {flexRender(cell.column.columnDef.cell, cell.getContext())}
          </TableCell>
        )
      })}
      {renderRowActions && (
        <TableCell className='w-12 px-2 text-right'>
          <DropdownMenu>
            <DropdownMenuTrigger
              render={
                <Button type='button' variant='ghost' size='icon-sm' aria-label='Open menu'>
                  <MoreHorizontal aria-hidden='true' />
                </Button>
              }
            />
            <DropdownMenuContent align='end'>{renderRowActions(row)}</DropdownMenuContent>
          </DropdownMenu>
        </TableCell>
      )}
    </TableRow>
  )
}

export function DataTableStatusBadge({
  status,
  label
}: {
  status: 'in-progress' | 'done' | 'neutral'
  label: string
}) {
  if (status === 'in-progress') {
    return (
      <Badge variant='outline' className='gap-1.5 font-normal'>
        <LoaderCircle className='size-3.5 animate-spin' aria-hidden='true' />
        {label}
      </Badge>
    )
  }

  if (status === 'done') {
    return (
      <Badge className='gap-1.5 border-emerald-700/15 bg-emerald-700/10 text-emerald-800 dark:border-emerald-300/20 dark:bg-emerald-300/10 dark:text-emerald-300'>
        <Check className='size-3.5' aria-hidden='true' />
        {label}
      </Badge>
    )
  }

  return <Badge variant='secondary'>{label}</Badge>
}

export function DataTableShell<TData>({
  table,
  views,
  activeView,
  onViewChange,
  toolbarContent,
  toolbarActions,
  primaryAction,
  loading = false,
  emptyState = 'No results.',
  rowCount,
  pagination,
  enableRowSelection = table.options.enableRowSelection !== false,
  renderRowActions,
  rowReorder,
  renderHeaderActions,
  getHeaderCellProps,
  getBodyCellProps,
  pageSizeOptions = [10, 20, 30, 40, 50],
  className,
  tableClassName
}: DataTableShellProps<TData>) {
  const [announcement, setAnnouncement] = useState('')

  const sensors = useSensors(
    useSensor(PointerSensor, { activationConstraint: { distance: 6 } }),
    useSensor(KeyboardSensor, { coordinateGetter: sortableKeyboardCoordinates })
  )

  const rows = table.getRowModel().rows
  const sortableIds = useMemo(() => rows.map(row => row.id), [rows])
  const selectedCount = Object.values(table.getState().rowSelection ?? {}).filter(Boolean).length
  const totalRows = rowCount ?? pagination?.rowCount ?? table.getFilteredRowModel().rows.length
  const pageCount = Math.max(pagination?.pageCount ?? table.getPageCount(), 1)
  const pageIndex = pagination?.pageIndex ?? table.getState().pagination.pageIndex
  const pageSize = pagination?.pageSize ?? table.getState().pagination.pageSize
  const pageSizes = Array.from(new Set([...pageSizeOptions, pageSize])).sort((left, right) => left - right)
  const canGoPrevious = !loading && (pagination ? pageIndex > 0 : table.getCanPreviousPage())
  const canGoNext = !loading && (pagination ? pageIndex < pageCount - 1 : table.getCanNextPage())

  const goToPage = (nextPage: number) => {
    if (pagination) {
      pagination.onPageChange(nextPage)
    } else {
      table.setPageIndex(nextPage)
    }
  }

  const setPageSize = (nextPageSize: number) => {
    if (pagination?.onPageSizeChange) {
      pagination.onPageSizeChange(nextPageSize)
    } else {
      table.setPageSize(nextPageSize)
    }
  }

  const handleDragEnd = (event: DragEndEvent) => {
    const { active, over } = event

    if (!rowReorder || !over || active.id === over.id) return

    const oldIndex = rows.findIndex(row => row.id === active.id)
    const newIndex = rows.findIndex(row => row.id === over.id)

    if (oldIndex < 0 || newIndex < 0) return

    const reordered = arrayMove(rows.map(row => row.original), oldIndex, newIndex)

    rowReorder.onReorder(reordered)
    setAnnouncement(
      `Moved ${rowReorder.getLabel(rows[oldIndex].original)} to position ${newIndex + 1} of ${rows.length}.`
    )
  }

  const tableContent = (
    <Table className={tableClassName}>
      <TableHeader className='[&_tr]:border-b-0 [&_th:first-child]:rounded-l-md [&_th:last-child]:rounded-r-md'>
        {table.getHeaderGroups().map(headerGroup => (
          <TableRow key={headerGroup.id} className='h-11 bg-muted/50 hover:bg-muted/50'>
            {rowReorder && <TableHead className='w-10 px-2' aria-label='Reorder rows' />}
            {enableRowSelection && (
              <TableHead className='w-10 px-2'>
                <Checkbox
                  checked={table.getIsAllPageRowsSelected()}
                  indeterminate={table.getIsSomePageRowsSelected()}
                  onCheckedChange={value => table.toggleAllPageRowsSelected(value === true)}
                  aria-label='Select all rows on this page'
                />
              </TableHead>
            )}
            {headerGroup.headers.map(header => {
              const customProps = getHeaderCellProps?.(header)

              const label =
                typeof header.column.columnDef.header === 'string'
                  ? header.column.columnDef.header
                  : header.column.id

              const sortDirection = header.column.getIsSorted()

              return (
                <TableHead
                  key={header.id}
                  {...customProps}
                  aria-sort={sortDirection === 'asc' ? 'ascending' : sortDirection === 'desc' ? 'descending' : 'none'}
                  className={cn('px-3 text-xs font-medium text-muted-foreground', customProps?.className)}
                >
                  {header.isPlaceholder ? null : (
                    <div className='flex items-center justify-between gap-2'>
                      <div className='min-w-0 flex-1'>{flexRender(header.column.columnDef.header, header.getContext())}</div>
                      {header.column.getCanSort() && (
                        <Button
                          type='button'
                          variant='ghost'
                          size='icon-xs'
                          className='text-muted-foreground'
                          aria-label={`Sort by ${label}`}
                          onClick={header.column.getToggleSortingHandler()}
                        >
                          {header.column.getIsSorted() === 'asc' ? (
                            <ArrowUp aria-hidden='true' />
                          ) : header.column.getIsSorted() === 'desc' ? (
                            <ArrowDown aria-hidden='true' />
                          ) : (
                            <ArrowUpDown aria-hidden='true' />
                          )}
                        </Button>
                      )}
                      {renderHeaderActions?.(header)}
                    </div>
                  )}
                </TableHead>
              )
            })}
            {renderRowActions && <TableHead className='w-12 px-2' />}
          </TableRow>
        ))}
      </TableHeader>
      <TableBody>
        {loading ? (
          <TableRow>
            <TableCell
              colSpan={table.getVisibleLeafColumns().length + Number(enableRowSelection) + Number(!!rowReorder) + Number(!!renderRowActions)}
              className='h-24 text-center text-muted-foreground'
            >
              Loading…
            </TableCell>
          </TableRow>
        ) : rows.length ? (
          rows.map(row =>
            rowReorder ? (
              <SortableRow
                key={row.id}
                row={row}
                rowLabel={rowReorder.getLabel(row.original)}
                enableRowSelection={enableRowSelection}
                renderRowActions={renderRowActions}
                getBodyCellProps={getBodyCellProps}
              />
            ) : (
              <TableRow key={row.id} data-state={row.getIsSelected() ? 'selected' : undefined} className='h-14'>
                {enableRowSelection && (
                  <TableCell className='w-10 px-2'>
                    {row.getCanSelect() && (
                      <Checkbox
                        checked={row.getIsSelected()}
                        onCheckedChange={value => row.toggleSelected(value === true)}
                        aria-label={`Select row ${row.index + 1}`}
                      />
                    )}
                  </TableCell>
                )}
                {row.getVisibleCells().map(cell => {
                  const customProps = getBodyCellProps?.(cell)

                  return (
                    <TableCell
                      key={cell.id}
                      {...customProps}
                      className={cn('px-3 py-3', customProps?.className)}
                    >
                      {flexRender(cell.column.columnDef.cell, cell.getContext())}
                    </TableCell>
                  )
                })}
                {renderRowActions && (
                  <TableCell className='w-12 px-2 text-right'>
                    <DropdownMenu>
                      <DropdownMenuTrigger
                        render={
                          <Button type='button' variant='ghost' size='icon-sm' aria-label='Open menu'>
                            <MoreHorizontal aria-hidden='true' />
                          </Button>
                        }
                      />
                      <DropdownMenuContent align='end'>{renderRowActions(row)}</DropdownMenuContent>
                    </DropdownMenu>
                  </TableCell>
                )}
              </TableRow>
            )
          )
        ) : (
          <TableRow>
            <TableCell
              colSpan={table.getVisibleLeafColumns().length + Number(enableRowSelection) + Number(!!rowReorder) + Number(!!renderRowActions)}
              className='h-24 text-center text-muted-foreground'
            >
              {emptyState}
            </TableCell>
          </TableRow>
        )}
      </TableBody>
    </Table>
  )

  return (
    <section className={className} aria-label='Data table'>
      <div className='mb-3 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between'>
        <div className='flex min-w-0 flex-wrap items-center gap-2'>
          {views?.length ? (
            <div className='flex flex-wrap items-center gap-1 rounded-lg bg-muted/60 p-1' role='group' aria-label='Table views'>
              {views.map(view => {
                const isActive = view.id === activeView

                return (
                  <Button
                    key={view.id}
                    type='button'
                    aria-pressed={isActive}
                    variant='ghost'
                    size='sm'
                    className={isActive ? 'bg-background text-foreground shadow-xs hover:bg-background' : 'text-muted-foreground'}
                    onClick={() => onViewChange?.(view.id)}
                    disabled={!onViewChange}
                  >
                    {view.label}
                    {view.count !== undefined && (
                      <span className='ml-1 rounded-full bg-muted px-1.5 py-0.5 text-[11px] tabular-nums text-muted-foreground'>
                        {view.count}
                      </span>
                    )}
                  </Button>
                )
              })}
            </div>
          ) : null}
          {toolbarContent}
        </div>
        <div className='flex flex-wrap items-center gap-2 sm:justify-end'>
          {toolbarActions}
          <DropdownMenu>
            <DropdownMenuTrigger
              render={
                <Button type='button' variant='outline' size='sm'>
                  Customize columns
                </Button>
              }
            />
            <DropdownMenuContent align='end' className='min-w-48'>
              {table.getAllLeafColumns().filter(column => column.getCanHide()).length ? (
                table
                  .getAllLeafColumns()
                  .filter(column => column.getCanHide())
                  .map(column => (
                    <DropdownMenuCheckboxItem
                      key={column.id}
                      checked={column.getIsVisible()}
                      onCheckedChange={value => column.toggleVisibility(value === true)}
                    >
                      {typeof column.columnDef.header === 'string' ? column.columnDef.header : column.id}
                    </DropdownMenuCheckboxItem>
                  ))
              ) : (
                <div className='px-2 py-1.5 text-sm text-muted-foreground'>No configurable columns</div>
              )}
            </DropdownMenuContent>
          </DropdownMenu>
          {primaryAction && (
            <Button type='button' size='sm' onClick={primaryAction.onClick} disabled={primaryAction.disabled}>
              {primaryAction.icon}
              {primaryAction.label}
            </Button>
          )}
        </div>
      </div>

      <div className='overflow-hidden rounded-lg border'>
        {rowReorder ? (
          <DndContext sensors={sensors} collisionDetection={closestCenter} onDragEnd={handleDragEnd}>
            <SortableContext items={sortableIds} strategy={verticalListSortingStrategy}>
              {tableContent}
            </SortableContext>
          </DndContext>
        ) : (
          tableContent
        )}
      </div>
      <div className='flex flex-col gap-3 border-t py-3 text-sm sm:flex-row sm:items-center sm:justify-between'>
        <div className='text-muted-foreground' aria-live='polite'>
          {selectedCount} of {totalRows} row(s) selected
        </div>
        <div className='flex flex-wrap items-center justify-between gap-4 sm:justify-end'>
          <div className='flex items-center gap-2 text-muted-foreground'>
            <span>Rows per page</span>
            <Select value={String(pageSize)} onValueChange={value => setPageSize(Number(value))}>
              <SelectTrigger
                className='h-8 w-[72px]'
                aria-label='Rows per page'
                disabled={loading || (!!pagination && !pagination.onPageSizeChange)}
              >
                <SelectValue />
              </SelectTrigger>
              <SelectContent align='end'>
                {pageSizes.map(size => (
                  <SelectItem key={size} value={String(size)}>
                    {size}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </div>
          <div className='min-w-24 text-center tabular-nums text-muted-foreground'>
            Page {pageIndex + 1} of {pageCount}
          </div>
          <div className='flex items-center gap-1'>
            <Button
              type='button'
              variant='outline'
              size='icon-sm'
              aria-label='Go to first page'
              onClick={() => goToPage(0)}
              disabled={!canGoPrevious}
            >
              <ChevronsLeft aria-hidden='true' />
            </Button>
            <Button
              type='button'
              variant='outline'
              size='icon-sm'
              aria-label='Go to previous page'
              onClick={() => goToPage(pageIndex - 1)}
              disabled={!canGoPrevious}
            >
              <ArrowUp className='-rotate-90' aria-hidden='true' />
            </Button>
            <Button
              type='button'
              variant='outline'
              size='icon-sm'
              aria-label='Go to next page'
              onClick={() => goToPage(pageIndex + 1)}
              disabled={!canGoNext}
            >
              <ArrowDown className='-rotate-90' aria-hidden='true' />
            </Button>
            <Button
              type='button'
              variant='outline'
              size='icon-sm'
              aria-label='Go to last page'
              onClick={() => goToPage(pageCount - 1)}
              disabled={!canGoNext}
            >
              <ChevronsRight aria-hidden='true' />
            </Button>
          </div>
        </div>
      </div>
      <div className='sr-only' aria-live='polite' aria-atomic='true'>
        {announcement}
      </div>
    </section>
  )
}

export function InlineNumberEditor({
  value,
  onCommit,
  ariaLabel,
  min,
  max,
  step = 'any',
  disabled = false
}: {
  value: number | string
  onCommit: (value: number) => void
  ariaLabel: string
  min?: number
  max?: number
  step?: number | 'any'
  disabled?: boolean
}) {
  const [draft, setDraft] = useState({ sourceValue: value, text: String(value) })
  const inputValue = Object.is(draft.sourceValue, value) ? draft.text : String(value)

  const commit = () => {
    const nextValue = Number(inputValue)

    if (inputValue.trim() && Number.isFinite(nextValue) && nextValue !== Number(value)) {
      onCommit(nextValue)
    } else {
      setDraft({ sourceValue: value, text: String(value) })
    }
  }

  return (
    <Input
      aria-label={ariaLabel}
      type='number'
      min={min}
      max={max}
      step={step}
      value={inputValue}
      disabled={disabled}
      onChange={event => setDraft({ sourceValue: value, text: event.target.value })}
      onBlur={commit}
      onKeyDown={event => {
        if (event.key === 'Enter') event.currentTarget.blur()

        if (event.key === 'Escape') {
          setDraft({ sourceValue: value, text: String(value) })
          event.currentTarget.blur()
        }
      }}
      className='h-8 border-transparent bg-transparent text-right tabular-nums shadow-none hover:bg-muted/50 focus-visible:border-input focus-visible:bg-background focus-visible:ring-0'
    />
  )
}

export function InlineSelectEditor({
  value,
  options,
  onValueChange,
  ariaLabel,
  disabled = false
}: {
  value: string
  options: { value: string; label: string; icon?: ReactNode }[]
  onValueChange: (value: string) => void
  ariaLabel: string
  disabled?: boolean
}) {
  return (
    <Select value={value} onValueChange={nextValue => nextValue && onValueChange(nextValue)} disabled={disabled}>
      <SelectTrigger
        aria-label={ariaLabel}
        className='h-8 w-full border-transparent bg-transparent shadow-none hover:bg-muted/50 focus-visible:bg-background'
      >
        <SelectValue />
      </SelectTrigger>
      <SelectContent>
        {options.map(option => (
          <SelectItem key={option.value} value={option.value}>
            {option.icon}
            {option.label}
          </SelectItem>
        ))}
      </SelectContent>
    </Select>
  )
}
