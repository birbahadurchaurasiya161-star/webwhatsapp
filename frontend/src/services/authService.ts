import { api, ensureCsrfCookie } from '@/lib/api'
import type {
  AuthSession,
  LoginPayload,
  LoginResponse,
  MessageResponse,
  RegisterPayload,
  RegisterResponse,
  ResetPasswordPayload,
  WorkspaceDetails,
} from '@/types/auth'

/** Auth से जुड़ी सारी API calls (Laravel Sanctum — session cookie) */
export const authService = {
  async register(payload: RegisterPayload): Promise<RegisterResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<RegisterResponse>('/auth/register', payload)
    return data
  },

  /** Login — पहले CSRF cookie, फिर email/password; सफल होने पर browser में session cookie */
  async login(payload: LoginPayload): Promise<LoginResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<LoginResponse>('/auth/login', payload)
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

  /** बाकी सारे browsers/devices से logout (password दोबारा माँगते हैं) */
  async logoutOtherDevices(password: string): Promise<MessageResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<MessageResponse>('/auth/logout-other-devices', { password })
    return data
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

  /** Forgot password — जवाब हमेशा एक जैसा (email registered हो या नहीं) */
  async forgotPassword(email: string): Promise<MessageResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<MessageResponse>('/auth/forgot-password', { email })
    return data
  },

  /** Reset link अभी valid है? (invalid/expired → 422) */
  async validateResetToken(token: string, email: string): Promise<MessageResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<MessageResponse>('/auth/reset-password/validate', { token, email })
    return data
  },

  async resetPassword(payload: ResetPasswordPayload): Promise<MessageResponse> {
    await ensureCsrfCookie()
    const { data } = await api.post<MessageResponse>('/auth/reset-password', payload)
    return data
  },

  /** Current workspace + members (protected, tenant-scoped API) */
  async workspace(): Promise<WorkspaceDetails> {
    const { data } = await api.get<WorkspaceDetails>('/workspace')
    return data
  },
}
