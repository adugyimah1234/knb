'use client'

import { useCallback, useEffect, useMemo, useState, type ComponentProps, type FormEvent } from 'react'

import type { ColumnDef, PaginationState, RowSelectionState, Updater } from '@tanstack/react-table'
import { getCoreRowModel, useReactTable } from '@tanstack/react-table'
import { CirclePlus, Download, Ellipsis, Images, LoaderCircle, MessageSquareText, Package, Percent, RefreshCw, Search, Settings2, Sparkles, Star, Trash2, Upload } from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import CurrencyAmount from '@/components/shared/currency-amount'
import { DataTableShell } from '@/components/shared/data-table-shell'
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel, FieldLegend, FieldSet } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Textarea } from '@/components/ui/textarea'
import { DropdownMenu, DropdownMenuContent, DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import ProductImage from '@/components/product-image'
import BulkProductImageUpload from '@/views/pages/catalog/bulk-product-image-upload'
import { ApiError, clearAccessToken, getAccessToken } from '@/lib/retail-api'
import { generateProductImage, type GeminiGeneratedImage } from '@/lib/ai-api'
import {
  createProduct,
  createProductVariant,
  deleteProductMedia,
  getCatalogTaxonomies,
  getProductVariants,
  getProducts,
  bulkAddProductTaxRates,
  downloadProductImportTemplate,
  importProducts,
  uploadProductMedia,
  updateProduct,
  updateProductVariant,
  type CatalogProduct,
  type CatalogBrand,
  type CatalogCategory,
  type CatalogTag,
  type ProductMedia,
  type ProductImportResult,
  type ProductPayload,
  type ProductVariant,
} from '@/lib/catalog-inventory-api'
import { getAdminLocations, getAdminTaxRates, type StoreLocationRecord, type TaxRateRecord } from '@/lib/admin-settings-api'
import CatalogTaxonomyManager from '@/views/pages/catalog/catalog-taxonomy-manager'
import ProductReviewManager from '@/views/pages/catalog/product-review-manager'

type Draft = {
  name: string
  sku: string
  barcode: string
  category: string
  brandId: string
  categoryIds: number[]
  tagIds: number[]
  unit: string
  price: string
  cost: string
  reorder: string
  expiry: string
  opening: string
  location: string
  taxes: number[]
}

type ProductFilters = {
  categoryId: string
  productType: string
  stockStatus: string
  brandId: string
}

type ProductBulkAction = '' | 'activate' | 'deactivate' | 'feature' | 'unfeature'
type ProductView = 'all' | 'active' | 'inactive'

const emptyProductFilters: ProductFilters = { categoryId: '', productType: '', stockStatus: '', brandId: '' }

const blankDraft = (location = ''): Draft => ({
  name: '', sku: '', barcode: '', category: '', brandId: '', categoryIds: [], tagIds: [], unit: 'each', price: '', cost: '0',
  reorder: '0', expiry: '', opening: '0', location, taxes: [],
})

const money = (value: string | number) => <CurrencyAmount amount={value} currency='GHS' />

const formatProductDate = (value?: string) => {
  if (!value) return '—'
  const date = new Date(value)

  return Number.isNaN(date.getTime()) ? '—' : new Intl.DateTimeFormat('en-GH', { dateStyle: 'medium' }).format(date)
}

const downloadBlob = (blob: Blob, fileName: string) => {
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')

  link.href = url
  link.download = fileName
  document.body.appendChild(link)
  link.click()
  link.remove()
  window.setTimeout(() => URL.revokeObjectURL(url), 1000)
}

const csvCell = (value: string | number) => {
  const text = String(value)
  const safeText = /^[\t\r=+\-@]/.test(text) ? `'${text}` : text

  return `"${safeText.replace(/"/g, '""')}"`
}

const CatalogPage = () => {
  const router = useRouter()
  const [products, setProducts] = useState<CatalogProduct[]>([])
  const [locations, setLocations] = useState<StoreLocationRecord[]>([])
  const [taxes, setTaxes] = useState<TaxRateRecord[]>([])
  const [brands, setBrands] = useState<CatalogBrand[]>([])
  const [categories, setCategories] = useState<CatalogCategory[]>([])
  const [catalogTags, setCatalogTags] = useState<CatalogTag[]>([])
  const [page, setPage] = useState(1)
  const [perPage, setPerPage] = useState(25)
  const [rowSelection, setRowSelection] = useState<RowSelectionState>({})
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [search, setSearch] = useState('')
  const [query, setQuery] = useState('')
  const [productView, setProductView] = useState<ProductView>('all')
  const [filterDraft, setFilterDraft] = useState<ProductFilters>(emptyProductFilters)
  const [filters, setFilters] = useState<ProductFilters>(emptyProductFilters)

  const selectedProductIds = Object.entries(rowSelection)
    .filter(([, selected]) => selected)
    .map(([id]) => Number(id))

  const [bulkAction, setBulkAction] = useState<ProductBulkAction>('')
  const [applyingBulkAction, setApplyingBulkAction] = useState(false)
  const [refresh, setRefresh] = useState(0)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [dialogOpen, setDialogOpen] = useState(false)
  const [bulkImagesOpen, setBulkImagesOpen] = useState(false)
  const [bulkTaxDialogOpen, setBulkTaxDialogOpen] = useState(false)
  const [bulkTaxRateIds, setBulkTaxRateIds] = useState<number[]>([])
  const [bulkTaxSaving, setBulkTaxSaving] = useState(false)
  const [taxonomyDialogOpen, setTaxonomyDialogOpen] = useState(false)
  const [reviewsDialogOpen, setReviewsDialogOpen] = useState(false)
  const [imageFiles, setImageFiles] = useState<File[]>([])
  const [productMedia, setProductMedia] = useState<ProductMedia[]>([])
  const [imageBrief, setImageBrief] = useState('')
  const [generatedImage, setGeneratedImage] = useState<GeminiGeneratedImage | null>(null)
  const [generatingImage, setGeneratingImage] = useState(false)
  const [savingGeneratedImage, setSavingGeneratedImage] = useState(false)
  const [importDialogOpen, setImportDialogOpen] = useState(false)
  const [importFile, setImportFile] = useState<File | null>(null)
  const [importMode, setImportMode] = useState<'create' | 'upsert'>('create')
  const [importResult, setImportResult] = useState<ProductImportResult | null>(null)
  const [importError, setImportError] = useState<string | null>(null)
  const [importing, setImporting] = useState(false)
  const [downloadingTemplate, setDownloadingTemplate] = useState(false)
  const [editing, setEditing] = useState<CatalogProduct | null>(null)
  const [draft, setDraft] = useState<Draft>(blankDraft())
  const [saving, setSaving] = useState(false)
  const [variantsOpen, setVariantsOpen] = useState(false)
  const [variantProduct, setVariantProduct] = useState<CatalogProduct | null>(null)
  const [variants, setVariants] = useState<ProductVariant[]>([])
  const [newVariant, setNewVariant] = useState({ sku: '', barcode: '', price: '', cost: '', reorder: '0', opening: '0' })

  const activeLocations = useMemo(() => locations.filter(location => location.is_active), [locations])
  const activeTaxes = useMemo(() => taxes.filter(tax => tax.is_active), [taxes])
  const activeCount = products.filter(product => product.is_active).length
  const lowCount = products.filter(product => product.is_active && Number(product.stock) <= Number(product.reorder_level)).length

  const onError = useCallback((cause: unknown) => {
    if (cause instanceof ApiError && cause.status === 401) {
      clearAccessToken()
      router.replace('/pages/auth/login')

      return
    }

    toast.error(cause instanceof Error ? cause.message : 'The request could not be completed.')
  }, [router])

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setQuery(search.trim())
      setPage(1)
      setRowSelection({})
    }, 250)

    return () => window.clearTimeout(timer)
  }, [search])

  useEffect(() => {
    let active = true

    const load = async () => {
      if (!getAccessToken()) {
        router.replace('/pages/auth/login')
        setLoading(false)

        return
      }

      setLoading(true)
      setError(null)

      try {
        const [result, locationResult, taxResult, taxonomyResult] = await Promise.all([
          getProducts({
            page,
            query,
            perPage,
            activeOnly: false,
            isActive: productView === 'all' ? undefined : productView === 'active',
            categoryId: filters.categoryId ? Number(filters.categoryId) : undefined,
            productType: filters.productType || undefined,
            stockStatus: filters.stockStatus || undefined,
            brandId: filters.brandId ? Number(filters.brandId) : undefined,
          }),
          getAdminLocations(),
          getAdminTaxRates(),
          getCatalogTaxonomies(),
        ])

        if (!active) return
        setProducts(result.data)
        setLastPage(result.last_page)
        setTotal(result.total)
        setLocations(locationResult)
        setTaxes(taxResult)
        setBrands(taxonomyResult.brands)
        setCategories(taxonomyResult.categories)
        setCatalogTags(taxonomyResult.tags)
      } catch (cause) {
        if (!active) return
        setError(cause instanceof Error ? cause.message : 'Could not load products.')
        onError(cause)
      } finally {
        if (active) setLoading(false)
      }
    }

    void load()

    return () => { active = false }
  }, [filters, onError, page, perPage, productView, query, refresh, router])

  const startCreate = () => {
    const primary = activeLocations.find(location => location.is_primary) ?? activeLocations[0]

    setEditing(null)
    setDraft(blankDraft(primary ? String(primary.id) : ''))
    setProductMedia([])
    setImageFiles([])
    setGeneratedImage(null)
    setImageBrief('')
    setDialogOpen(true)
  }

  const startImport = () => {
    setImportFile(null)
    setImportMode('create')
    setImportResult(null)
    setImportError(null)
    setImportDialogOpen(true)
  }

  const downloadTemplate = async () => {
    setDownloadingTemplate(true)

    try {
      const blob = await downloadProductImportTemplate()

      downloadBlob(blob, 'woocommerce-products-template.csv')
    } catch (cause) {
      onError(cause)
    } finally {
      setDownloadingTemplate(false)
    }
  }

  const downloadImportErrorReport = () => {
    const errors = importResult?.errors ?? []

    if (!errors.length || !importResult) return

    const rows = [
      ['row', 'error'],
      ...errors.map(({ row, error }) => [row, error]),
    ]

    const csv = rows.map(row => row.map(csvCell).join(',')).join('\r\n')

    downloadBlob(new Blob([csv], { type: 'text/csv;charset=utf-8' }), `product-import-errors-${importResult.id}.csv`)
  }

  const applyBulkTaxRates = async () => {
    setBulkTaxSaving(true)

    try {
      const result = await bulkAddProductTaxRates(bulkTaxRateIds)

      toast.success(`Added the selected tax rates to ${result.products_count} products.`)
      setBulkTaxDialogOpen(false)
      setRefresh(current => current + 1)
    } catch (cause) {
      onError(cause)
    } finally {
      setBulkTaxSaving(false)
    }
  }

  const startBulkTaxAssignment = () => {
    setBulkTaxRateIds([])
    setBulkTaxDialogOpen(true)
  }

  const submitProductImport = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()

    if (!importFile) {
      setImportError('Choose a CSV file to upload.')

      return
    }

    if (!importFile.name.toLowerCase().endsWith('.csv')) {
      setImportError('Choose a .csv file. Excel workbooks are not supported.')

      return
    }

    if (importFile.size > 20 * 1024 * 1024) {
      setImportError('The CSV file must be 20 MB or smaller.')

      return
    }

    setImportError(null)
    setImportResult(null)
    setImporting(true)

    try {
      const result = await importProducts(importFile, importMode)

      setImportResult(result)
      setRefresh(current => current + 1)

      if (result.failed_rows > 0) {
        toast.error(`Import processed ${result.processed_rows} of ${result.total_rows} rows. ${result.failed_rows} need attention.`)
      } else {
        toast.success(`Import processed ${result.processed_rows} product rows.`)
      }
    } catch (cause) {
      setImportError(cause instanceof Error ? cause.message : 'The CSV import could not be completed.')
      onError(cause)
    } finally {
      setImporting(false)
    }
  }

  const startEdit = (product: CatalogProduct) => {
    setEditing(product)
    setDraft({
      name: product.name, sku: product.sku, barcode: product.barcode ?? '',
      category: product.category ?? '', unit: product.unit, price: product.price,
      brandId: product.brand_id ? String(product.brand_id) : '',
      categoryIds: product.categories?.length ? product.categories.map(category => category.id) : (product.category_id ? [product.category_id] : []),
      tagIds: product.tags?.map(tag => tag.id) ?? [],
      cost: product.cost_price, reorder: product.reorder_level, expiry: product.expiry_date ?? '',
      opening: '0', location: String(activeLocations.find(item => item.is_primary)?.id ?? ''),
      taxes: (product.tax_rates ?? []).map(tax => tax.id),
    })
    setProductMedia(product.media ?? [])
    setImageFiles([])
    setGeneratedImage(null)
    setImageBrief('')
    setDialogOpen(true)
  }

  const generateImageDraft = async () => {
    if (!editing) return
    setGeneratingImage(true)

    try {
      setGeneratedImage(await generateProductImage(editing.id, imageBrief.trim()))
    } catch (cause) {
      onError(cause)
    } finally {
      setGeneratingImage(false)
    }
  }

  const saveGeneratedImageDraft = async () => {
    if (!editing || !generatedImage) return
    setSavingGeneratedImage(true)

    try {
      const binary = atob(generatedImage.data)
      const bytes = Uint8Array.from(binary, character => character.charCodeAt(0))
      const extension = generatedImage.mime_type.split('/')[1].replace('jpeg', 'jpg')
      const file = new File([bytes], `${editing.sku}-ai.${extension}`, { type: generatedImage.mime_type })
      const media = await uploadProductMedia(editing.id, [file])

      setProductMedia(current => [...current, ...media])
      setGeneratedImage(null)
      setRefresh(current => current + 1)
      toast.success('AI image saved to the product. Review it before publishing.')
    } catch (cause) {
      onError(cause)
    } finally {
      setSavingGeneratedImage(false)
    }
  }

  const saveProduct = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSaving(true)

    const payload: ProductPayload = {
      name: draft.name.trim(), sku: draft.sku.trim(), barcode: draft.barcode.trim() || null,
      category: draft.category.trim() || null, unit: draft.unit.trim(), price: draft.price,
      brand_id: draft.brandId ? Number(draft.brandId) : null,
      category_id: draft.categoryIds[0] ?? null,
      category_ids: draft.categoryIds,
      tag_ids: draft.tagIds,
      cost_price: draft.cost || '0', reorder_level: draft.reorder || '0',
      expiry_date: draft.expiry || null, tax_rate_ids: draft.taxes,
    }

    try {
      let productId: number

      if (editing) {
        productId = (await updateProduct(editing.id, payload)).id
      } else {
        const opening = Number(draft.opening)

        productId = (await createProduct({
          ...payload, opening_stock: draft.opening || '0',
          ...(opening > 0 && draft.location ? { opening_stock_location_id: Number(draft.location) } : {}),
        })).id
      }

      if (imageFiles.length) {
        try {
          await uploadProductMedia(productId, imageFiles)
        } catch (cause) {
          onError(cause)
          toast.error('The product was saved, but its images could not be uploaded.')
          setRefresh(current => current + 1)

          return
        }
      }

      toast.success(editing ? 'Product updated.' : 'Product created.')
      setDialogOpen(false)
      setRefresh(current => current + 1)
    } catch (cause) {
      onError(cause)
    } finally {
      setSaving(false)
    }
  }

  const removeProductMedia = async (media: ProductMedia) => {
    if (!editing) return

    try {
      await deleteProductMedia(editing.id, media.id)
      setProductMedia(current => current.filter(item => item.id !== media.id))
      toast.success('Product image removed.')
    } catch (cause) {
      onError(cause)
    }
  }

  const toggleProduct = async (product: CatalogProduct) => {
    try {
      await updateProduct(product.id, { is_active: !product.is_active })
      toast.success(product.is_active ? 'Product deactivated.' : 'Product reactivated.')
      setRefresh(value => value + 1)
    } catch (cause) { onError(cause) }
  }

  const toggleFeatured = useCallback(async (product: CatalogProduct) => {
    try {
      await updateProduct(product.id, { is_featured: !product.is_featured })
      setProducts(current => current.map(item => item.id === product.id ? { ...item, is_featured: !product.is_featured } : item))
      toast.success(product.is_featured ? 'Product removed from featured.' : 'Product featured.')
    } catch (cause) {
      onError(cause)
    }
  }, [onError])

  const applyBulkAction = async () => {
    if (!selectedProductIds.length || !bulkAction) return

    const update = bulkAction === 'activate'
      ? { is_active: true }
      : bulkAction === 'deactivate'
        ? { is_active: false }
        : bulkAction === 'feature'
          ? { is_featured: true }
          : { is_featured: false }

    setApplyingBulkAction(true)

    try {
      const results = await Promise.allSettled(selectedProductIds.map(id => updateProduct(id, update)))
      const failed = results.filter(result => result.status === 'rejected')
      const updated = results.length - failed.length

      if (failed.length) {
        const firstFailure = failed[0]

        toast.error(`${updated} product${updated === 1 ? '' : 's'} updated; ${failed.length} failed. ${firstFailure.reason instanceof Error ? firstFailure.reason.message : ''}`)
      } else {
        toast.success(`Updated ${updated} product${updated === 1 ? '' : 's'}.`)
      }

      setRowSelection({})
      setBulkAction('')
      setRefresh(value => value + 1)
    } finally {
      setApplyingBulkAction(false)
    }
  }

  const showVariants = async (product: CatalogProduct) => {
    setVariantProduct(product)
    setVariantsOpen(true)
    try { setVariants(await getProductVariants(product.id)) } catch (cause) { onError(cause) }
  }

  const addVariant = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    if (!variantProduct) return
    const opening = Number(newVariant.opening)
    const location = activeLocations.find(item => item.is_primary) ?? activeLocations[0]

    if (opening > 0 && !location) {
      toast.error('Set up an active inventory location before adding opening stock.')

      return
    }

    setSaving(true)

    try {
      await createProductVariant(variantProduct.id, {
        sku: newVariant.sku.trim(), barcode: newVariant.barcode.trim() || null,
        price: newVariant.price || null, cost_price: newVariant.cost || null,
        reorder_level: newVariant.reorder || '0',
        ...(opening > 0 ? { opening_stock: newVariant.opening, store_location_id: location?.id } : {}),
      })
      setVariants(await getProductVariants(variantProduct.id))
      setNewVariant({ sku: '', barcode: '', price: '', cost: '', reorder: '0', opening: '0' })
      setRefresh(value => value + 1)
      toast.success('Variant added.')
    } catch (cause) { onError(cause) } finally { setSaving(false) }
  }

  const toggleVariant = async (variant: ProductVariant) => {
    if (!variantProduct) return

    try {
      await updateProductVariant(variantProduct.id, variant.id, { is_active: !variant.is_active })
      setVariants(await getProductVariants(variantProduct.id))
      toast.success(variant.is_active ? 'Variant deactivated.' : 'Variant reactivated.')
    } catch (cause) { onError(cause) }
  }

  const productColumns = useMemo<ColumnDef<CatalogProduct>[]>(
    () => [
      {
        accessorKey: 'name',
        header: 'Product',
        enableSorting: false,
        cell: ({ row }) => {
          const product = row.original
          const image = product.media?.find(media => media.media_type === 'image')

          return (
            <div className='flex min-w-52 items-center gap-3'>
              <ProductImage name={product.name} src={image?.url} alt={image?.alt_text} className='size-11 rounded-md' iconClassName='size-5' />
              <div className='flex min-w-0 flex-col gap-1'>
                <span className='font-medium'>{product.name}</span>
                <span className='text-xs text-muted-foreground'>{product.product_type ?? 'simple'}{product.expiry_date ? ` · Exp ${product.expiry_date}` : ''}</span>
              </div>
            </div>
          )
        }
      },
      { accessorKey: 'sku', header: 'SKU', enableSorting: false, cell: ({ row }) => row.original.sku || '—' },
      { accessorKey: 'barcode', header: 'GTIN, UPC, EAN or ISBN', enableSorting: false, cell: ({ row }) => row.original.barcode || '—' },
      {
        accessorKey: 'stock_status',
        header: 'Stock',
        enableSorting: false,
        cell: ({ row }) => {
          const product = row.original
          const stockStatus = product.stock_status ?? (Number(product.stock) > 0 ? 'instock' : 'outofstock')
          const low = product.is_active && Number(product.stock) <= Number(product.reorder_level)

          const statusClass = stockStatus === 'instock'
            ? 'font-medium text-emerald-700 dark:text-emerald-400'
            : stockStatus === 'outofstock'
              ? 'font-medium text-destructive'
              : 'font-medium text-amber-700 dark:text-amber-400'

          return (
            <div className='flex flex-col gap-1'>
              <span className={statusClass}>{stockStatus === 'instock' ? 'In stock' : stockStatus === 'outofstock' ? 'Out of stock' : 'On backorder'}</span>
              <span className='text-xs text-muted-foreground'>{product.stock} {product.unit}{low ? ' · Reorder' : ''}</span>
            </div>
          )
        }
      },
      { accessorKey: 'price', header: 'Price', enableSorting: false, cell: ({ row }) => money(row.original.price) },
      {
        id: 'categories',
        header: 'Categories',
        enableSorting: false,
        cell: ({ row }) => {
          const product = row.original
          const categoryNames = product.categories?.map(category => category.name)

          return <span className='max-w-48 whitespace-normal text-sm'>{categoryNames?.length ? categoryNames.join(', ') : product.primary_category?.name || product.category || '—'}</span>
        }
      },
      {
        id: 'tags',
        header: 'Tags',
        enableSorting: false,
        cell: ({ row }) => {
          const productTags = row.original.tags?.map(tag => tag.name)

          return <span className='max-w-56 whitespace-normal text-sm'>{productTags?.length ? productTags.join(', ') : '—'}</span>
        }
      },
      {
        accessorKey: 'is_featured',
        header: 'Featured',
        enableSorting: false,
        cell: ({ row }) => {
          const product = row.original

          return (
            <Button type='button' variant='ghost' size='icon-sm' aria-label={`${product.is_featured ? 'Remove from' : 'Add to'} featured products: ${product.name}`} onClick={() => void toggleFeatured(product)}>
              <Star className={product.is_featured ? 'fill-amber-400 text-amber-500' : 'text-muted-foreground'} />
            </Button>
          )
        }
      },
      { accessorKey: 'brand.name', id: 'brand', header: 'Product brand', enableSorting: false, cell: ({ row }) => row.original.brand?.name || '—' },
      {
        accessorKey: 'created_at',
        header: 'Date',
        enableSorting: false,
        cell: ({ row }) => (
          <div className='flex flex-col gap-1 text-xs'>
            <span className='font-medium'>{row.original.status === 'draft' ? 'Draft' : row.original.status === 'pending' ? 'Pending' : row.original.status === 'private' ? 'Private' : row.original.is_active ? 'Published' : 'Inactive'}</span>
            <span className='text-muted-foreground'>{formatProductDate(row.original.created_at)}</span>
          </div>
        )
      },
    ],
    [toggleFeatured]
  )

  const paginationState: PaginationState = { pageIndex: page - 1, pageSize: perPage }

  const handlePaginationChange = (updater: Updater<PaginationState>) => {
    const nextPagination = typeof updater === 'function' ? updater(paginationState) : updater

    if (nextPagination.pageSize !== perPage) {
      setPerPage(nextPagination.pageSize)
      setPage(1)
      setRowSelection({})
    } else if (nextPagination.pageIndex !== page - 1) {
      setPage(nextPagination.pageIndex + 1)
      setRowSelection({})
    }
  }

  // eslint-disable-next-line react-hooks/incompatible-library
  const productTable = useReactTable({
    data: products,
    columns: productColumns,
    getCoreRowModel: getCoreRowModel(),
    getRowId: product => String(product.id),
    enableRowSelection: true,
    manualPagination: true,
    pageCount: lastPage,
    state: { pagination: paginationState, rowSelection },
    onPaginationChange: handlePaginationChange,
    onRowSelectionChange: setRowSelection
  })

  const variantColumns = useMemo<ColumnDef<ProductVariant>[]>(
    () => [
      { accessorKey: 'sku', header: 'SKU', enableSorting: false },
      { accessorKey: 'barcode', header: 'Barcode', enableSorting: false, cell: ({ row }) => row.original.barcode || '—' },
      { accessorKey: 'price', header: 'Price', enableSorting: false, cell: ({ row }) => money(row.original.price ?? variantProduct?.price ?? 0) },
      { accessorKey: 'stock', header: 'Stock', enableSorting: false },
      {
        accessorKey: 'is_active',
        header: 'Status',
        enableSorting: false,
        cell: ({ row }) => <Badge variant={row.original.is_active ? 'default' : 'outline'}>{row.original.is_active ? 'Active' : 'Inactive'}</Badge>
      }
    ],
    [variantProduct?.price]
  )

  const variantTable = useReactTable({
    data: variants,
    columns: variantColumns,
    getCoreRowModel: getCoreRowModel(),
    getRowId: variant => String(variant.id)
  })

  return (
    <div className='flex flex-col gap-6'>
      <header className='flex flex-col justify-between gap-4 border-b pb-5 sm:flex-row sm:items-end'>
        <div className='flex flex-col gap-1'>
          <div className='flex items-center gap-2 text-xs font-medium tracking-wide text-muted-foreground uppercase'><Package className='size-4' /><span>Catalog management</span></div>
          <h1 className='text-2xl font-semibold tracking-tight' data-tour='catalog-heading'>Products</h1>
          <p className='text-sm text-muted-foreground'>Manage your products, pricing, tax treatment and stock levels.</p>
        </div>
        <div className='flex flex-wrap items-center gap-2' data-tour='catalog-actions'>
          <Button variant='outline' onClick={startImport}><Upload data-icon='inline-start' />Import CSV</Button>
          <DropdownMenu>
            <DropdownMenuTrigger render={<Button variant='outline' />}>
              <Ellipsis data-icon='inline-start' />More
            </DropdownMenuTrigger>
            <DropdownMenuContent align='end' className='w-56'>
              <DropdownMenuGroup>
                <DropdownMenuLabel>Catalog tools</DropdownMenuLabel>
                <DropdownMenuItem onClick={() => setTaxonomyDialogOpen(true)}><Settings2 />Categories & brands</DropdownMenuItem>
                <DropdownMenuItem onClick={() => setReviewsDialogOpen(true)}><MessageSquareText />Reviews</DropdownMenuItem>
              </DropdownMenuGroup>
              <DropdownMenuSeparator />
              <DropdownMenuGroup>
                <DropdownMenuItem onClick={() => setBulkImagesOpen(true)}><Images />Bulk images</DropdownMenuItem>
                <DropdownMenuItem onClick={startBulkTaxAssignment}><Percent />Bulk taxes</DropdownMenuItem>
              </DropdownMenuGroup>
            </DropdownMenuContent>
          </DropdownMenu>
          <Button data-tour='catalog-add-product' onClick={startCreate}><CirclePlus data-icon='inline-start' />Add product</Button>
        </div>
      </header>
      <div className='flex flex-col gap-6'>
      {error && !products.length && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}
      <div className='grid gap-4 sm:grid-cols-3'>
        <Stat title='Products in catalog' value={loading ? '—' : total} detail='Active and inactive records' />
        <Stat title='Active on this page' value={loading ? '—' : activeCount} detail='Available for POS sales' />
        <Stat title='At/below reorder level' value={loading ? '—' : lowCount} detail='On this result page' />
      </div>
      <Card data-tour='catalog-register'>
        <CardHeader className='gap-4'>
          <div className='flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between'>
            <div><CardTitle>Product register</CardTitle><CardDescription>Search and filter your catalog, then manage products from one place.</CardDescription></div>
            <div className='flex gap-2'>
              <div className='relative w-full sm:w-72'><Search className='absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground' /><Input className='pl-9' aria-label='Search products' placeholder='Search name, SKU or barcode' value={search} onChange={event => setSearch(event.target.value)} /></div>
              <Button variant='outline' size='icon' aria-label='Refresh products' onClick={() => setRefresh(value => value + 1)}><RefreshCw /></Button>
            </div>
          </div>
          <div className='flex flex-col gap-2 border-t pt-4 xl:flex-row xl:items-center'>
            <div className='grid flex-1 gap-2 sm:grid-cols-2 xl:grid-cols-4'>
              <Select value={filterDraft.categoryId || 'all'} onValueChange={value => setFilterDraft(current => ({ ...current, categoryId: value === 'all' || !value ? '' : value }))}>
                <SelectTrigger aria-label='Filter by category' className='w-full'><SelectValue placeholder='All categories' /></SelectTrigger>
                <SelectContent><SelectGroup><SelectItem value='all'>All categories</SelectItem>{categories.filter(category => category.is_active).map(category => <SelectItem key={category.id} value={String(category.id)}>{category.name}</SelectItem>)}</SelectGroup></SelectContent>
              </Select>
              <Select value={filterDraft.productType || 'all'} onValueChange={value => setFilterDraft(current => ({ ...current, productType: value === 'all' || !value ? '' : value }))}>
                <SelectTrigger aria-label='Filter by product type' className='w-full'><SelectValue placeholder='All product types' /></SelectTrigger>
                <SelectContent><SelectGroup><SelectItem value='all'>All product types</SelectItem><SelectItem value='simple'>Simple</SelectItem><SelectItem value='variable'>Variable</SelectItem><SelectItem value='grouped'>Grouped</SelectItem><SelectItem value='external'>External</SelectItem></SelectGroup></SelectContent>
              </Select>
              <Select value={filterDraft.stockStatus || 'all'} onValueChange={value => setFilterDraft(current => ({ ...current, stockStatus: value === 'all' || !value ? '' : value }))}>
                <SelectTrigger aria-label='Filter by stock status' className='w-full'><SelectValue placeholder='All stock statuses' /></SelectTrigger>
                <SelectContent><SelectGroup><SelectItem value='all'>All stock statuses</SelectItem><SelectItem value='instock'>In stock</SelectItem><SelectItem value='outofstock'>Out of stock</SelectItem><SelectItem value='onbackorder'>On backorder</SelectItem></SelectGroup></SelectContent>
              </Select>
              <Select value={filterDraft.brandId || 'all'} onValueChange={value => setFilterDraft(current => ({ ...current, brandId: value === 'all' || !value ? '' : value }))}>
                <SelectTrigger aria-label='Filter by brand' className='w-full'><SelectValue placeholder='All brands' /></SelectTrigger>
                <SelectContent><SelectGroup><SelectItem value='all'>All brands</SelectItem>{brands.filter(brand => brand.is_active).map(brand => <SelectItem key={brand.id} value={String(brand.id)}>{brand.name}</SelectItem>)}</SelectGroup></SelectContent>
              </Select>
            </div>
            <div className='flex gap-2'>
              <Button variant='outline' onClick={() => { setFilters({ ...filterDraft }); setPage(1); setRowSelection({}) }}>Filter</Button>
              <Button variant='ghost' onClick={() => { setFilterDraft(emptyProductFilters); setFilters(emptyProductFilters); setPage(1); setRowSelection({}) }}>Clear</Button>
            </div>
          </div>
        </CardHeader>
        <CardContent>
          <DataTableShell
            table={productTable}
            views={[
              { id: 'all', label: 'All products' },
              { id: 'active', label: 'Active' },
              { id: 'inactive', label: 'Inactive' }
            ]}
            activeView={productView}
            onViewChange={view => {
              if (view === 'all' || view === 'active' || view === 'inactive') {
                setProductView(view)
                setPage(1)
                setRowSelection({})
              }
            }}
            loading={loading}
            emptyState={query || Object.values(filters).some(Boolean) ? 'No products match the current search or filters.' : 'No products have been added yet.'}
            rowCount={total}
            tableClassName='min-w-[1450px]'
            toolbarActions={selectedProductIds.length > 0 && (
              <div className='flex items-center gap-2'>
                <Select value={bulkAction || 'none'} onValueChange={value => setBulkAction(value === 'none' || !value ? '' : value as ProductBulkAction)}>
                  <SelectTrigger aria-label='Bulk actions' className='w-40'><SelectValue placeholder='Bulk actions' /></SelectTrigger>
                  <SelectContent><SelectGroup><SelectItem value='none'>Bulk actions</SelectItem><SelectItem value='activate'>Activate</SelectItem><SelectItem value='deactivate'>Deactivate</SelectItem><SelectItem value='feature'>Feature</SelectItem><SelectItem value='unfeature'>Remove featured</SelectItem></SelectGroup></SelectContent>
                </Select>
                <Button size='sm' variant='outline' onClick={() => void applyBulkAction()} disabled={!bulkAction || applyingBulkAction}>{applyingBulkAction ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : null}Apply</Button>
              </div>
            )}
            renderRowActions={row => (
              <>
                <DropdownMenuItem onClick={() => startEdit(row.original)}>Edit product</DropdownMenuItem>
                <DropdownMenuItem onClick={() => void showVariants(row.original)}>Manage variants</DropdownMenuItem>
                <DropdownMenuItem onClick={() => void toggleProduct(row.original)}>{row.original.is_active ? 'Deactivate product' : 'Reactivate product'}</DropdownMenuItem>
              </>
            )}
            pagination={{
              pageIndex: page - 1,
              pageCount: lastPage,
              pageSize: perPage,
              rowCount: total,
              onPageChange: pageIndex => {
                setPage(pageIndex + 1)
                setRowSelection({})
              },
              onPageSizeChange: nextPageSize => {
                setPerPage(nextPageSize)
                setPage(1)
                setRowSelection({})
              }
            }}
            pageSizeOptions={[10, 25, 50, 100]}
          />
        </CardContent>
      </Card>
      </div>

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>{editing ? 'Edit product' : 'Add a product'}</DialogTitle>
            <DialogDescription>
              Use the names and units your team recognizes at checkout.
            </DialogDescription>
          </DialogHeader>
          <form onSubmit={event => void saveProduct(event)}>
            <FieldGroup className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
              <TextField id='product-name' label='Product name' required value={draft.name} onChange={name => setDraft({ ...draft, name })} />
              <TextField id='product-sku' label='SKU' required value={draft.sku} onChange={sku => setDraft({ ...draft, sku })} />
              <TextField id='product-barcode' label='Barcode' value={draft.barcode} onChange={barcode => setDraft({ ...draft, barcode })} />
              <Field>
                <FieldLabel>Brand</FieldLabel>
                <Select value={draft.brandId || 'none'} onValueChange={value => setDraft({ ...draft, brandId: !value || value === 'none' ? '' : value })}>
                  <SelectTrigger><SelectValue placeholder='No brand' /></SelectTrigger>
                  <SelectContent><SelectGroup><SelectItem value='none'>No brand</SelectItem>{brands.map(brand => <SelectItem key={brand.id} value={String(brand.id)}>{brand.name}{brand.is_active ? '' : ' (archived)'}</SelectItem>)}</SelectGroup></SelectContent>
                </Select>
              </Field>
              <TextField id='product-unit' label='Unit of measure' required value={draft.unit} onChange={unit => setDraft({ ...draft, unit })} placeholder='each, pack, carton' />
              <TextField id='product-price' label='Selling price (GHS)' required type='number' min='0' step='0.01' value={draft.price} onChange={price => setDraft({ ...draft, price })} />
              <TextField id='product-cost' label='Cost price (GHS)' type='number' min='0' step='0.01' value={draft.cost} onChange={cost => setDraft({ ...draft, cost })} />
              <TextField id='product-reorder' label='Reorder level' type='number' min='0' step='0.001' value={draft.reorder} onChange={reorder => setDraft({ ...draft, reorder })} />
              <TextField id='product-expiry' label='Expiry date' type='date' value={draft.expiry} onChange={expiry => setDraft({ ...draft, expiry })} />
              {!editing && <TextField id='product-opening' label='Opening stock' type='number' min='0' step='0.001' value={draft.opening} onChange={opening => setDraft({ ...draft, opening })} />}
              {!editing && <Field><FieldLabel>Opening stock location</FieldLabel><Select value={draft.location || 'primary'} onValueChange={value => setDraft({ ...draft, location: value === 'primary' || !value ? '' : value })}><SelectTrigger><SelectValue placeholder='Primary location' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='primary'>Primary location</SelectItem>{activeLocations.map(location => <SelectItem key={location.id} value={String(location.id)}>{location.name}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>}
            </FieldGroup>
            <FieldSet className='mt-5'><FieldLegend>Categories & tags</FieldLegend>
              <FieldGroup className='mt-3 grid gap-2 sm:grid-cols-2'>
                {categories.map(category => <label key={category.id} className='flex items-center gap-2 rounded-md border p-3 text-sm'><Checkbox checked={draft.categoryIds.includes(category.id)} onCheckedChange={checked => setDraft(current => ({ ...current, categoryIds: checked === true ? [...current.categoryIds, category.id] : current.categoryIds.filter(id => id !== category.id) }))} /><span>{category.name}{category.is_active ? '' : ' (archived)'}</span></label>)}
                {!categories.some(category => category.is_active) && <p className='text-sm text-muted-foreground'>Add categories using “Categories & brands”.</p>}
              </FieldGroup>
              <FieldDescription className='mt-2'>Tags help organize products and sync to your connected store.</FieldDescription>
              <FieldGroup className='mt-3 grid gap-2 sm:grid-cols-2'>
                {catalogTags.map(tag => <label key={tag.id} className='flex items-center gap-2 rounded-md border p-3 text-sm'><Checkbox checked={draft.tagIds.includes(tag.id)} onCheckedChange={checked => setDraft(current => ({ ...current, tagIds: checked === true ? [...current.tagIds, tag.id] : current.tagIds.filter(id => id !== tag.id) }))} /><span>{tag.name}</span></label>)}
                {!catalogTags.length && <p className='text-sm text-muted-foreground'>Add tags using “Categories & brands”.</p>}
              </FieldGroup>
            </FieldSet>
            <Field className='mt-5'>
              <FieldLabel htmlFor='product-images'>Product images</FieldLabel>
              <Input id='product-images' type='file' accept='image/jpeg,image/png,image/webp,image/avif' multiple onChange={event => setImageFiles(Array.from(event.currentTarget.files ?? []))} />
              <FieldDescription>Upload up to 10 JPEG, PNG, WebP or AVIF images. Maximum 10 MB per image.</FieldDescription>
            </Field>
            <div className='mt-4 rounded-lg border bg-muted/20 p-4'>
              <div className='flex flex-wrap items-start justify-between gap-3'>
                <div>
                  <p className='flex items-center gap-2 text-sm font-medium'><Sparkles className='size-4 text-primary' /> Create an image draft with Gemini</p>
                  <p className='mt-1 text-xs text-muted-foreground'>Review generated artwork before saving it to this product.</p>
                </div>
                <Button type='button' variant='outline' onClick={() => void generateImageDraft()} disabled={!editing || generatingImage || savingGeneratedImage}>
                  {generatingImage ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Sparkles data-icon='inline-start' />}
                  {generatingImage ? 'Generating…' : 'Generate draft'}
                </Button>
              </div>
              {editing ? (
                <div className='mt-3 flex flex-col gap-3'>
                  <Textarea
                    value={imageBrief}
                    onChange={event => setImageBrief(event.target.value)}
                    maxLength={400}
                    rows={2}
                    placeholder='Optional direction, e.g. neutral background with soft natural light'
                    aria-label='Optional product image direction'
                    disabled={generatingImage}
                  />
                  {generatedImage && (
                    <div className='flex flex-col gap-3 rounded-md border bg-background p-3 sm:flex-row sm:items-center'>
                      <img
                        src={`data:${generatedImage.mime_type};base64,${generatedImage.data}`}
                        alt={`AI-generated draft for ${editing.name}`}
                        className='aspect-square w-36 rounded-md border object-cover'
                      />
                      <div className='flex flex-col gap-2'>
                        <p className='text-sm font-medium'>Draft generated — not saved or published yet</p>
                        <p className='text-xs text-muted-foreground'>Check packaging, logos, and product details; AI images may be inaccurate.</p>
                        <div className='flex flex-wrap gap-2'>
                          <Button type='button' onClick={() => void saveGeneratedImageDraft()} disabled={savingGeneratedImage}>
                            {savingGeneratedImage && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                            {savingGeneratedImage ? 'Saving…' : 'Save image to product'}
                          </Button>
                          <Button type='button' variant='outline' onClick={() => setGeneratedImage(null)} disabled={savingGeneratedImage}>Discard</Button>
                        </div>
                      </div>
                    </div>
                  )}
                </div>
              ) : (
                <p className='mt-3 text-xs text-muted-foreground'>Save the product first, then edit it to create an AI image draft.</p>
              )}
            </div>
            {productMedia.length > 0
              ? <div className='mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4'>{productMedia.map(media => <div key={media.id} className='relative'><ProductImage name={draft.name || 'Product'} src={media.url} alt={media.alt_text} className='w-full' iconClassName='size-10' /><Button type='button' variant='secondary' size='icon' aria-label='Remove image' className='absolute top-2 right-2' onClick={() => void removeProductMedia(media)}><Trash2 /></Button></div>)}</div>
              : <div className='mt-3 flex items-center gap-3 rounded-md border p-3'><ProductImage name={draft.name || 'New product'} className='size-16' iconClassName='size-7' /><p className='text-sm text-muted-foreground'>A product image will appear here after you upload one.</p></div>}
            {imageFiles.length > 0 && <p className='mt-2 text-sm text-muted-foreground'>{imageFiles.length} new image{imageFiles.length === 1 ? '' : 's'} selected</p>}
            <FieldSet className='mt-5'><FieldLegend>Tax treatment</FieldLegend><FieldDescription>Select only rates that apply to this product. Edit tax rates in Settings.</FieldDescription>
              <FieldGroup className='mt-3 grid gap-2 sm:grid-cols-2'>
                {activeTaxes.map(tax => <label key={tax.id} className='flex items-center gap-2 rounded-md border p-3 text-sm'><Checkbox checked={draft.taxes.includes(tax.id)} onCheckedChange={checked => setDraft(current => ({ ...current, taxes: checked === true ? [...current.taxes, tax.id] : current.taxes.filter(id => id !== tax.id) }))} /><span>{tax.name} ({tax.rate}%)</span></label>)}
                {!activeTaxes.length && <p className='text-sm text-muted-foreground'>No active tax rates are configured.</p>}
              </FieldGroup>
            </FieldSet>
            <DialogFooter className='mt-6'><Button type='button' variant='outline' onClick={() => setDialogOpen(false)}>Cancel</Button><Button type='submit' disabled={saving}>{saving ? 'Saving…' : editing ? 'Save changes' : 'Create product'}</Button></DialogFooter>
          </form>
        </DialogContent>
      </Dialog>

      <BulkProductImageUpload
        open={bulkImagesOpen}
        onOpenChange={setBulkImagesOpen}
        onComplete={() => setRefresh(current => current + 1)}
      />

      <Dialog
        open={bulkTaxDialogOpen}
        onOpenChange={open => {
          if (!bulkTaxSaving) setBulkTaxDialogOpen(open)
        }}
      >
        <DialogContent className='max-h-[85vh] overflow-y-auto'>
          <DialogHeader>
            <DialogTitle>Add tax rates to all products</DialogTitle>
            <DialogDescription>
              Add the selected rates to every product in the catalog, including inactive products. Existing tax rates will be kept.
            </DialogDescription>
          </DialogHeader>
          <FieldSet>
            <FieldLegend>Tax rates</FieldLegend>
            <FieldDescription>Only apply rates that are appropriate for every product in your catalog.</FieldDescription>
            <FieldGroup className='mt-3 grid gap-2'>
              {activeTaxes.map(tax => (
                <label key={tax.id} className='flex items-center gap-2 rounded-md border p-3 text-sm'>
                  <Checkbox
                    checked={bulkTaxRateIds.includes(tax.id)}
                    onCheckedChange={checked => setBulkTaxRateIds(current =>
                      checked === true
                        ? [...current, tax.id]
                        : current.filter(id => id !== tax.id)
                    )}
                  />
                  <span>{tax.name} ({tax.rate}%)</span>
                </label>
              ))}
              {!activeTaxes.length && <p className='text-sm text-muted-foreground'>No active tax rates are configured. Add rates in Settings first.</p>}
            </FieldGroup>
          </FieldSet>
          <DialogFooter>
            <Button type='button' variant='outline' onClick={() => setBulkTaxDialogOpen(false)} disabled={bulkTaxSaving}>Cancel</Button>
            <Button type='button' onClick={() => void applyBulkTaxRates()} disabled={!bulkTaxRateIds.length || bulkTaxSaving}>
              {bulkTaxSaving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
              {bulkTaxSaving ? 'Applying…' : 'Add to all products'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <CatalogTaxonomyManager
        open={taxonomyDialogOpen}
        onOpenChange={setTaxonomyDialogOpen}
        onChanged={() => setRefresh(current => current + 1)}
      />
      <ProductReviewManager open={reviewsDialogOpen} onOpenChange={setReviewsDialogOpen} />

      <Dialog
        open={importDialogOpen}
        onOpenChange={open => {
          if (!importing) setImportDialogOpen(open)
        }}
      >
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader>
            <DialogTitle>Import products from CSV</DialogTitle>
            <DialogDescription>Bring your product catalogue into RetailPro using a spreadsheet saved as CSV.</DialogDescription>
          </DialogHeader>
          <div className='flex flex-col gap-3 rounded-lg border bg-muted/30 p-4 sm:flex-row sm:items-center sm:justify-between'>
            <div className='flex flex-col gap-1'>
              <p className='text-sm font-medium'>Start with the RetailPro template</p>
              <p className='text-sm text-muted-foreground'>It includes all supported product columns and the required headers.</p>
            </div>
            <Button type='button' variant='outline' onClick={() => void downloadTemplate()} disabled={downloadingTemplate || importing}>
              <Download data-icon='inline-start' />
              {downloadingTemplate ? 'Preparing template…' : 'Download CSV template'}
            </Button>
          </div>
          <form onSubmit={event => void submitProductImport(event)}>
            <FieldGroup className='gap-4'>
              <Field>
                <FieldLabel htmlFor='product-import-mode'>When a SKU already exists</FieldLabel>
                <Select
                  value={importMode}
                  onValueChange={value => {
                    if (value === 'create' || value === 'upsert') setImportMode(value)
                  }}
                >
                  <SelectTrigger id='product-import-mode' className='w-full'>
                    <SelectValue />
                  </SelectTrigger>
                  <SelectContent>
                    <SelectGroup>
                      <SelectItem value='upsert'>Update the existing product</SelectItem>
                      <SelectItem value='create'>Keep existing product unchanged</SelectItem>
                    </SelectGroup>
                  </SelectContent>
                </Select>
                <FieldDescription>
                  {importMode === 'create'
                    ? 'New SKUs are added; products with an existing SKU are left unchanged.'
                    : 'Existing products are updated by SKU. Blank or omitted CSV fields may reset saved values, so use a complete template.'}
                </FieldDescription>
              </Field>
              <Field>
                <FieldLabel htmlFor='product-import-file'>Product CSV file</FieldLabel>
                <Input
                  id='product-import-file'
                  type='file'
                  accept='.csv,text/csv'
                  onChange={event => {
                    setImportFile(event.currentTarget.files?.[0] ?? null)
                    setImportResult(null)
                    setImportError(null)
                    event.currentTarget.value = ''
                  }}
                />
                <FieldDescription>
                  {importFile
                    ? `${importFile.name} · ${(importFile.size / (1024 * 1024)).toFixed(2)} MB`
                    : 'CSV only, up to 20 MB. The file must contain sku and name columns.'}
                </FieldDescription>
              </Field>
              {importError && (
                <Alert variant='destructive'>
                  <AlertTitle>Import could not be completed</AlertTitle>
                  <AlertDescription>{importError}</AlertDescription>
                </Alert>
              )}
              {importResult && (
                <Alert variant={importResult.failed_rows > 0 ? 'destructive' : 'default'}>
                  <AlertTitle>
                    {importResult.failed_rows > 0 ? 'Import finished with row errors' : 'Import complete'}
                  </AlertTitle>
                  <AlertDescription>
                    Processed {importResult.processed_rows} of {importResult.total_rows} rows.
                    {importResult.failed_rows > 0 && ` ${importResult.failed_rows} rows need attention.`}
                  </AlertDescription>
                </Alert>
              )}
              {!!importResult?.errors?.length && (
                <div className='flex flex-col gap-3 rounded-lg border p-3'>
                  <div className='flex flex-wrap items-center justify-between gap-2'>
                    <p className='text-sm font-medium'>Rows that need attention ({importResult.errors.length})</p>
                    <Button type='button' size='sm' variant='outline' onClick={downloadImportErrorReport}>
                      <Download data-icon='inline-start' />
                      Download error report
                    </Button>
                  </div>
                  <ul className='max-h-48 overflow-y-auto rounded-md bg-muted/40 p-3 text-sm'>
                    {importResult.errors.slice(0, 100).map((item, index) => (
                      <li key={`${item.row}-${index}`} className='py-1'>
                        <span className='font-medium'>Row {item.row}:</span> {item.error}
                      </li>
                    ))}
                  </ul>
                  {importResult.errors.length > 100 && (
                    <p className='text-xs text-muted-foreground'>Showing the first 100 errors. Download the report for the full list.</p>
                  )}
                </div>
              )}
            </FieldGroup>
            <DialogFooter className='mt-6'>
              <Button type='button' variant='outline' onClick={() => setImportDialogOpen(false)} disabled={importing}>Close</Button>
              <Button type='submit' disabled={!importFile || importing}>
                {importing && <LoaderCircle className='animate-spin' data-icon='inline-start' />}
                {importing ? 'Importing products…' : 'Import products'}
              </Button>
            </DialogFooter>
          </form>
          <div className='flex flex-col gap-1 border-t pt-4 text-xs text-muted-foreground'>
            <p>Required: <code>sku</code> and <code>name</code>. Other supported columns are listed in the downloaded template.</p>
            <p>WooCommerce headers for price, stock, categories, brands and tags are recognized. Image URLs are not fetched, and variation rows are reported rather than imported as separate products. Upload images here or use the Integration API media endpoint; add variants to their parent product separately.</p>
          </div>
        </DialogContent>
      </Dialog>

      <Dialog open={variantsOpen} onOpenChange={setVariantsOpen}>
        <DialogContent className='max-h-[85vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader><DialogTitle>Variants · {variantProduct?.name}</DialogTitle><DialogDescription>Use variants for pack sizes/options that need separate SKU, barcode, stock or pricing.</DialogDescription></DialogHeader>
          <DataTableShell
            table={variantTable}
            rowCount={variants.length}
            emptyState='No variants have been added yet.'
            renderRowActions={row => (
              <DropdownMenuItem onClick={() => void toggleVariant(row.original)}>
                {row.original.is_active ? 'Deactivate variant' : 'Reactivate variant'}
              </DropdownMenuItem>
            )}
          />
          <form onSubmit={event => void addVariant(event)}><FieldSet><FieldLegend>Add variant</FieldLegend><FieldGroup className='grid gap-3 sm:grid-cols-3'><TextField id='variant-sku' label='SKU' required value={newVariant.sku} onChange={sku => setNewVariant({ ...newVariant, sku })} /><TextField id='variant-barcode' label='Barcode' value={newVariant.barcode} onChange={barcode => setNewVariant({ ...newVariant, barcode })} /><TextField id='variant-price' label='Price' type='number' min='0' step='0.01' value={newVariant.price} onChange={price => setNewVariant({ ...newVariant, price })} /><TextField id='variant-cost' label='Cost' type='number' min='0' step='0.01' value={newVariant.cost} onChange={cost => setNewVariant({ ...newVariant, cost })} /><TextField id='variant-reorder' label='Reorder level' type='number' min='0' step='0.001' value={newVariant.reorder} onChange={reorder => setNewVariant({ ...newVariant, reorder })} /><TextField id='variant-opening' label='Opening stock' type='number' min='0' step='0.001' value={newVariant.opening} onChange={opening => setNewVariant({ ...newVariant, opening })} /></FieldGroup></FieldSet><DialogFooter className='mt-4'><Button type='submit' disabled={saving}>{saving ? 'Saving…' : 'Add variant'}</Button></DialogFooter></form>
          <Alert><AlertDescription>Variant attributes are not configurable through the current backend API. Variants remain available by SKU and barcode.</AlertDescription></Alert>
        </DialogContent>
      </Dialog>
    </div>
  )
}

const Stat = ({ title, value, detail }: { title: string; value: string | number; detail: string }) => (
  <Card><CardHeader className='pb-2'><CardDescription>{title}</CardDescription><CardTitle className='text-2xl'>{value}</CardTitle></CardHeader><CardContent className='text-xs text-muted-foreground'>{detail}</CardContent></Card>
)

const TextField = ({ id, label, value, onChange, ...inputProps }: {
  id: string; label: string; value: string; onChange: (value: string) => void
} & Omit<ComponentProps<typeof Input>, 'id' | 'value' | 'onChange'>) => (
  <Field><FieldLabel htmlFor={id}>{label}</FieldLabel><Input id={id} value={value} onChange={event => onChange(event.target.value)} {...inputProps} /></Field>
)

export default CatalogPage
