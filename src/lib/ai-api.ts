import { apiRequest } from '@/lib/retail-api'

export type GeminiGeneratedImage = {
  mime_type: 'image/png' | 'image/jpeg' | 'image/webp'
  data: string
}

export type ReportChatMessage = {
  role: 'user' | 'assistant'
  content: string
}

export const generateProductImage = (productId: number, brief: string) =>
  apiRequest<GeminiGeneratedImage>(`/products/${productId}/generate-image`, {
    method: 'POST',
    body: JSON.stringify({ brief }),
  })

export const askReportsAssistant = (question: string, history: ReportChatMessage[]) =>
  apiRequest<{ answer: string }>('/reports/assistant', {
    method: 'POST',
    body: JSON.stringify({ question, history: history.slice(-8) }),
  })
