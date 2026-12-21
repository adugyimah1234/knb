import type { ReactNode } from 'react'

import Link from 'next/link'

import Logo from '@/components/shared/Logo'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'

type AuthShellProps = {
  eyebrow: string
  title: string
  description: string
  children: ReactNode
  note: string
}

const AuthShell = ({ eyebrow, title, description, children, note }: AuthShellProps) => (
  <main className='min-h-screen bg-[#f5f7f2] lg:grid lg:grid-cols-[1.1fr_0.9fr]'>
    <section className='relative hidden overflow-hidden bg-[#1f4932] px-14 py-12 text-white lg:flex lg:flex-col lg:justify-between xl:px-20'>
      <div className='absolute inset-0 bg-[radial-gradient(ellipse_at_18%_20%,rgba(127,176,132,0.22),transparent_38%),radial-gradient(ellipse_at_85%_82%,rgba(218,175,102,0.17),transparent_34%)]' />
      <div className='absolute inset-0 opacity-[0.12] [background-image:linear-gradient(rgba(255,255,255,0.4)_1px,transparent_1px),linear-gradient(90deg,rgba(255,255,255,0.4)_1px,transparent_1px)] [background-size:64px_64px]' />
      <Link href='/' className='relative flex w-fit items-center gap-3'>
        <Logo className='gap-3 [&_span]:text-white [&_svg_rect]:fill-white' />
        <span className='rounded-md border border-white/20 px-2 py-1 text-[9px] font-semibold uppercase tracking-[0.19em] text-white/65'>
          Cloud
        </span>
      </Link>
      <div className='relative max-w-[570px] pb-10'>
        <span className='mb-5 inline-block rounded-full border border-white/15 bg-white/[0.07] px-3 py-1.5 text-[10px] font-semibold uppercase tracking-[0.17em] text-[#c8dfc7]'>
          One connected team. One source of truth.
        </span>
        <h1 className='font-heading text-5xl leading-[1.06] font-medium tracking-[-0.06em] xl:text-[60px]'>
          Good business
          <br />
          starts <span className='text-[#b9d4ad]'>with a clear</span>
          <br />
          picture.
        </h1>
        <p className='mt-6 max-w-[430px] text-sm leading-7 text-white/66'>
          Sales, stock, and the details that keep your shop moving — brought together in one quiet, reliable place.
        </p>
        <div className='mt-12 flex items-center gap-4 border-t border-white/15 pt-5'>
          <div className='flex -space-x-2' aria-hidden='true'>
            {['AM', 'KO', 'YA'].map((initials, index) => (
              <span
                key={initials}
                className={`grid size-8 place-items-center rounded-full border-2 border-[#1f4932] text-[9px] font-bold text-white ${['bg-[#a76d4b]', 'bg-[#7d9c79]', 'bg-[#70859b]'][index]}`}
              >
                {initials}
              </span>
            ))}
          </div>
          <p className='text-[11px] text-white/55'>Built around the everyday rhythm of your store.</p>
        </div>
      </div>
      <p className='relative text-[10px] tracking-wide text-white/38'>
        RETAILPRO CLOUD&nbsp;&nbsp;·&nbsp;&nbsp;BUILT FOR THE WAY YOU SELL
      </p>
    </section>

    <section className='flex min-h-screen flex-col items-center justify-center px-5 py-10 sm:px-10'>
      <Card className='w-full max-w-[410px] gap-0 border-[#e7eae4] bg-white px-7 py-8 text-[#23372b] shadow-[0_20px_65px_#3444320d] sm:px-9 sm:py-10'>
        <CardHeader className='gap-0 px-0'>
          <Link href='/' className='mb-8 flex w-fit items-center gap-2.5 lg:hidden'>
            <Logo className='gap-2 [&_span]:text-[#245b3a]' />
          </Link>
          <span className='mb-3 text-[10px] font-semibold uppercase tracking-[0.18em] text-[#79927a]'>
            {eyebrow}
          </span>
          <CardTitle className='text-[29px] font-semibold tracking-[-0.05em] text-[#23372b]'>{title}</CardTitle>
          <CardDescription className='mt-1 text-sm leading-6 text-[#859087]'>{description}</CardDescription>
        </CardHeader>
        <CardContent className='mt-8 px-0'>
          {children}
          <div className='mt-7 border-t border-[#edf0eb] pt-5'>
            <p className='text-center text-[11px] leading-5 text-[#99a298]'>{note}</p>
          </div>
        </CardContent>
      </Card>
      <p className='mt-6 text-[10px] tracking-wide text-[#9ba49a]'>RETAILPRO CLOUD · SECURE STAFF ACCESS</p>
    </section>
  </main>
)

export default AuthShell
