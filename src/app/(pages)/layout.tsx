'use client'

// React Imports
import { Suspense } from 'react'
import type { ReactNode } from 'react'

// Component Imports
import Footer from '@/components/layout/Footer'
import Header from '@/components/layout/Header'
import Sidebar from '@/components/layout/Sidebar'
import RetailTourGuide from '@/components/layout/retail-tour-guide'
import StaffPageAccessGuard from '@/components/layout/StaffPageAccessGuard'
import BrandingProvider from '@/components/shared/BrandingProvider'
import { SidebarInset } from '@/components/ui/sidebar'
import { Toaster } from '@/components/ui/sonner'

const PagesLayout = ({ children }: Readonly<{ children: ReactNode }>) => {
  return (
    <BrandingProvider>
      <div className='flex h-full w-full min-w-0'>
        <Suspense>
          <Sidebar />
        </Suspense>
        <SidebarInset className='flex min-w-0 flex-1 flex-col'>
          <Header />
          <main className='mx-auto w-full min-w-0 max-w-360 flex-1 bg-background px-4 py-6 sm:px-6'>
            <StaffPageAccessGuard>{children}</StaffPageAccessGuard>
          </main>
          <Toaster />
          <Footer />
        </SidebarInset>
        <RetailTourGuide />
      </div>
    </BrandingProvider>
  )
}

export default PagesLayout
