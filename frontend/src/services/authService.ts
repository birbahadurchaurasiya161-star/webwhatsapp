import { api, ensureCsrfCookie } from '@/lib/api'
import type { AuthSession, MessageResponse, RegisterPayload, RegisterResponse } from '@/types/auth'

/** Auth से जुड़ी सारी API calls (Laravel Sanctum — session cookie) */
export const authService = {
  async register(payload: RegisterPayload): Promise<RegisterResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<RegisterResponse>('/auth/register', payload)
    return data
  },

  async me(): Promise<AuthSession> {
    const { data } = await api.get<AuthSession>('/auth/me')
    return data
  },

  async logout(): Promise<void> {
    await ensureCsrfCookie()
    await api.post('/auth/logout')
  },

  async resendVerification(): Promise<MessageResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<MessageResponse>('/auth/email/verification-notification')
    return data
  },

  /**
   * Email वाला link: /verify-email/{user}/{hash}?expires=…&signature=…
   * Query string बिल्कुल वैसी ही भेजनी है — signature उसी पर बना है।
   */
  async verifyEmail(userId: string, hash: string, search: string): Promise<MessageResponse> {
    const path = `/auth/email/verify/${encodeURIComponent(userId)}/${encodeURIComponent(hash)}${search}`
    const { data } = await api.get<MessageResponse>(path)
    return data
  },
}
