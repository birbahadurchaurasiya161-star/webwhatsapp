import axios, { AxiosError } from 'axios'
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
  // आगे Sanctum login (cookie) के लिए ज़रूरी; Laravel CORS में supports_credentials=true है
  withCredentials: true,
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
    if (typeof message === 'string' && message.length > 0) {
      return message
    }
    return `Request failed with status ${error.response.status}.`
  }

  return error instanceof Error ? error.message : 'Something went wrong.'
}
