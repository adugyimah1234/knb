'use client'

import { useCallback, useEffect, useMemo, useState } from 'react'

import { Check, FileImage, LoaderCircle, Search, Upload, X } from 'lucide-react'
import { getCoreRowModel, getPaginationRowModel, useReactTable, type ColumnDef } from '@tanstack/react-table'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { getAllProducts, uploadProductMedia, type CatalogProduct } from '@/lib/catalog-inventory-api'

type ImageRow = {
  id: string
  file: File
  productId: string
  matchedBy: 'sku' | 'barcode' | 'manual' | null
  status: 'pending' | 'uploaded' | 'failed'
  error?: string
}

const MAX_FILES = 100
const MAX_FILE_BYTES = 10 * 1024 * 1024
const allowedExtensions = /\.(jpe?g|png|webp|avif)$/i

const normalized = (value: string) => value.trim().toLocaleLowerCase()

const BulkProductImageUpload = ({
  open,
  onOpenChange,
  onComplete,
}: {
  open: boolean
  onOpenChange: (open: boolean) => void
  onComplete: () => void
}) => {
  const [products, setProducts] = useState<CatalogProduct[]>([])
  const [rows, setRows] = useState<ImageRow[]>([])
  const [productSearch, setProductSearch] = useState('')
  const [productsLoaded, setProductsLoaded] = useState(false)
  const [loadAttempt, setLoadAttempt] = useState(0)
  const [uploading, setUploading] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [loadError, setLoadError] = useState<string | null>(null)

  useEffect(() => {
    if (!open || productsLoaded) return

    let active = true

    getAllProducts(false)
      .then(records => {
        if (active) {
          setProducts(records)
          setProductsLoaded(true)
        }
      })
      .catch(cause => {
        if (active) setLoadError(cause instanceof Error ? cause.message : 'Product list could not be loaded.')
      })

    return () => {
      active = false
    }
  }, [loadAttempt, open, productsLoaded])

  const productById = useMemo(() => new Map(products.map(product => [String(product.id), product])), [products])
  const loadingProducts = open && !productsLoaded && !loadError

  const filteredProducts = useMemo(() => {
    const term = normalized(productSearch)

    if (term.length < 2) return []

    return products
      .filter(product => `${product.name} ${product.sku} ${product.barcode ?? ''}`.toLocaleLowerCase().includes(term))
      .slice(0, 100)
  }, [productSearch, products])

  const updateProduct = useCallback((rowId: string, value: string) => {
    setRows(current => current.map(row => row.id === rowId
      ? { ...row, productId: value === 'unmatched' ? '' : value, matchedBy: value === 'unmatched' ? null : 'manual', error: undefined }
      : row))
  }, [])

  const readyCount = rows.filter(row => row.productId && row.status !== 'uploaded').length
  const uploadedCount = rows.filter(row => row.status === 'uploaded').length

  const columns = useMemo<ColumnDef<ImageRow>[]>(() => [
    {
      accessorKey: 'file.name',
      header: 'Image file',
      cell: ({ row }) => (
        <div className='flex min-w-0 flex-col gap-1'>
          <span className='truncate font-medium'>{row.original.file.name}</span>
          <span className='text-xs text-muted-foreground'>{(row.original.file.size / 1024 / 1024).toFixed(2)} MB</span>
        </div>
      )
    },
    {
      id: 'product',
      header: 'Matched product',
      cell: ({ row }) => {
        const imageRow = row.original
        const product = productById.get(imageRow.productId)

        return product ? (
          <div className='flex min-w-0 flex-col gap-1'>
            <span className='truncate'>{product.name}</span>
            <span className='font-mono text-xs text-muted-foreground'>{product.sku}</span>
          </div>
        ) : (
          <Select
            value='unmatched'
            onValueChange={value => updateProduct(imageRow.id, value ?? 'unmatched')}
            disabled={uploading || imageRow.status === 'uploaded'}
          >
            <SelectTrigger aria-label={`Match ${imageRow.file.name} to a product`}><SelectValue placeholder='No matching product' /></SelectTrigger>
            <SelectContent>
              <SelectGroup>
                <SelectItem value='unmatched'>Leave unmatched</SelectItem>
                {filteredProducts.map(item => (
                  <SelectItem key={item.id} value={String(item.id)}>{item.name} · {item.sku}</SelectItem>
                ))}
              </SelectGroup>
            </SelectContent>
          </Select>
        )
      }
    },
    {
      accessorKey: 'matchedBy',
      header: 'Match',
      cell: ({ row }) => {
        const { matchedBy } = row.original

        return matchedBy === 'sku' ? <Badge variant='secondary'>SKU</Badge>
          : matchedBy === 'barcode' ? <Badge variant='secondary'>Barcode</Badge>
            : matchedBy === 'manual' ? <Badge variant='outline'>Manual</Badge>
              : <span className='text-xs text-muted-foreground'>{productSearch.length < 2 ? 'Search to match' : 'No match yet'}</span>
      }
    },
    {
      accessorKey: 'status',
      header: 'Status',
      cell: ({ row }) => {
        const imageRow = row.original
        const product = productById.get(imageRow.productId)

        return imageRow.status === 'uploaded' ? <Badge><Check data-icon='inline-start' /> Uploaded</Badge>
          : imageRow.status === 'failed' ? <span className='text-xs text-destructive' title={imageRow.error}>Failed</span>
            : product ? <span className='text-xs text-muted-foreground'>Ready</span> : <span className='text-xs text-muted-foreground'>Skipped</span>
      }
    },
    {
      id: 'actions',
      header: '',
      enableHiding: false,
      cell: ({ row }) => (
        <Button
          type='button'
          variant='ghost'
          size='icon'
          aria-label={`Remove ${row.original.file.name}`}
          disabled={uploading || row.original.status === 'uploaded'}
          onClick={() => setRows(current => current.filter(item => item.id !== row.original.id))}
        >
          <X />
        </Button>
      )
    }
  ], [filteredProducts, productById, productSearch.length, updateProduct, uploading])

  const table = useReactTable({
    data: rows,
    columns,
    getRowId: row => row.id,
    getCoreRowModel: getCoreRowModel(),
    getPaginationRowModel: getPaginationRowModel(),
    initialState: { pagination: { pageSize: 10 } }
  })

  const addFiles = (selectedFiles: File[]) => {
    setError(null)
    const accepted = selectedFiles.slice(0, Math.max(0, MAX_FILES - rows.length))
    const rejected = selectedFiles.length - accepted.length
    const nextRows: ImageRow[] = []

    for (const file of accepted) {
      if (!allowedExtensions.test(file.name) || file.size > MAX_FILE_BYTES) {
        nextRows.push({
          id: `${file.name}-${file.lastModified}-${Math.random()}`,
          file,
          productId: '',
          matchedBy: null,
          status: 'failed',
          error: !allowedExtensions.test(file.name) ? 'Unsupported image type.' : 'File is larger than 10 MB.',
        })
        continue
      }

      const stem = file.name.replace(/\.[^.]+$/, '')
      const exact = products.find(product => normalized(product.sku) === normalized(stem))
      const barcode = exact ? null : products.find(product => product.barcode && normalized(product.barcode) === normalized(stem))
      const match = exact ?? barcode

      nextRows.push({
        id: `${file.name}-${file.lastModified}-${Math.random()}`,
        file,
        productId: match ? String(match.id) : '',
        matchedBy: exact ? 'sku' : barcode ? 'barcode' : null,
        status: 'pending',
      })
    }

    setRows(current => [...current, ...nextRows])
    if (rejected) setError(`Only ${MAX_FILES} images can be queued at a time. ${rejected} file(s) were not added.`)
  }

  const upload = async () => {
    setUploading(true)
    setError(null)
    const pending = rows.filter(row => row.productId && row.status !== 'uploaded')
    const groups = new Map<string, ImageRow[]>()

    pending.forEach(row => {
      const group = groups.get(row.productId) ?? []

      group.push(row)
      groups.set(row.productId, group)
    })

    for (const [productId, group] of groups) {
      for (let offset = 0; offset < group.length; offset += 10) {
        const batch = group.slice(offset, offset + 10)

        try {
          await uploadProductMedia(Number(productId), batch.map(row => row.file))
          const uploadedIds = new Set(batch.map(row => row.id))

          setRows(current => current.map(row => uploadedIds.has(row.id) ? { ...row, status: 'uploaded', error: undefined } : row))
        } catch (cause) {
          const message = cause instanceof Error ? cause.message : 'Upload failed.'
          const failedIds = new Set(batch.map(row => row.id))

          setRows(current => current.map(row => failedIds.has(row.id) ? { ...row, status: 'failed', error: message } : row))
        }
      }
    }

    if (pending.length) onComplete()
    setUploading(false)
  }

  const close = (nextOpen: boolean) => {
    if (uploading) return
    onOpenChange(nextOpen)

    if (!nextOpen) {
      setRows([])
      setProductSearch('')
      setError(null)
      setLoadError(null)
    }
  }

  return (
    <Dialog open={open} onOpenChange={close}>
      <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-4xl'>
        <DialogHeader>
          <DialogTitle>Bulk product images</DialogTitle>
          <DialogDescription>
            Choose multiple images. Files named exactly after a product SKU or barcode are matched automatically; check every match before uploading.
          </DialogDescription>
        </DialogHeader>

        <Alert>
          <FileImage />
          <AlertDescription>
            Recommended: name each file with the exact SKU or barcode, such as <code>RICE-001.jpg</code>. Images are attached to a product only after you confirm the mapping and upload.
          </AlertDescription>
        </Alert>

        {loadError && (
          <Alert variant='destructive'>
            <AlertDescription className='flex flex-wrap items-center justify-between gap-2'>
              <span>{loadError}</span>
              <Button type='button' variant='outline' size='sm' onClick={() => { setLoadError(null); setLoadAttempt(value => value + 1) }}>
                Retry product loading
              </Button>
            </AlertDescription>
          </Alert>
        )}
        {error && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}

        <div className='flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between'>
          <div className='flex flex-col gap-1'>
            <label htmlFor='bulk-product-images' className='text-sm font-medium'>Select image files</label>
            <Input
              id='bulk-product-images'
              type='file'
              accept='image/jpeg,image/png,image/webp,image/avif'
              multiple
              disabled={uploading || rows.length >= MAX_FILES}
              onChange={event => {
                addFiles(Array.from(event.currentTarget.files ?? []))
                event.currentTarget.value = ''
              }}
            />
            <p className='text-xs text-muted-foreground'>Up to {MAX_FILES} JPEG, PNG, WebP or AVIF files; 10 MB maximum each.</p>
          </div>
          <div className='relative w-full sm:max-w-sm'>
            <Search className='absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground' />
            <Input
              value={productSearch}
              onChange={event => setProductSearch(event.target.value)}
              placeholder='Search products to match unmatched files'
              aria-label='Search products for image matching'
              className='pl-9'
              disabled={uploading}
            />
          </div>
        </div>

        {loadingProducts ? (
          <div className='flex flex-col gap-2'>{[0, 1, 2].map(item => <Skeleton key={item} className='h-12 w-full' />)}</div>
        ) : rows.length ? (
          <div className='max-h-[42vh] overflow-auto'>
            <DataTableShell
              table={table}
              enableRowSelection={false}
              emptyState='No image files queued.'
              tableClassName='min-w-[760px]'
            />
          </div>
        ) : (
          <div className='flex min-h-40 flex-col items-center justify-center gap-2 rounded-lg border border-dashed bg-muted/20 p-6 text-center'>
            <FileImage className='text-muted-foreground' />
            <p className='text-sm font-medium'>No images selected</p>
            <p className='text-sm text-muted-foreground'>Select a batch to match filenames against your catalog.</p>
          </div>
        )}

        <DialogFooter className='flex-col-reverse sm:flex-row sm:items-center sm:justify-between'>
          <p className='mr-auto text-sm text-muted-foreground'>{uploadedCount} uploaded · {readyCount} ready · {rows.length} of {MAX_FILES} queued</p>
          <Button type='button' variant='outline' onClick={() => close(false)} disabled={uploading}>Close</Button>
          <Button type='button' onClick={() => void upload()} disabled={uploading || !readyCount}>
            {uploading ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Upload data-icon='inline-start' />}
            {uploading ? 'Uploading…' : `Upload ${readyCount} image${readyCount === 1 ? '' : 's'}`}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default BulkProductImageUpload
