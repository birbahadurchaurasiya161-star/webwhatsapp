// .env से आने वाली settings एक ही जगह — बाकी code सीधे import.meta.env नहीं पढ़ता।
export const config = {
  appName: import.meta.env.VITE_APP_NAME ?? 'WebWhatsApp',
  apiUrl: (import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api/v1').replace(/\/+$/, ''),
} as const
