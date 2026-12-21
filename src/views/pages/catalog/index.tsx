'use client'

import { useCallback, useEffect, useMemo, useState, type ComponentProps, type FormEvent } from 'react'

import { Archive, CirclePlus, Package, Pencil, RefreshCw, Search, Tags } from 'lucide-react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Checkbox } from '@/components/ui/checkbox'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldDescription, FieldGroup, FieldLabel, FieldLegend, FieldSet } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Skeleton } from '@/components/ui/skeleton'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { ApiError, clearAccessToken, getAccessToken } from '@/lib/retail-api'
import {
  createProduct,
  createProductVariant,
  getProductVariants,
  getProducts,
  updateProduct,
  updateProductVariant,
  type CatalogProduct,
  type ProductPayload,
  type ProductVariant,
} from '@/lib/catalog-inventory-api'
import { getAdminLocations, getAdminTaxRates, type StoreLocationRecord, type TaxRateRecord } from '@/lib/admin-settings-api'

type Draft = {
  name: string
  sku: string
  barcode: string
  category: string
  unit: string
  price: string
  cost: string
  reorder: string
  expiry: string
  opening: string
  location: string
  taxes: number[]
}

const blankDraft = (location = ''): Draft => ({
  name: '', sku: '', barcode: '', category: '', unit: 'each', price: '', cost: '0',
  reorder: '0', expiry: '', opening: '0', location, taxes: [],
})

const money = (value: string | number) => new Intl.NumberFormat('en-GH', { style: 'currency', currency: 'GHS' }).format(Number(value) || 0)

