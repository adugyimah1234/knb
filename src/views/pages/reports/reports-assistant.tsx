'use client'

import { useState, type FormEvent } from 'react'

import { Bot, LoaderCircle, Send, Sparkles } from 'lucide-react'

import { Alert, AlertDescription } from '@/components/ui/alert'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card'
import { Textarea } from '@/components/ui/textarea'
import { askReportsAssistant, type ReportChatMessage } from '@/lib/ai-api'

const suggestedQuestions = [
  'How did sales perform this month?',
  'Which products need restocking?',
  'Summarize sales and inventory risks.',
]

const ReportsAssistant = () => {
  const [messages, setMessages] = useState<ReportChatMessage[]>([])
  const [question, setQuestion] = useState('')
  const [error, setError] = useState<string | null>(null)
  const [sending, setSending] = useState(false)

  const ask = async (event?: FormEvent<HTMLFormElement>, suggested?: string) => {
    event?.preventDefault()
    const prompt = (suggested ?? question).trim()

    if (!prompt || sending) return

    setSending(true)
    setError(null)
    setQuestion('')
    const nextMessages = [...messages, { role: 'user' as const, content: prompt }]

    setMessages(nextMessages)

    try {
      const { answer } = await askReportsAssistant(prompt, messages)

      setMessages([...nextMessages, { role: 'assistant', content: answer }])
    } catch (cause) {
      const message = cause instanceof Error ? cause.message : 'The reports assistant could not answer.'

      setError(message)
      setMessages(messages)
      setQuestion(prompt)
    } finally {
      setSending(false)
    }
  }

  return (
    <Card className='overflow-hidden'>
      <CardHeader className='border-b bg-muted/30'>
        <div className='flex flex-wrap items-start justify-between gap-3'>
          <div>
            <CardTitle className='flex items-center gap-2'><Sparkles className='text-primary' /> Ask your reports</CardTitle>
            <CardDescription className='mt-1'>Ask in everyday language. Answers are grounded in RetailPro’s read-only sales and inventory reports.</CardDescription>
          </div>
          <Badge variant='outline'>Gemini assistant</Badge>
        </div>
      </CardHeader>
      <CardContent className='flex flex-col gap-4 p-4 sm:p-5'>
        {error && <Alert variant='destructive'><AlertDescription>{error}</AlertDescription></Alert>}
        <div className='flex max-h-[440px] min-h-40 flex-col gap-3 overflow-y-auto rounded-lg border bg-background p-3 sm:p-4' aria-live='polite'>
          {!messages.length && (
            <div className='flex flex-1 flex-col items-center justify-center gap-2 py-5 text-center'>
              <span className='flex size-10 items-center justify-center rounded-full bg-primary/10 text-primary'><Bot /></span>
              <p className='font-medium'>What would you like to understand?</p>
              <p className='text-sm text-muted-foreground'>Try sales summaries, top products, cashier totals, low stock or expiry alerts.</p>
            </div>
          )}
          {messages.map((message, index) => (
            <div key={`${message.role}-${index}`} className={`max-w-[92%] rounded-xl px-3 py-2.5 text-sm sm:max-w-[82%] ${message.role === 'user' ? 'ml-auto bg-primary text-primary-foreground' : 'bg-muted text-foreground'}`}>
              <p className='mb-1 text-[11px] font-semibold uppercase tracking-wide opacity-70'>{message.role === 'user' ? 'You' : 'RetailPro assistant'}</p>
              <p className='whitespace-pre-wrap leading-relaxed'>{message.content}</p>
            </div>
          ))}
          {sending && (
            <div className='flex items-center gap-2 self-start rounded-xl bg-muted px-3 py-2.5 text-sm text-muted-foreground'>
              <LoaderCircle className='size-4 animate-spin' /> Checking the approved reports…
            </div>
          )}
        </div>
        {!messages.length && (
          <div className='flex flex-wrap gap-2'>
            {suggestedQuestions.map(item => (
              <Button key={item} type='button' variant='outline' size='sm' disabled={sending} onClick={() => void ask(undefined, item)}>{item}</Button>
            ))}
          </div>
        )}
        <form className='flex flex-col gap-3 sm:flex-row sm:items-end' onSubmit={event => void ask(event)}>
          <Textarea
            value={question}
            onChange={event => setQuestion(event.target.value)}
            maxLength={1000}
            rows={2}
            placeholder='Ask about sales, products, or stock…'
            aria-label='Ask the reports assistant'
            disabled={sending}
          />
          <Button type='submit' disabled={!question.trim() || sending} className='sm:mb-0.5'>
            {sending ? <LoaderCircle className='animate-spin' data-icon='inline-start' /> : <Send data-icon='inline-start' />}
            Ask
          </Button>
        </form>
        <p className='text-xs text-muted-foreground'>Read-only reporting only. The assistant cannot change records or access customer contact details.</p>
      </CardContent>
    </Card>
  )
}

export default ReportsAssistant
