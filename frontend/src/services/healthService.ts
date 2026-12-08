import { api } from '@/lib/api'
import type { HealthResponse } from '@/types/api'

/**
 * GET /api/v1/health
 *
 * Backend "degraded" होने पर 503 लौटाता है, लेकिन body में तब भी पूरी जानकारी होती है
 * (कौन-सा check fail हुआ)। इसलिए 503 को error नहीं मानते — data दिखाते हैं।
 */
export async function fetchHealth(signal?: AbortSignal): Promise<HealthResponse> {
  const response = await api.get<HealthResponse>('/health', {
    signal,
    validateStatus: (status) => status === 200 || status === 503,
  })

  return response.data
}
