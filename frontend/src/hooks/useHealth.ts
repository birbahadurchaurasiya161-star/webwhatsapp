import { useCallback, useEffect, useRef, useState } from 'react'
import { getErrorMessage } from '@/lib/api'
import { fetchHealth } from '@/services/healthService'
import type { HealthResponse } from '@/types/api'

type HealthState =
  | { status: 'loading'; data: HealthResponse | null; error: null }
  | { status: 'success'; data: HealthResponse; error: null }
  | { status: 'error'; data: null; error: string }

interface UseHealthOptions {
  /** हर कितने ms में अपने-आप दोबारा check करें (0 = बंद) */
  refreshInterval?: number
}

/**
 * Backend health को fetch करने वाला React hook।
 * Component को बस { status, data, error, latencyMs, checkedAt, refresh } मिलते हैं।
 */
export function useHealth({ refreshInterval = 0 }: UseHealthOptions = {}) {
  const [state, setState] = useState<HealthState>({ status: 'loading', data: null, error: null })
  const [latencyMs, setLatencyMs] = useState<number | null>(null)
  const [checkedAt, setCheckedAt] = useState<Date | null>(null)
  const controllerRef = useRef<AbortController | null>(null)

  /** API call करके state भरता है (बिना loading spinner — background refresh के लिए)। */
  const load = useCallback(async () => {
    controllerRef.current?.abort() // पुरानी request चल रही हो तो रद्द
    const controller = new AbortController()
    controllerRef.current = controller
    const started = performance.now()

    try {
      const data = await fetchHealth(controller.signal)
      setState({ status: 'success', data, error: null })
    } catch (error) {
      if (controller.signal.aborted) return
      setState({ status: 'error', data: null, error: getErrorMessage(error) })
    } finally {
      if (!controller.signal.aborted) {
        setLatencyMs(Math.round(performance.now() - started))
        setCheckedAt(new Date())
      }
    }
  }, [])

  /** User ने "Check again" दबाया — spinner दिखाकर दोबारा check। */
  const refresh = useCallback(() => {
    setState((prev) => ({ status: 'loading', data: prev.data, error: null }))
    return load()
  }, [load])

  // पहली बार page खुलने पर (initial state पहले से 'loading' है)
  useEffect(() => {
    // setState load() के अंदर API के जवाब (await) के बाद होता है, synchronously नहीं — यह warning यहाँ लागू नहीं
    // oxlint-disable-next-line react/set-state-in-effect
    void load()
    return () => controllerRef.current?.abort()
  }, [load])

  // Auto-refresh: चुपचाप background में, बिना spinner के
  useEffect(() => {
    if (!refreshInterval) return
    const id = window.setInterval(() => void load(), refreshInterval)
    return () => window.clearInterval(id)
  }, [load, refreshInterval])

  return { ...state, latencyMs, checkedAt, refresh }
}
