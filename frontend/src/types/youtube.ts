/** YouTube lead tracking — backend YouTubeController / TrackingLinkController / WebsiteFormController */

export interface YouTubeChannel {
  id: number
  channel_id: string
  title: string
  custom_url: string | null
  thumbnail_url: string | null
  status: 'active' | 'error'
  last_error: string | null
  statistics: { subscribers: number | null; views: number; videos: number } | null
  stats_synced_at: string | null
  connected_by: string | null
  connected_at: string | null
}

export interface YouTubeOverview {
  configured: boolean
  required_permissions: string[]
  quota: { used: number; limit: number; resets_at: string }
  channels: YouTubeChannel[]
  summary: { links: number; clicks_30d: number; leads_30d: number; forms: number }
}

export interface YouTubeAbilities {
  connect: boolean
  manage_links: boolean
}

export interface YouTubeAnalytics {
  start_date: string
  end_date: string
  totals: {
    views: number
    watch_minutes: number
    average_view_duration: number
    subscribers_gained: number
    subscribers_lost: number
    likes: number
    comments: number
    shares: number
  }
  daily: { date: string; views: number; watch_minutes: number; subscribers: number }[]
  traffic_sources: { source: string; views: number }[]
  top_videos: { id: string; title: string; thumbnail: string | null; views: number; watch_minutes: number; average_view_duration: number }[]
  fetched_at: string
}

export interface YouTubeVideo {
  id: string
  title: string
  published_at: string | null
  thumbnail: string | null
  views: number
  likes: number | null
  comments: number | null
}

export interface TrackingLink {
  id: string
  name: string
  code: string
  short_url: string
  destination_url: string
  final_url: string
  youtube_channel_id: number | null
  youtube_video_id: string | null
  video_url: string | null
  video_title: string | null
  placement: string
  utm_source: string
  utm_medium: string | null
  utm_campaign: string | null
  utm_content: string | null
  is_active: boolean
  clicks_count: number
  leads_count: number
  conversion_rate: number
  last_click_at: string | null
  created_at: string | null
}

export interface TrackingLinkDetail extends TrackingLink {
  daily: { date: string; clicks: number }[]
  mobile_share: number
  leads: { id: string; name: string | null; status: string; created_at: string | null }[]
}

export interface TrackingLinkInput {
  name: string
  destination_url: string
  video?: string | null
  video_title?: string | null
  placement?: string
  utm_medium?: string | null
  utm_campaign?: string | null
  utm_content?: string | null
  is_active?: boolean
}

export interface CampaignRow {
  campaign: string
  links: number
  clicks: number
  leads: number
  conversion_rate: number
}

export interface WebsiteForm {
  id: string
  name: string
  public_key: string
  submit_url: string
  embed_url: string
  allowed_domains: string[]
  assigned_user: { id: string; name: string } | null
  redirect_url: string | null
  is_active: boolean
  submissions_count: number
  last_submission_at: string | null
  created_at: string | null
}

export interface WebsiteFormInput {
  name: string
  allowed_domains?: string[]
  assigned_user_id?: string | null
  redirect_url?: string | null
  is_active?: boolean
}

export interface YouTubeResult {
  message: string
  data: YouTubeOverview
}