const CatalogPage = () => {
  const router = useRouter()
  const [products, setProducts] = useState<CatalogProduct[]>([])
  const [locations, setLocations] = useState<StoreLocationRecord[]>([])
  const [taxes, setTaxes] = useState<TaxRateRecord[]>([])
  const [page, setPage] = useState(1)
  const [lastPage, setLastPage] = useState(1)
  const [total, setTotal] = useState(0)
  const [search, setSearch] = useState('')
  const [query, setQuery] = useState('')
  const [refresh, setRefresh] = useState(0)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [dialogOpen, setDialogOpen] = useState(false)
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
    const timer = window.setTimeout(() => { setQuery(search.trim()); setPage(1) }, 250)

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
        const [result, locationResult, taxResult] = await Promise.all([
          getProducts({ page, query, perPage: 25, activeOnly: false }),
          getAdminLocations(),
          getAdminTaxRates(),
        ])

        if (!active) return
        setProducts(result.data)
        setLastPage(result.last_page)
        setTotal(result.total)
        setLocations(locationResult)
        setTaxes(taxResult)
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
  }, [onError, page, query, refresh, router])

  const startCreate = () => {
    const primary = activeLocations.find(location => location.is_primary) ?? activeLocations[0]

    setEditing(null)
    setDraft(blankDraft(primary ? String(primary.id) : ''))
    setDialogOpen(true)
  }

  const startEdit = (product: CatalogProduct) => {
    setEditing(product)
    setDraft({
      name: product.name, sku: product.sku, barcode: product.barcode ?? '',
      category: product.category ?? '', unit: product.unit, price: product.price,
      cost: product.cost_price, reorder: product.reorder_level, expiry: product.expiry_date ?? '',
      opening: '0', location: String(activeLocations.find(item => item.is_primary)?.id ?? ''),
      taxes: (product.tax_rates ?? []).map(tax => tax.id),
    })
    setDialogOpen(true)
  }

  const saveProduct = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault()
    setSaving(true)

    const payload: ProductPayload = {
      name: draft.name.trim(), sku: draft.sku.trim(), barcode: draft.barcode.trim() || null,
      category: draft.category.trim() || null, unit: draft.unit.trim(), price: draft.price,
      cost_price: draft.cost || '0', reorder_level: draft.reorder || '0',
      expiry_date: draft.expiry || null, tax_rate_ids: draft.taxes,
    }

    try {
      if (editing) {
        await updateProduct(editing.id, payload)
        toast.success('Product updated.')
      } else {
        const opening = Number(draft.opening)

        await createProduct({
          ...payload, opening_stock: draft.opening || '0',
          ...(opening > 0 && draft.location ? { opening_stock_location_id: Number(draft.location) } : {}),
        })
        toast.success('Product created.')
      }

      setDialogOpen(false)
      setRefresh(current => current + 1)
    } catch (cause) {
      onError(cause)
    } finally {
      setSaving(false)
    }
  }

  const toggleProduct = async (product: CatalogProduct) => {
    try {
      await updateProduct(product.id, { is_active: !product.is_active })
      toast.success(product.is_active ? 'Product deactivated.' : 'Product reactivated.')
      setRefresh(value => value + 1)
    } catch (cause) { onError(cause) }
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

  return (
    <div className='flex flex-col gap-6'>
      <header className='flex flex-col justify-between gap-4 sm:flex-row sm:items-end'>
        <div className='flex flex-col gap-1'>
          <div className='flex items-center gap-2 text-sm text-muted-foreground'><Package /><span>Catalog management</span></div>
          <h1 className='text-2xl font-semibold tracking-tight'>Products</h1>
          <p className='text-sm text-muted-foreground'>Maintain sellable items, pricing, tax treatment and stock thresholds.</p>
        </div>
        <Button onClick={startCreate}><CirclePlus data-icon='inline-start' />Add product</Button>
      </header>
      {error && !products.length && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}
      <div className='grid gap-4 sm:grid-cols-3'>
        <Stat title='Products in catalog' value={loading ? '—' : total} detail='Active and inactive records' />
        <Stat title='Active on this page' value={loading ? '—' : activeCount} detail='Available for POS sales' />
        <Stat title='At/below reorder level' value={loading ? '—' : lowCount} detail='On this result page' />
      </div>
      <Card>
        <CardHeader className='gap-4 sm:flex-row sm:items-center sm:justify-between'>
          <div><CardTitle>Product register</CardTitle><CardDescription>Search by name, SKU or barcode.</CardDescription></div>
          <div className='flex gap-2'>
            <div className='relative w-full sm:w-72'><Search className='absolute top-1/2 left-3 -translate-y-1/2 text-muted-foreground' /><Input className='pl-9' aria-label='Search products' placeholder='Search products' value={search} onChange={event => setSearch(event.target.value)} /></div>
            <Button variant='outline' size='icon' aria-label='Refresh products' onClick={() => setRefresh(value => value + 1)}><RefreshCw /></Button>
          </div>
        </CardHeader>
        <CardContent>
          <div className='overflow-x-auto'>
            <Table>
              <TableHeader><TableRow><TableHead>Product</TableHead><TableHead>SKU / Barcode</TableHead><TableHead>Category</TableHead><TableHead>Price</TableHead><TableHead>Stock</TableHead><TableHead>Tax rates</TableHead><TableHead>Status</TableHead><TableHead className='text-right'>Actions</TableHead></TableRow></TableHeader>
              <TableBody>
                {loading ? Array.from({ length: 5 }, (_, row) => <TableRow key={row}>{Array.from({ length: 8 }, (_, col) => <TableCell key={col}><Skeleton className='h-5 w-full' /></TableCell>)}</TableRow>) :
                  products.map(product => {
                    const low = product.is_active && Number(product.stock) <= Number(product.reorder_level)

                    return <TableRow key={product.id}>
                      <TableCell><div className='flex flex-col gap-1'><span className='font-medium'>{product.name}</span><span className='text-xs text-muted-foreground'>{product.unit}{product.expiry_date ? ` · Exp ${product.expiry_date}` : ''}</span></div></TableCell>
                      <TableCell><div className='flex flex-col gap-1'><span>{product.sku}</span><span className='text-xs text-muted-foreground'>{product.barcode || 'No barcode'}</span></div></TableCell>
                      <TableCell>{product.category || 'Uncategorized'}</TableCell>
                      <TableCell>{money(product.price)}</TableCell>
                      <TableCell><div className='flex flex-col gap-1'><span>{product.stock} {product.unit}</span><span className='text-xs text-muted-foreground'>Reorder at {product.reorder_level}</span>{low && <Badge variant='outline'>Reorder</Badge>}</div></TableCell>
                      <TableCell><div className='flex flex-wrap gap-1'>{product.tax_rates?.length ? product.tax_rates.map(tax => <Badge key={tax.id} variant='secondary'>{tax.code}</Badge>) : <span className='text-xs text-muted-foreground'>No tax</span>}</div></TableCell>
                      <TableCell><Badge variant={product.is_active ? 'default' : 'outline'}>{product.is_active ? 'Active' : 'Inactive'}</Badge></TableCell>
                      <TableCell><div className='flex justify-end gap-1'>
                        <Button variant='ghost' size='icon' aria-label={`Edit ${product.name}`} onClick={() => startEdit(product)}><Pencil /></Button>
                        <Button variant='ghost' size='icon' aria-label={`Manage variants for ${product.name}`} onClick={() => void showVariants(product)}><Tags /></Button>
                        <Button variant='ghost' size='icon' aria-label={`${product.is_active ? 'Deactivate' : 'Reactivate'} ${product.name}`} onClick={() => void toggleProduct(product)}><Archive /></Button>
                      </div></TableCell>
                    </TableRow>
                  })}
                {!loading && products.length === 0 && <TableRow><TableCell colSpan={8} className='py-12 text-center text-muted-foreground'>{query ? 'No products match this search.' : 'No products have been added yet.'}</TableCell></TableRow>}
              </TableBody>
            </Table>
          </div>
          <div className='flex items-center justify-between border-t pt-4'><p className='text-sm text-muted-foreground'>{total} products · Page {page} of {lastPage}</p><div className='flex gap-2'><Button size='sm' variant='outline' disabled={page <= 1 || loading} onClick={() => setPage(page - 1)}>Previous</Button><Button size='sm' variant='outline' disabled={page >= lastPage || loading} onClick={() => setPage(page + 1)}>Next</Button></div></div>
        </CardContent>
      </Card>

      <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
        <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader><DialogTitle>{editing ? 'Edit product' : 'Add a product'}</DialogTitle><DialogDescription>Use the names and units your team recognizes at checkout.</DialogDescription></DialogHeader>
          <form onSubmit={event => void saveProduct(event)}>
            <FieldGroup className='grid grid-cols-1 gap-4 sm:grid-cols-2'>
              <TextField id='product-name' label='Product name' required value={draft.name} onChange={name => setDraft({ ...draft, name })} />
              <TextField id='product-sku' label='SKU' required value={draft.sku} onChange={sku => setDraft({ ...draft, sku })} />
              <TextField id='product-barcode' label='Barcode' value={draft.barcode} onChange={barcode => setDraft({ ...draft, barcode })} />
              <TextField id='product-category' label='Category' value={draft.category} onChange={category => setDraft({ ...draft, category })} />
              <TextField id='product-unit' label='Unit of measure' required value={draft.unit} onChange={unit => setDraft({ ...draft, unit })} placeholder='each, pack, carton' />
              <TextField id='product-price' label='Selling price (GHS)' required type='number' min='0' step='0.01' value={draft.price} onChange={price => setDraft({ ...draft, price })} />
              <TextField id='product-cost' label='Cost price (GHS)' type='number' min='0' step='0.01' value={draft.cost} onChange={cost => setDraft({ ...draft, cost })} />
              <TextField id='product-reorder' label='Reorder level' type='number' min='0' step='0.001' value={draft.reorder} onChange={reorder => setDraft({ ...draft, reorder })} />
              <TextField id='product-expiry' label='Expiry date' type='date' value={draft.expiry} onChange={expiry => setDraft({ ...draft, expiry })} />
              {!editing && <TextField id='product-opening' label='Opening stock' type='number' min='0' step='0.001' value={draft.opening} onChange={opening => setDraft({ ...draft, opening })} />}
              {!editing && <Field><FieldLabel>Opening stock location</FieldLabel><Select value={draft.location || 'primary'} onValueChange={value => setDraft({ ...draft, location: value === 'primary' || !value ? '' : value })}><SelectTrigger><SelectValue placeholder='Primary location' /></SelectTrigger><SelectContent><SelectGroup><SelectItem value='primary'>Primary location</SelectItem>{activeLocations.map(location => <SelectItem key={location.id} value={String(location.id)}>{location.name}</SelectItem>)}</SelectGroup></SelectContent></Select></Field>}
            </FieldGroup>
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

      <Dialog open={variantsOpen} onOpenChange={setVariantsOpen}>
        <DialogContent className='max-h-[85vh] overflow-y-auto sm:max-w-2xl'>
          <DialogHeader><DialogTitle>Variants · {variantProduct?.name}</DialogTitle><DialogDescription>Use variants for pack sizes/options that need separate SKU, barcode, stock or pricing.</DialogDescription></DialogHeader>
          <div className='overflow-x-auto'><Table><TableHeader><TableRow><TableHead>SKU</TableHead><TableHead>Barcode</TableHead><TableHead>Price</TableHead><TableHead>Stock</TableHead><TableHead>Status</TableHead><TableHead /></TableRow></TableHeader><TableBody>{variants.map(variant => <TableRow key={variant.id}><TableCell>{variant.sku}</TableCell><TableCell>{variant.barcode || '—'}</TableCell><TableCell>{money(variant.price ?? variantProduct?.price ?? 0)}</TableCell><TableCell>{variant.stock}</TableCell><TableCell><Badge variant={variant.is_active ? 'default' : 'outline'}>{variant.is_active ? 'Active' : 'Inactive'}</Badge></TableCell><TableCell><Button size='sm' variant='ghost' onClick={() => void toggleVariant(variant)}>{variant.is_active ? 'Deactivate' : 'Reactivate'}</Button></TableCell></TableRow>)}</TableBody></Table></div>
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
