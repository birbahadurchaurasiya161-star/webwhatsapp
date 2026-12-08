// Laravel API responses के TypeScript types
// (backend/app/Http/Controllers/Api/V1/HealthController.php से मेल खाते हैं)

export type CheckStatus = 'ok' | 'fail'

export interface HealthCheck {
  status: CheckStatus
  time_ms: number
  error?: string
}

export interface HealthResponse {
  status: 'ok' | 'degraded'
  app: string
  timestamp: string
  checks: Record<string, HealthCheck>
}

export interface ApiInfoResponse {
  name: string
  version: string
  environment: string
  server_time: string
}
