import axios, { AxiosError, type InternalAxiosRequestConfig } from 'axios'
import { config } from '@/lib/config'

/**
 * पूरे app का एक ही Axios client।
 * हर API call इसी से होगी, ताकि base URL, headers, timeout और error handling एक जगह रहें।
 */
export const api = axios.create({
  baseURL: config.apiUrl,
  timeout: 10_000,
  headers: {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
  },
  // Sanctum login (session cookie) के लिए ज़रूरी; Laravel CORS में supports_credentials=true है
  withCredentials: true,
  // XSRF-TOKEN cookie को X-XSRF-TOKEN header में भेजना — दूसरे port (8000) पर भी (CSRF सुरक्षा)
  withXSRFToken: true,
})

/** Backend का root (http://localhost:8000) — /sanctum/csrf-cookie, /api/v1 के बाहर है */
const apiOrigin = new URL(config.apiUrl).origin

/**
 * POST/PUT/DELETE से पहले एक बार: Laravel XSRF-TOKEN cookie set करता है।
 * इसके बिना Sanctum session वाली requests "419 CSRF token mismatch" देंगी।
 */
export async function ensureCsrfCookie(): Promise<void> {
  await axios.get(`${apiOrigin}/sanctum/csrf-cookie`, { withCredentials: true })
}

/** Laravel 422 के field errors: { email: ['The email has already been taken.'] } → { email: '…' } */
export function getValidationErrors(error: unknown): Record<string, string> | null {
  if (error instanceof AxiosError && error.response?.status === 422) {
    const errors = (error.response.data as { errors?: Record<string, string[]> } | undefined)?.errors ?? {}
    return Object.fromEntries(Object.entries(errors).map(([field, messages]) => [field, messages[0] ?? '']))
  }
  return null
}

export function isUnauthenticated(error: unknown): boolean {
  return error instanceof AxiosError && error.response?.status === 401
}

/**
 * Session बीच में ख़त्म हो जाए (timeout, दूसरे tab में logout, "logout other devices")
 * तो कोई भी API call 401 देगी — AuthProvider यहाँ अपना handler लगाता है।
 */
let unauthorizedHandler: (() => void) | null = null

export function onUnauthorized(handler: (() => void) | null): void {
  unauthorizedHandler = handler
}

/** Super Admin panel का अलग handler (admin session ख़त्म → /admin/login) */
let adminUnauthorizedHandler: (() => void) | null = null

export function onAdminUnauthorized(handler: (() => void) | null): void {
  adminUnauthorizedHandler = handler
}

// इन URLs का 401 "session ख़त्म" नहीं — login गलत या पहले से guest
const AUTH_PROBE_URLS = ['/auth/login', '/auth/me', '/auth/register', '/admin/auth/login', '/admin/me']

api.interceptors.response.use(undefined, async (error: unknown) => {
  if (error instanceof AxiosError && error.config) {
    const request = error.config as InternalAxiosRequestConfig & { _csrfRetried?: boolean }
    const status = error.response?.status

    // 419 = CSRF token पुराना हो गया → नया token लेकर एक बार दोबारा कोशिश
    if (status === 419 && !request._csrfRetried) {
      request._csrfRetried = true
      await ensureCsrfCookie()
      return api.request(request)
    }

    if (status === 401 && !AUTH_PROBE_URLS.some((url) => request.url?.startsWith(url))) {
      if (request.url?.startsWith('/admin/')) adminUnauthorizedHandler?.()
      else unauthorizedHandler?.()
    }
  }

  return Promise.reject(error)
})

/** किसी भी API error को user के समझने लायक message में बदलता है। */
export function getErrorMessage(error: unknown): string {
  if (error instanceof AxiosError) {
    if (error.code === 'ECONNABORTED') {
      return 'Server took too long to respond.'
    }
    if (!error.response) {
      // Network error: backend बंद है, गलत URL है, या CORS ने रोका
      return 'Cannot reach the API server. Is the Laravel backend running?'
    }
    const message = (error.response.data as { message?: unknown } | undefined)?.message
    if (typeof message === 'string' && message.length > 0 && message !== 'Too Many Attempts.') {
      return message
    }
    if (error.response.status === 429) {
      return 'Too many attempts. Please wait a minute and try again.'
    }
    return `Request failed with status ${error.response.status}.`
  }

  return error instanceof Error ? error.message : 'Something went wrong.'
}
