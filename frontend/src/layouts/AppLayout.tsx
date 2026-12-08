import { useEffect } from 'react'
import { Outlet, useLocation } from 'react-router'
import { Footer } from '@/components/layout/Footer'
import { Header } from '@/components/layout/Header'

/**
 * Public pages का साझा ढाँचा: ऊपर Header, बीच में page (Outlet), नीचे Footer।
 * आगे Dashboard के लिए अलग DashboardLayout (sidebar वाला) बनेगा।
 */
export function AppLayout() {
  useScrollToHash()

  return (
    <div className="flex min-h-dvh flex-col">
      <Header />
      <main className="flex-1">
        <Outlet />
      </main>
      <Footer />
    </div>
  )
}

/** "/#features" जैसे links पर उस section तक scroll; नए page पर ऊपर से शुरू। */
function useScrollToHash() {
  const { pathname, hash } = useLocation()

  useEffect(() => {
    if (hash) {
      document.getElementById(hash.slice(1))?.scrollIntoView({ behavior: 'smooth' })
    } else {
      window.scrollTo({ top: 0 })
    }
  }, [pathname, hash])
}
