import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react'
import { getErrorMessage } from '@/lib/api'

/**
 * API से data लाना: loading / error / reload।
 * key बदलते ही (जैसे filters) दोबारा fetch; पुरानी request का जवाब देर से आए तो अनदेखा।
 * Reload के दौरान पुराना data दिखता रहता है (table खाली नहीं होती)।
 */
export function useApiData<T>(fetcher: () => Promise<T>, key: string) {
  const fetcherRef = useRef(fetcher)
  useLayoutEffect(() => {
    fetcherRef.current = fetcher
  })

  const [tick, setTick] = useState(0)
  const requestKey = `${key}#${tick}`
  const [data, setData] = useState<T | null>(null)
  const [settled, setSettled] = useState<{ requestKey: string; error: string | null }>({ requestKey: '', error: null })

  useEffect(() => {
    let active = true
    fetcherRef.current().then(
      (result) => {
        if (!active) return
        setData(result)
        setSettled({ requestKey, error: null })
      },
      (e: unknown) => {
        if (active) setSettled({ requestKey, error: getErrorMessage(e) })
      },
    )
    return () => {
      active = false
    }
  }, [requestKey])

  const reload = useCallback(() => setTick((t) => t + 1), [])
  const loading = settled.requestKey !== requestKey

  return { data, setData, error: loading ? null : settled.error, loading, reload }
}
