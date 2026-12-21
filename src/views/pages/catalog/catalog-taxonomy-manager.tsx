'use client'

import { useCallback, useEffect, useState, type FormEvent } from 'react'

import { LoaderCircle, Plus, Tags } from 'lucide-react'
import { toast } from 'sonner'

import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { Field, FieldLabel } from '@/components/ui/field'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectGroup, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs'
import {
  createCatalogBrand,
  createCatalogCategory,
  createCatalogTag,
  deleteCatalogTag,
  getCatalogTaxonomies,
  uploadCatalogBrandLogo,
  uploadCatalogCategoryImage,
  updateCatalogBrand,
  updateCatalogCategory,
  updateCatalogTag,
  type CatalogBrand,
  type CatalogCategory,
  type CatalogTag,
} from '@/lib/catalog-inventory-api'

type Props = {
  open: boolean
  onOpenChange: (open: boolean) => void
  onChanged: () => void
}

const CatalogTaxonomyManager = ({ open, onOpenChange, onChanged }: Props) => {
  const [brands, setBrands] = useState<CatalogBrand[]>([])
  const [categories, setCategories] = useState<CatalogCategory[]>([])
  const [tags, setTags] = useState<CatalogTag[]>([])
  const [brandName, setBrandName] = useState('')
  const [categoryName, setCategoryName] = useState('')
  const [categoryParent, setCategoryParent] = useState('')
  const [tagName, setTagName] = useState('')
  const [loading, setLoading] = useState(false)
  const [saving, setSaving] = useState(false)

  const load = useCallback(async () => {
    try {
      const result = await getCatalogTaxonomies()

      setBrands(result.brands)
      setCategories(result.categories)
      setTags(result.tags)
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not load catalog attributes.')
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    // Refresh taxonomy data when the management dialog opens.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (open) void load()
  }, [load, open])

  const submit = async (event: FormEvent<HTMLFormElement>, kind: 'brand' | 'category' | 'tag') => {
    event.preventDefault()
    setSaving(true)

    try {
      if (kind === 'brand') {
        await createCatalogBrand({ name: brandName.trim() })
        setBrandName('')
      } else if (kind === 'category') {
        await createCatalogCategory({
          name: categoryName.trim(),
          parent_id: categoryParent ? Number(categoryParent) : null,
        })
        setCategoryName('')
        setCategoryParent('')
      } else {
        await createCatalogTag(tagName.trim())
        setTagName('')
      }

      await load()
      onChanged()
      toast.success(`${kind[0].toUpperCase()}${kind.slice(1)} added.`)
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : `Could not add ${kind}.`)
    } finally {
      setSaving(false)
    }
  }

  const toggleBrand = async (brand: CatalogBrand) => {
    try {
      await updateCatalogBrand(brand.id, { is_active: !brand.is_active })
      await load()
      onChanged()
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update brand.')
    }
  }

  const renameBrand = async (brand: CatalogBrand) => {
    const name = window.prompt('Brand name', brand.name)?.trim()

    if (!name || name === brand.name) return

    try {
      await updateCatalogBrand(brand.id, { name })
      await load()
      onChanged()
      toast.success('Brand updated.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update brand.')
    }
  }

  const toggleCategory = async (category: CatalogCategory) => {
    try {
      await updateCatalogCategory(category.id, { is_active: !category.is_active })
      await load()
      onChanged()
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update category.')
    }
  }

  const renameCategory = async (category: CatalogCategory) => {
    const name = window.prompt('Category name', category.name)?.trim()

    if (!name || name === category.name) return

    try {
      await updateCatalogCategory(category.id, { name })
      await load()
      onChanged()
      toast.success('Category updated.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update category.')
    }
  }

  const uploadBrandLogoFile = async (brand: CatalogBrand, file: File) => {
    try {
      await uploadCatalogBrandLogo(brand.id, file)
      await load()
      onChanged()
      toast.success('Brand logo uploaded.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not upload brand logo.')
    }
  }

  const uploadCategoryImageFile = async (category: CatalogCategory, file: File) => {
    try {
      await uploadCatalogCategoryImage(category.id, file)
      await load()
      onChanged()
      toast.success('Category image uploaded.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not upload category image.')
    }
  }

  const removeTag = async (tag: CatalogTag) => {
    if (!window.confirm(`Delete “${tag.name}”? This will remove it from any products using it.`)) return

    try {
      await deleteCatalogTag(tag.id)
      await load()
      onChanged()
      toast.success('Tag deleted.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not delete tag.')
    }
  }

  const renameTag = async (tag: CatalogTag) => {
    const name = window.prompt('Tag name', tag.name)?.trim()

    if (!name || name === tag.name) return

    try {
      await updateCatalogTag(tag.id, name)
      await load()
      onChanged()
      toast.success('Tag updated.')
    } catch (cause) {
      toast.error(cause instanceof Error ? cause.message : 'Could not update tag.')
    }
  }

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className='max-h-[90vh] overflow-y-auto sm:max-w-3xl'>
        <DialogHeader>
          <DialogTitle>Catalog attributes</DialogTitle>
          <DialogDescription>Keep categories, brands and tags consistent across POS, web orders and connected stores.</DialogDescription>
        </DialogHeader>
        <Tabs defaultValue='categories'>
          <TabsList>
            <TabsTrigger value='categories'>Categories</TabsTrigger>
            <TabsTrigger value='brands'>Brands</TabsTrigger>
            <TabsTrigger value='tags'>Tags</TabsTrigger>
          </TabsList>
          <TabsContent value='categories' className='flex flex-col gap-4 pt-4'>
            <form onSubmit={event => void submit(event, 'category')} className='flex flex-wrap items-end gap-3'>
              <Field className='min-w-48 flex-1'>
                <FieldLabel htmlFor='new-category'>Category name</FieldLabel>
                <Input id='new-category' required value={categoryName} onChange={event => setCategoryName(event.target.value)} />
              </Field>
              <Field className='min-w-48 flex-1'>
                <FieldLabel>Parent category</FieldLabel>
                <Select value={categoryParent || 'none'} onValueChange={value => setCategoryParent(!value || value === 'none' ? '' : value)}>
                  <SelectTrigger><SelectValue placeholder='No parent' /></SelectTrigger>
                  <SelectContent><SelectGroup><SelectItem value='none'>No parent</SelectItem>{categories.filter(item => item.is_active).map(category => <SelectItem key={category.id} value={String(category.id)}>{category.name}</SelectItem>)}</SelectGroup></SelectContent>
                </Select>
              </Field>
              <Button type='submit' disabled={saving}><Plus data-icon='inline-start' />Add category</Button>
            </form>
            <div className='max-h-72 overflow-y-auto rounded-md border'>
              {loading ? <p className='p-4 text-sm text-muted-foreground'>Loading categories…</p> : categories.map(category => (
                <div key={category.id} className='flex items-center justify-between border-b p-3 last:border-0'>
                  <div><p className='font-medium'>{category.name}</p><p className='text-xs text-muted-foreground'>{category.parent?.name ?? 'Top level'} · {category.slug}{category.image_url ? ' · image uploaded' : ''}</p></div>
                  <div className='flex flex-wrap items-center justify-end gap-2'><Input className='max-w-40' type='file' accept='image/jpeg,image/png,image/webp,image/avif' aria-label={`Upload image for ${category.name}`} onChange={event => { const file = event.currentTarget.files?.[0];

 if (file) void uploadCategoryImageFile(category, file); event.currentTarget.value = '' }} /><Button size='sm' variant='outline' onClick={() => void renameCategory(category)}>Rename</Button><Button size='sm' variant='outline' onClick={() => void toggleCategory(category)}>{category.is_active ? 'Archive' : 'Restore'}</Button></div>
                </div>
              ))}
              {!loading && categories.length === 0 && <p className='p-4 text-sm text-muted-foreground'>No categories yet.</p>}
            </div>
          </TabsContent>
          <TabsContent value='brands' className='flex flex-col gap-4 pt-4'>
            <form onSubmit={event => void submit(event, 'brand')} className='flex items-end gap-3'>
              <Field className='flex-1'>
                <FieldLabel htmlFor='new-brand'>Brand name</FieldLabel>
                <Input id='new-brand' required value={brandName} onChange={event => setBrandName(event.target.value)} />
              </Field>
              <Button type='submit' disabled={saving}><Plus data-icon='inline-start' />Add brand</Button>
            </form>
            <div className='max-h-72 overflow-y-auto rounded-md border'>
              {loading ? <p className='p-4 text-sm text-muted-foreground'>Loading brands…</p> : brands.map(brand => (
                <div key={brand.id} className='flex items-center justify-between border-b p-3 last:border-0'>
                  <div><p className='font-medium'>{brand.name}</p><p className='text-xs text-muted-foreground'>{brand.slug}{brand.logo_url ? ' · logo uploaded' : ''}</p></div>
                  <div className='flex flex-wrap items-center justify-end gap-2'><Input className='max-w-40' type='file' accept='image/jpeg,image/png,image/webp,image/avif' aria-label={`Upload logo for ${brand.name}`} onChange={event => { const file = event.currentTarget.files?.[0];

 if (file) void uploadBrandLogoFile(brand, file); event.currentTarget.value = '' }} /><Button size='sm' variant='outline' onClick={() => void renameBrand(brand)}>Rename</Button><Button size='sm' variant='outline' onClick={() => void toggleBrand(brand)}>{brand.is_active ? 'Archive' : 'Restore'}</Button></div>
                </div>
              ))}
              {!loading && brands.length === 0 && <p className='p-4 text-sm text-muted-foreground'>No brands yet.</p>}
            </div>
          </TabsContent>
          <TabsContent value='tags' className='flex flex-col gap-4 pt-4'>
            <form onSubmit={event => void submit(event, 'tag')} className='flex items-end gap-3'>
              <Field className='flex-1'>
                <FieldLabel htmlFor='new-tag'>Tag name</FieldLabel>
                <Input id='new-tag' required value={tagName} onChange={event => setTagName(event.target.value)} />
              </Field>
              <Button type='submit' disabled={saving}><Plus data-icon='inline-start' />Add tag</Button>
            </form>
            <div className='max-h-72 overflow-y-auto rounded-md border'>
              {loading ? <p className='p-4 text-sm text-muted-foreground'>Loading tags…</p> : tags.map(tag => (
                <div key={tag.id} className='flex items-center justify-between border-b p-3 last:border-0'>
                  <div className='flex items-center gap-2'><Tags /><div><p className='font-medium'>{tag.name}</p><p className='text-xs text-muted-foreground'>{tag.products_count ?? 0} products</p></div></div>
                  <div className='flex gap-2'><Button size='sm' variant='outline' onClick={() => void renameTag(tag)}>Rename</Button><Button size='sm' variant='ghost' onClick={() => void removeTag(tag)}>Delete</Button></div>
                </div>
              ))}
              {!loading && tags.length === 0 && <p className='p-4 text-sm text-muted-foreground'>No tags yet.</p>}
            </div>
          </TabsContent>
        </Tabs>
        <DialogFooter><Button variant='outline' onClick={() => onOpenChange(false)}>{saving && <LoaderCircle className='animate-spin' data-icon='inline-start' />}Done</Button></DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

export default CatalogTaxonomyManager
